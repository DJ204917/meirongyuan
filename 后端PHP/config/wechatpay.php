<?php
declare(strict_types=1);

return [
    'merchant_id' => (string) env('WXPAY_MCHID', ''),
    'merchant_serial' => (string) env('WXPAY_MERCHANT_SERIAL', ''),
    'merchant_key_path' => (string) env('WXPAY_MERCHANT_KEY_PATH', ''),
    'api_v3_key' => (string) env('WXPAY_KEY', ''),
    'public_key_id' => (string) env('WXPAY_PUBLIC_KEY_ID', ''),
    'public_key_path' => (string) env('WXPAY_PUBLIC_KEY_PATH', ''),
    'notify_url' => (string) env('WXPAY_NOTIFY_URL', ''),
];
