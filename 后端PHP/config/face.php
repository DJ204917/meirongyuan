<?php
declare(strict_types=1);

return [
    'base_url' => rtrim((string) (env('AI_BASE_URL', '') ?: 'https://ark.cn-beijing.volces.com/api/v3'), '/'),
    'api_key' => (string) env('AI_API_KEY', ''),
    'model' => (string) env('AI_MODEL', ''),
    'provider_name' => trim((string) env('AI_PROVIDER_NAME', '')) ?: '火山方舟豆包',
    'environment' => (string) env('APP_ENV', 'production'),
    'month_limit' => max(0, (int) env('AI_MONTH_LIMIT', '3000')),
    'queue' => 'face:queue',
    'daily_limit' => max(1, (int) env('AI_DAILY_LIMIT', '10')),
    'max_image_bytes' => 1048576,
    'max_processing_seconds' => max(12, (int) env('AI_MAX_PROCESSING_SECONDS', '30')),
    'task_ttl' => 7200,
    'cache_enabled' => true,
];
