<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (is_string($path) && preg_match('~\A/admin/(?:style\.css|app\.js)\z~', $path)) {
    return false;
}
if (is_string($path) && preg_match('~\A/(?:assets/photos/[a-z0-9_-]+|uploads/catalog/[a-f0-9]{32})\.(?:jpg|png|webp)\z~', $path)
    && is_file(__DIR__ . $path)) {
    return false;
}
if (is_string($path) && preg_match('~\A/(?:assets/video/[a-z0-9_-]+|uploads/video/[a-f0-9]{32})\.mp4\z~', $path)
    && is_file(__DIR__ . $path)) {
    return false;
}

// 本地 PHP 开发服务器的请求统一交给 ThinkPHP。
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
require __DIR__ . '/index.php';
