<?php
declare(strict_types=1);

use app\common\library\CustomerSessions;
use app\common\library\FaceModelClient;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = new think\App();
$app->initialize();
if (PHP_SAPI !== 'cli' || config('database.connections.mysql.hostname') !== '127.0.0.1'
    || !preg_match('/_(dev|test)$/', config('database.connections.mysql.database'))
    || config('customer.redis_host') !== '127.0.0.1') {
    throw new RuntimeException('此测试只能使用本机开发环境');
}
if (!(new FaceModelClient())->configured()) {
    echo "跳过：AI_API_KEY 未配置，无法真实联调\n";
    exit(0);
}

function liveApi(string $path, ?array $multipart, string $token): array
{
    $request = curl_init('http://127.0.0.1:8000' . $path);
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token]];
    if ($multipart !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $multipart;
    }
    curl_setopt_array($request, $options);
    $raw = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    $length = curl_getinfo($request, CURLINFO_HEADER_SIZE);
    $body = $raw === false ? [] : json_decode(substr($raw, $length), true);
    if ($status !== 200 || ($body['code'] ?? null) !== 0) {
        throw new RuntimeException("$path 实际 HTTP {$status}，业务码 " . ($body['code'] ?? '无') . '：' . ($body['msg'] ?? ''));
    }
    return $body['data'] ?? $body;
}

$memberId = Db::name('member')->insertGetId(['name' => '真实联调会员', 'member_no' => 'live' . bin2hex(random_bytes(8))]);
$token = bin2hex(random_bytes(32));
$redis = $app->make(CustomerSessions::class)->redis();
$redis->setex('c:token:' . hash('sha256', $token), 300, (string) $memberId);
$store = Db::name('sys_store')->where('status', 1)->order('id')->find();
$project = Db::name('project')->alias('p')->join('category c', 'c.id = p.category_id')
    ->where(['p.need_scan' => 1, 'p.status' => 1, 'c.top' => 1])->field('p.id')->order('p.id')->find();
$requestId = 'live_' . bin2hex(random_bytes(8));
$taskId = '';
try {
    if (!$store || !$project) throw new RuntimeException('缺少可用门店或需面诊项目');
    $jpeg = __DIR__ . '/assets/face-frontal.jpg';
    $submitted = liveApi('/api/c/face-scans', [
        'image' => new CURLFile($jpeg, 'image/jpeg', 'face.jpg'),
        'project_id' => (string) $project['id'], 'store_id' => (string) $store['id'],
        'request_id' => $requestId, 'consent' => '1', 'consent_version' => 'face-analysis-v3',
    ], $token);
    $taskId = $submitted['task_id'];
    echo "上传成功 task={$taskId}，等待 worker 分析…\n";
    $task = [];
    for ($i = 0; $i < 45; $i++) {
        sleep(2);
        $task = liveApi('/api/c/face-tasks/' . $taskId, null, $token);
        if (in_array($task['status'], ['succeeded', 'failed'], true)) break;
    }
    if (($task['status'] ?? '') !== 'succeeded') {
        throw new RuntimeException('任务未成功：' . json_encode($task, JSON_UNESCAPED_UNICODE));
    }
    $detail = liveApi('/api/c/member/scans/' . $task['report_id'], null, $token);
    $report = $detail['report'];
    echo "通过：真实模型报告 water=" . ($report['metrics']['water_pct'] ?? '?')
        . ' skin=' . ($report['skin_type'] ?? '?')
        . ' issues=' . count($report['issues'] ?? [])
        . ' guidance=' . count($report['guidance'] ?? []) . "\n";
} finally {
    if ($taskId !== '') $redis->del('face:task:' . $taskId);
    $redis->del('face:request:' . $memberId . ':' . hash('sha256', $requestId));
    $redis->del('c:token:' . hash('sha256', $token));
    if ($store) {
        $monthKey = 'face:usage:month:' . $store['id'] . ':' . date('Ym');
        if ((int) $redis->get($monthKey) > 0) $redis->decr($monthKey);
    }
    $redis->del('face:usage:day:' . $memberId . ':' . date('Ymd'));
    Db::name('scan_appointment')->where('member_id', $memberId)->delete();
    Db::name('face_scan')->where('member_id', $memberId)->delete();
    Db::name('member')->where('id', $memberId)->delete();
}