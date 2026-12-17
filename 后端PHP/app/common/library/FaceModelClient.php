<?php
declare(strict_types=1);

namespace app\common\library;

use app\common\http\ApiError;

/** 服务端视觉模型客户端；兼容 OpenAI Chat Completions 多模态请求格式。 */
final class FaceModelClient
{
    private const SKIN_TYPES = ['dry', 'oily', 'normal', 'mixed'];
    private const ISSUE_NAMES = [
        'acne' => '痘痘', 'pore' => '毛孔粗大', 'spot' => '色斑',
        'redness' => '红血丝', 'blackhead' => '黑头', 'dull' => '肤色暗沉',
    ];

    public function configured(): bool
    {
        $url = parse_url(config('face.base_url'));
        $localHttp = ($url['scheme'] ?? '') === 'http' && in_array($url['host'] ?? '', ['127.0.0.1', 'localhost'], true)
            && config('face.environment') === 'local';
        return extension_loaded('curl') && extension_loaded('fileinfo')
            && is_array($url) && in_array($url['scheme'] ?? '', ['https', 'http'], true)
            && (($url['scheme'] ?? '') === 'https' || $localHttp)
            && isset($url['host']) && !isset($url['user']) && !isset($url['pass']) && !isset($url['query']) && !isset($url['fragment'])
            && config('face.provider_name') !== '' && trim(config('face.api_key')) !== ''
            && preg_match('~\A[A-Za-z0-9._:/-]{1,128}\z~', config('face.model')) === 1;
    }

    public function model(): string
    {
        return substr((string) config('face.model'), 0, 32);
    }

    /** 图片只通过后端发送，模型响应必须满足说明书定义的结构。 */
    public function analyze(string $imageBytes): array
    {
        if (!$this->configured()) {
            throw new ApiError(503, 5001, 'AI 面诊服务尚未配置，请联系管理员');
        }
        $started = microtime(true);
        $image = 'data:image/jpeg;base64,' . base64_encode($imageBytes);
        $prompt = [
            ['role' => 'system', 'content' => '你是皮肤图像状态分析工具。只识别图像，不作疾病诊断、不提供治疗方案或疗效承诺，不输出护理建议。只返回符合要求的 JSON。'],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => '先判断照片是否可用于分析：必须恰好有一张清晰正脸，面部占画面 25% 至 70%，无遮挡，光线与清晰度适合观察。不可用时 photo_quality.usable=false，并在 reason 中只使用以下提示之一：请正对镜头，露出完整面部；请靠近一点或稍微远一点；光线偏暗或偏亮，请调整；照片模糊，请稳住手机；请摘下口罩与眼镜。可用时按样例输出 JSON：{"skin_type":"dry","confidence":0.82,"issues":[{"key":"pore","confidence":0.71}],"metrics":{"water_pct":42,"collagen_level":3,"texture_level":2},"summary_key":"dry","photo_quality":{"usable":true,"face_count":1,"face_area_ratio":0.42,"frontal":true,"occlusion":false,"reason":""}}。肤质枚举 dry/oily/normal/mixed；问题项枚举 acne/pore/spot/redness/blackhead/dull；量化范围 water_pct 为 0-100，collagen_level 和 texture_level 为 1-5。issues 可为空数组。所有置信度为 0-1。'],
                ['type' => 'image_url', 'image_url' => ['url' => $image]],
            ]],
        ];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $remainingMs = (int) ((config('face.max_processing_seconds') - (microtime(true) - $started)) * 1000);
            if ($remainingMs < 1000) break;
            $response = $this->request($prompt, $remainingMs);
            $content = $response['choices'][0]['message']['content'] ?? null;
            if (is_array($content)) {
                $content = implode('', array_map(static fn ($part) => is_array($part) ? (string) ($part['text'] ?? '') : '', $content));
            }
            if (is_string($content)) {
                $content = trim($content);
                if (preg_match('/\A```(?:json)?\s*(.*?)\s*```\z/is', $content, $match)) $content = trim($match[1]);
                $decoded = json_decode($content, true);
                if (($decoded['photo_quality']['usable'] ?? null) === false) {
                    $reason = $decoded['photo_quality']['reason'] ?? '';
                    return ['photo_quality' => ['usable'=>false, 'reason'=>is_string($reason) ? $reason : '',
                        'face_count'=>0, 'frontal'=>false, 'occlusion'=>false, 'face_area_ratio'=>0]];
                }
                if (is_array($decoded) && $this->validShape($decoded)) {
                    return $this->normalize($decoded) + ['elapsed_ms' => (int) ((microtime(true) - $started) * 1000)];
                }
            }
        }
        throw new ApiError(502, 4003, '检测结果格式异常，请换一张照片重试');
    }

    private function request(array $messages, int $timeoutMs): array
    {
        $url = rtrim((string) config('face.base_url'), '/') . '/chat/completions';
        $body = json_encode([
            'model' => config('face.model'), 'messages' => $messages,
            'response_format' => ['type' => 'json_object'], 'temperature' => 0.2,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => min(2500, $timeoutMs), CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json',
                'Authorization: Bearer ' . config('face.api_key')],
            CURLOPT_POSTFIELDS => $body, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        unset($curl);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if ($status === 429 && ($decoded['error']['code'] ?? null) === 'SetLimitExceeded') {
            throw new ApiError(429, 4002, '豆包免费检测额度已用完，可跳过检测继续选项目');
        }
        if (!is_string($raw) || $status < 200 || $status >= 300) {
            throw new ApiError(502, 4003, $status === 0 ? 'AI 服务响应超时，请重试或跳过检测' : 'AI 服务暂不可用，请重试或跳过检测');
        }
        return is_array($decoded) ? $decoded : [];
    }

    private function validShape(array $data): bool
    {
        $quality = $data['photo_quality'] ?? null;
        $metrics = $data['metrics'] ?? null;
        if (!in_array($data['skin_type'] ?? null, self::SKIN_TYPES, true)
            || !is_numeric($data['confidence'] ?? null) || (float) $data['confidence'] < 0 || (float) $data['confidence'] > 1
            || !is_array($data['issues'] ?? null) || !array_is_list($data['issues']) || !is_array($metrics) || !is_array($quality)
            || ($data['summary_key'] ?? null) !== $data['skin_type']
            || !is_numeric($metrics['water_pct'] ?? null) || (float) $metrics['water_pct'] < 0 || (float) $metrics['water_pct'] > 100
            || !is_numeric($metrics['collagen_level'] ?? null) || (float) $metrics['collagen_level'] < 1 || (float) $metrics['collagen_level'] > 5
            || !is_numeric($metrics['texture_level'] ?? null) || (float) $metrics['texture_level'] < 1 || (float) $metrics['texture_level'] > 5
            || !is_bool($quality['usable'] ?? null) || !is_int($quality['face_count'] ?? null)
            || !is_numeric($quality['face_area_ratio'] ?? null) || !is_bool($quality['frontal'] ?? null)
            || !is_bool($quality['occlusion'] ?? null)) {
            return false;
        }
        foreach ($data['issues'] as $issue) {
            if (!is_array($issue) || !is_string($issue['key'] ?? null)
                || !is_numeric($issue['confidence'] ?? null) || (float) $issue['confidence'] < 0 || (float) $issue['confidence'] > 1) {
                return false;
            }
        }
        return true;
    }

    private function normalize(array $data): array
    {
        $issues = [];
        foreach ($data['issues'] as $issue) {
            $key = $issue['key'];
            if (!isset(self::ISSUE_NAMES[$key])) continue;
            $issues[$key] = ['key' => $key, 'name' => self::ISSUE_NAMES[$key], 'confidence' => round((float) $issue['confidence'], 2)];
        }
        $issues = array_values($issues);
        usort($issues, static fn (array $a, array $b): int => $b['confidence'] <=> $a['confidence']);
        return [
            'skin_type' => $data['skin_type'], 'confidence' => round((float) $data['confidence'], 2),
            'issues' => $issues,
            'metrics' => [
                'water_pct' => (int) round((float) $data['metrics']['water_pct']),
                'collagen_level' => (int) round((float) $data['metrics']['collagen_level']),
                'texture_level' => (int) round((float) $data['metrics']['texture_level']),
            ],
            'summary_key' => $data['skin_type'], 'photo_quality' => [
                'usable' => $data['photo_quality']['usable'], 'face_count' => (int) $data['photo_quality']['face_count'],
                'face_area_ratio' => (float) $data['photo_quality']['face_area_ratio'],
                'frontal' => $data['photo_quality']['frontal'], 'occlusion' => $data['photo_quality']['occlusion'],
                'reason' => '',
            ],
        ];
    }
}
