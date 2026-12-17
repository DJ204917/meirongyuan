<?php
declare(strict_types=1);

// HTTP 入口必须显式定义路由，业务控制器不允许通过默认路径直接访问。
return [
    'url_route_must' => true,
    'route_complete_match' => true,
];
