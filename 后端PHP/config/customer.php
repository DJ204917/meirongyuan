<?php
declare(strict_types=1);

return [
    'wx_appid' => env('WX_APPID', ''),
    'wx_secret' => env('WX_SECRET', ''),
    'redis_host' => env('REDIS_HOST', '127.0.0.1'),
    'redis_port' => (int) env('REDIS_PORT', '6379'),
    'redis_pass' => env('REDIS_PASS', ''),
    'phone_key' => (string) env('MEMBER_PHONE_KEY', ''),
    'sms_driver' => (string) env('SMS_DRIVER', ''),
    'sms_access_id' => (string) env('SMS_ACCESS_KEY_ID', ''),
    'sms_access_secret' => (string) env('SMS_ACCESS_KEY_SECRET', ''),
    'sms_sign_name' => (string) env('SMS_SIGN_NAME', ''),
    'sms_template' => (string) env('SMS_TEMPLATE_CODE', ''),
];
