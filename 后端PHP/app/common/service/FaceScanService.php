<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\http\ApiError;
use app\common\library\FaceModelClient;
use Predis\Client;
use think\file\UploadedFile;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/** 面诊提交、异步识别、额度控制、话术快照与结果读取。 */
final class FaceScanService
{
    private const TASK_PREFIX = 'face:task:';
    private const QUEUE = 'face:queue';
    private const HEARTBEAT_KEY = 'face:worker:heartbeat';
    private const CONSENT_VERSION = 'face-analysis-v3';
    private const SKIN_TYPES = ['dry' => '干性', 'oily' => '油性', 'normal' => '中性', 'mixed' => '混合性'];
    private const FALLBACKS = [
        1 => ['title' => '肤质参考', 'content' => '肤质表现仅供日常护理参考，具体情况可与护理师沟通。'],
        2 => ['title' => '状态参考', 'content' => '本项为图像观察结果，仅供日常护理参考。'],
        3 => ['title' => '护理建议', 'content' => '建议结合当日肤感选择温和的日常护理。'],
        4 => ['title' => '生活建议', 'content' => '保持均衡饮食与规律作息。'],
    ];

    public function __construct(private FaceModelClient $model)
    {
    }

    public function submit(array $member, mixed $upload, array $fields): array
    {
        $requestId = $fields['request_id'] ?? null;
        if (!is_string($requestId) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $requestId)) {
            throw new ApiError(400, 1001, '检测请求编号格式不正确');
        }
        if (($fields['consent'] ?? '') !== '1' || ($fields['consent_version'] ?? '') !== self::CONSENT_VERSION) {
            throw new ApiError(400, 1001, '请先阅读并同意面部照片分析说明');
        }
        if (!$this->model->configured()) {
            throw new ApiError(503, 5001, 'AI 面诊服务尚未配置，请联系管理员');
        }
        if (!$upload instanceof UploadedFile || !$upload->isValid()) {
            throw new ApiError(400, 1001, '请先拍摄一张面部照片');
        }
        $projectId = $this->positiveInt($fields['project_id'] ?? null, '护理项目');
        $storeId = $this->positiveInt($fields['store_id'] ?? ($member['store_id'] ?? null), '服务门店');
        $store = Db::name('sys_store')->where(['id' => $storeId, 'status' => 1])->field('id')->find();
        if (!$store) throw new ApiError(409, 1001, '请选择有效的服务门店');
        $project = Db::name('project')->alias('p')->join('category c', 'c.id=p.category_id')
            ->where(['p.id' => $projectId, 'p.need_scan' => 1, 'p.status' => 1, 'c.top' => 1])
            ->field('p.id')->find();
        if (!$project) throw new ApiError(409, 1001, '当前项目不支持面部检测');

        $tmpPath = $upload->getPathname();
        $size = is_file($tmpPath) ? filesize($tmpPath) : false;
        $mime = is_file($tmpPath) ? (new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath) : false;
        $dimensions = is_file($tmpPath) ? @getimagesize($tmpPath) : false;
        if (!is_int($size) || $size < 1000 || $size > (int) config('face.max_image_bytes')
            || $mime !== 'image/jpeg' || !is_array($dimensions)
            || $dimensions[0] > 4096 || $dimensions[1] > 4096 || $dimensions[0] < 320 || $dimensions[1] < 320) {
            throw new ApiError(400, 4001, '照片格式或尺寸不合适，请拍摄清晰的正面照');
        }
        $redis = $this->redis();
        $fingerprint = $this->fingerprint($redis, $tmpPath);
        $requestKey = 'face:request:' . $member['id'] . ':' . hash('sha256', $requestId);
        $previous = $redis->get($requestKey);
        if ($previous !== null) {
            $saved = json_decode($previous, true);
            if (!is_array($saved) || !hash_equals((string) ($saved['fingerprint'] ?? ''), $fingerprint)) {
                throw new ApiError(409, 1001, '该检测请求编号已用于其他照片，请重新拍摄');
            }
            return ['task_id' => $saved['task_id'], 'status' => $saved['status'] ?? 'queued', 'cached' => false];
        }

        $settings = $this->settings($storeId);
        $cacheKey = 'face:cache:' . $storeId . ':' . $member['id'] . ':' . $projectId . ':' . $fingerprint;
        if ($settings['ai_daily_cache']) {
            $cached = $redis->get($cacheKey);
            if (is_string($cached) && preg_match('/\A[1-9][0-9]{0,19}\z/', $cached)) {
                $taskId = bin2hex(random_bytes(16));
                $this->writeTask($redis, $taskId, [
                    'member_id' => (string) $member['id'], 'status' => 'succeeded', 'report_id' => $cached,
                    'cached' => true, 'created_at' => time(),
                ]);
                $redis->setex($requestKey, (int) config('face.task_ttl'), json_encode([
                    'fingerprint' => $fingerprint, 'task_id' => $taskId, 'status' => 'succeeded',
                ], JSON_THROW_ON_ERROR));
                return ['task_id' => $taskId, 'status' => 'succeeded', 'cached' => true, 'report_id' => $cached];
            }
        }

        if (!$this->workerOnline($redis)) {
            throw new ApiError(503, 5001, 'AI 检测服务未启动，请稍后重试或跳过检测');
        }
        [$monthKey, $monthUsed] = $this->reserve($redis, $storeId, (string) $member['id'], $settings);
        $taskId = bin2hex(random_bytes(16));
        $directory = $this->temporaryDirectory();
        $path = $directory . DIRECTORY_SEPARATOR . $taskId . '.jpg';
        try {
            $upload->move($directory, $taskId . '.jpg');
            $job = [
                'task_id' => $taskId, 'member_id' => (string) $member['id'], 'store_id' => $storeId,
                'project_id' => $projectId, 'path' => $path, 'fingerprint' => $fingerprint,
                'cache_key' => $settings['ai_daily_cache'] ? $cacheKey : '', 'request_id' => $requestId,
                'consent_version' => self::CONSENT_VERSION, 'consented_at' => date('Y-m-d H:i:s'), 'month_key' => $monthKey,
                'daily_key' => $this->dailyKey((string) $member['id']), 'quota_reserved' => true,
            ];
            $this->writeTask($redis, $taskId, [
                'member_id' => (string) $member['id'], 'status' => 'queued', 'created_at' => time(),
            ]);
            $redis->setex($requestKey, (int) config('face.task_ttl'), json_encode([
                'fingerprint' => $fingerprint, 'task_id' => $taskId, 'status' => 'queued',
            ], JSON_THROW_ON_ERROR));
            $redis->lpush(self::QUEUE, json_encode($job, JSON_THROW_ON_ERROR));
        } catch (Throwable $error) {
            if (is_file($path)) @unlink($path);
            $this->releaseReservation($redis, $monthKey, $this->dailyKey((string) $member['id']));
            throw new ApiError(503, 9001, '暂时无法提交检测任务，请重试或跳过');
        }

        $limit = $settings['ai_month_limit'];
        if ($limit > 0 && $monthUsed >= (int) ceil($limit * 0.8)) {
            $warningKey = 'face:quota-warning:' . $storeId . ':' . date('Ym');
            if ($redis->set($warningKey, '1', 'EX', 3700000, 'NX')) {
                Log::warning('门店面诊月额度已达到 80%', ['store_id' => $storeId, 'used' => $monthUsed, 'limit' => $limit]);
            }
        }
        return ['task_id' => $taskId, 'status' => 'queued', 'cached' => false];
    }

    public function task(string $memberId, string $taskId): array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $taskId)) throw new ApiError(400, 1001, '面诊任务编号不正确');
        $redis = $this->redis();
        $raw = $redis->get(self::TASK_PREFIX . $taskId);
        $task = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($task) || !hash_equals((string) ($task['member_id'] ?? ''), $memberId)) {
            throw new ApiError(404, 404, '未找到这次面诊任务');
        }
        $result = array_intersect_key($task, array_flip(['status', 'report_id', 'cached', 'error_code', 'message', 'created_at']));
        $result['worker_online'] = $this->workerOnline($redis);
        return $result;
    }

    /** 队列进程写入心跳；处理模型调用最长耗时为 max_processing_seconds。 */
    public function touchHeartbeat(?Client $redis = null): void
    {
        $redis ??= $this->redis();
        $redis->setex(self::HEARTBEAT_KEY, max(30, (int) config('face.max_processing_seconds') + 20), (string) time());
    }

    public function workerOnline(?Client $redis = null): bool
    {
        try {
            return (int) ($redis ?? $this->redis())->exists(self::HEARTBEAT_KEY) === 1;
        } catch (Throwable) {
            return false;
        }
    }

    /** Worker 取一条 Redis 任务；队列空时最多阻塞一秒。 */
    public function processNext(): bool
    {
        $redis = $this->redis();
        $item = $redis->brpop(self::QUEUE, 1);
        if (!is_array($item) || !isset($item[1])) return false;
        $job = json_decode($item[1], true);
        if (is_array($job)) $this->process($redis, $job);
        return true;
    }

    private function process(Client $redis, array $job): void
    {
        $taskId = (string) ($job['task_id'] ?? '');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $taskId)) return;
        $path = $this->temporaryPath($taskId);
        $calledModel = false;
        $started = microtime(true);
        $this->updateTask($redis, $taskId, ['status' => 'processing']);
        try {
            if (!is_file($path) || !hash_equals($path, (string) ($job['path'] ?? ''))) {
                throw new ApiError(409, 4003, '检测照片已失效，请重拍');
            }
            $bytes = file_get_contents($path);
            if (!is_string($bytes) || strlen($bytes) > (int) config('face.max_image_bytes')) {
                throw new ApiError(409, 4003, '检测照片读取失败，请重拍');
            }
            $calledModel = true;
            $analysis = $this->model->analyze($bytes);
            $quality = $analysis['photo_quality'];
            if (!$quality['usable'] || $quality['face_count'] !== 1 || !$quality['frontal'] || $quality['occlusion']
                || $quality['face_area_ratio'] < 0.25 || $quality['face_area_ratio'] > 0.70) {
                throw new ApiError(422, 4001, $this->qualityMessage((string) $quality['reason'], $quality));
            }
            $guidance = $this->guidance($analysis, (int) $job['store_id']);
            $cost = max((int) $analysis['elapsed_ms'], (int) ((microtime(true) - $started) * 1000));
            $scanId = Db::transaction(function () use ($job, $analysis, $guidance, $cost): string {
                $id = Db::name('face_scan')->insertGetId([
                    'member_id' => $job['member_id'], 'store_id' => $job['store_id'], 'project_id' => $job['project_id'],
                    'image_path' => null, 'image_deleted_at' => date('Y-m-d H:i:s'),
                    'consent_version' => $job['consent_version'], 'consented_at' => $job['consented_at'],
                    'skin_type' => $analysis['skin_type'], 'skin_confidence' => $analysis['confidence'],
                    'issue_json' => json_encode($analysis['issues'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'metrics_json' => json_encode($analysis['metrics'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'result_json' => json_encode($analysis, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'script_snapshot' => json_encode($guidance, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'model' => $this->model->model(), 'cost_ms' => min($cost, 4294967295), 'status' => 1,
                ]);
                return (string) $id;
            });
            Db::name('scan_appointment')->where(['member_id' => $job['member_id'], 'status' => 1])->update(['status' => 3]);
            if (($job['cache_key'] ?? '') !== '') {
                $redis->setex($job['cache_key'], $this->secondsUntilTomorrow(), $scanId);
            }
            $this->updateTask($redis, $taskId, ['status' => 'succeeded', 'report_id' => $scanId]);
            $this->updateRequestStatus($redis, $job, 'succeeded');
        } catch (Throwable $error) {
            $code = $error instanceof ApiError ? $error->getCode() : 4003;
            $message = $error instanceof ApiError ? $error->getMessage() : '检测服务暂不可用，请重试或跳过';
            if (!$calledModel && !empty($job['quota_reserved'])) {
                $this->releaseReservation($redis, (string) $job['month_key'], (string) $job['daily_key']);
            }
            $this->recordFailure($job, $code, $cost = (int) ((microtime(true) - $started) * 1000));
            $this->updateTask($redis, $taskId, ['status' => 'failed', 'error_code' => $code, 'message' => $message]);
            $this->updateRequestStatus($redis, $job, 'failed');
            if (!$error instanceof ApiError) Log::warning('面诊任务失败', ['task_id' => $taskId, 'error_type' => get_class($error)]);
        } finally {
            if (is_file($path)) @unlink($path);
        }
    }

    private function recordFailure(array $job, int $code, int $cost): void
    {
        try {
            Db::name('face_scan')->insert([
                'member_id' => $job['member_id'], 'store_id' => $job['store_id'], 'project_id' => $job['project_id'],
                'image_path' => null, 'image_deleted_at' => date('Y-m-d H:i:s'),
                'consent_version' => $job['consent_version'], 'consented_at' => $job['consented_at'],
                'result_json' => json_encode(['error_code' => $code], JSON_THROW_ON_ERROR),
                'model' => $this->model->model(), 'cost_ms' => min($cost, 4294967295), 'status' => 2,
            ]);
        } catch (Throwable $error) {
            Log::warning('面诊失败记录无法写入', ['task_id' => $job['task_id'], 'error_type' => get_class($error)]);
        }
    }

    private function guidance(array $analysis, int $storeId): array
    {
        $rows = Db::name('script_template')->whereIn('store_id', [0, $storeId])->whereIn('tpl_type', [1, 2, 3, 4])
            ->where('status', 1)->order('store_id desc,priority desc,id asc')->select()->toArray();
        $templates = [];
        foreach ($rows as $row) $templates[(int) $row['tpl_type']][(string) $row['match_key']] ??= $row;
        $skin = $this->safeTemplate($templates[1][$analysis['skin_type']] ?? $templates[1]['default'] ?? null, 1, $storeId);
        $issues = [];
        foreach (array_slice($analysis['issues'], 0, 3) as $issue) {
            $template = $this->safeTemplate($templates[2][$issue['key']] ?? $templates[2]['default'] ?? null, 2, $storeId);
            $issues[] = ['key' => $issue['key'], 'title' => $template['title'], 'content' => $template['content']];
        }
        if (!$issues) $issues[] = $this->safeTemplate($templates[2]['default'] ?? null, 2, $storeId);
        $care = $this->safeTemplate($templates[3]['default'] ?? null, 3, $storeId);
        $diet = $this->safeTemplate($templates[4]['default'] ?? null, 4, $storeId);
        return ['skin' => $skin, 'issues' => $issues, 'care' => $care, 'diet' => $diet];
    }

    private function safeTemplate(?array $row, int $type, int $storeId): array
    {
        if ($row) {
            $title = (string) ($row['title'] ?? self::FALLBACKS[$type]['title']);
            $content = (string) ($row['content'] ?? '');
            if (!$this->containsForbidden($title . ' ' . $content) && trim($content) !== '') {
                return ['title' => $title, 'content' => $content];
            }
            Log::warning('面诊话术命中禁用词，已使用安全兜底', [
                'store_id' => $storeId, 'template_id' => $row['id'] ?? null, 'template_type' => $type,
            ]);
        }
        return self::FALLBACKS[$type];
    }

    private function containsForbidden(string $text): bool
    {
        return preg_match('/診斷|诊断|治疗|疗效|治愈|医美|医学检测|医用级/u', $text) === 1;
    }

    private function qualityMessage(string $reason, array $quality): string
    {
        if ($reason !== '') {
            foreach (['请正对镜头，露出完整面部', '请靠近一点或稍微远一点', '光线偏暗或偏亮，请调整', '照片模糊，请稳住手机', '请摘下口罩与眼镜'] as $allowed) {
                if ($reason === $allowed) return $allowed;
            }
        }
        if ((int) $quality['face_count'] !== 1 || !$quality['frontal']) return '请正对镜头，露出完整面部';
        if ((float) $quality['face_area_ratio'] < 0.25 || (float) $quality['face_area_ratio'] > 0.70) return '请靠近一点或稍微远一点';
        if ($quality['occlusion']) return '请摘下口罩与眼镜';
        return '照片不够清晰，请重新拍摄';
    }

    private function reserve(Client $redis, int $storeId, string $memberId, array $settings): array
    {
        $monthKey = 'face:usage:month:' . $storeId . ':' . date('Ym');
        $dailyKey = $this->dailyKey($memberId);
        $monthUsed = (int) $redis->incr($monthKey);
        $redis->expireat($monthKey, strtotime(date('Y-m-t 23:59:59')) + 1);
        if ($settings['ai_month_limit'] <= 0 || $monthUsed > $settings['ai_month_limit']) {
            $redis->decr($monthKey);
            throw new ApiError(429, 4002, '本门店本月检测额度已用完，可跳过检测继续选项目');
        }
        $dailyUsed = (int) $redis->incr($dailyKey);
        $redis->expireat($dailyKey, strtotime('tomorrow'));
        if ($dailyUsed > $settings['ai_daily_limit']) {
            $redis->decr($dailyKey);
            $redis->decr($monthKey);
            throw new ApiError(429, 4002, '今日检测次数已达上限，可跳过检测继续选项目');
        }
        return [$monthKey, $monthUsed];
    }

    private function releaseReservation(Client $redis, string $monthKey, string $dailyKey): void
    {
        try {
            if ((int) $redis->get($monthKey) > 0) $redis->decr($monthKey);
            if ((int) $redis->get($dailyKey) > 0) $redis->decr($dailyKey);
        } catch (Throwable) {
            // A lost quota counter expires at the month/day boundary; never keep the image for a retry.
        }
    }

    private function settings(int $storeId): array
    {
        $settings = [
            'ai_month_limit' => 3000,
            'ai_daily_limit' => (int) config('face.daily_limit'),
            'ai_daily_cache' => true,
        ];
        $rows = Db::name('sys_config')->whereIn('store_id', [0, $storeId])
            ->whereIn('config_key', array_keys($settings))->order('store_id asc')->select()->toArray();
        foreach ($rows as $row) {
            $settings[$row['config_key']] = json_decode($row['config_value'], true, 8, JSON_THROW_ON_ERROR);
        }
        $settings['ai_month_limit'] = max(0, min((int) $settings['ai_month_limit'], (int) config('face.month_limit')));
        $settings['ai_daily_limit'] = max(1, (int) $settings['ai_daily_limit']);
        $settings['ai_daily_cache'] = (bool) $settings['ai_daily_cache'] && (bool) config('face.cache_enabled');
        return $settings;
    }

    private function fingerprint(Client $redis, string $path): string
    {
        $key = 'face:cache-secret:' . date('Ymd');
        $redis->set($key, bin2hex(random_bytes(32)), 'EX', 86400, 'NX');
        $secret = hex2bin((string) $redis->get($key));
        return hash_hmac('sha256', hash_file('sha256', $path), $secret === false ? '' : $secret);
    }

    private function dailyKey(string $memberId): string
    {
        return 'face:usage:day:' . $memberId . ':' . date('Ymd');
    }

    private function secondsUntilTomorrow(): int
    {
        return max(1, strtotime('tomorrow') - time());
    }

    private function temporaryDirectory(): string
    {
        $directory = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'face-scan-temp';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new ApiError(503, 9001, '面诊临时存储不可用');
        }
        return $directory;
    }

    private function temporaryPath(string $taskId): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . $taskId . '.jpg';
    }

    private function positiveInt(mixed $value, string $label): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $value)) {
            throw new ApiError(400, 1001, $label . '编号不正确');
        }
        return (int) $value;
    }

    private function redis(): Client
    {
        return new Client(array_filter([
            'host' => config('customer.redis_host'), 'port' => config('customer.redis_port'),
            'password' => config('customer.redis_pass'), 'timeout' => 1.5, 'read_write_timeout' => 3,
        ]));
    }

    private function writeTask(Client $redis, string $taskId, array $task): void
    {
        $redis->setex(self::TASK_PREFIX . $taskId, (int) config('face.task_ttl'), json_encode($task, JSON_THROW_ON_ERROR));
    }

    private function updateTask(Client $redis, string $taskId, array $changes): void
    {
        $key = self::TASK_PREFIX . $taskId;
        $task = json_decode((string) $redis->get($key), true);
        if (!is_array($task)) $task = [];
        $this->writeTask($redis, $taskId, array_replace($task, $changes));
    }

    private function updateRequestStatus(Client $redis, array $job, string $status): void
    {
        $key = 'face:request:' . $job['member_id'] . ':' . hash('sha256', $job['request_id']);
        $saved = json_decode((string) $redis->get($key), true);
        if (is_array($saved) && ($saved['task_id'] ?? '') === $job['task_id']) {
            $saved['status'] = $status;
            $redis->setex($key, (int) config('face.task_ttl'), json_encode($saved, JSON_THROW_ON_ERROR));
        }
    }
}
