<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$app = new think\App();
$http = $app->http;
// 只以浏览器请求的路径分流。不允许通过 index.php 别名或 ?s= 改变业务端。
if (!is_string($path) || !preg_match('~\A/api/(?:[csa]/[a-zA-Z0-9][a-zA-Z0-9/_-]*|console|health|ready|pay/wechat/notify)\z~', $path)) {
    $response = \think\Response::create('', 'html', 404);
    $response->send();
    return;
}
$request = $app->request->setPathinfo(ltrim($path, '/'));
$response = $http->run($request);
$response->send();
$http->end($response);
