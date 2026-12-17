<?php
declare(strict_types=1);

return [
    'default' => 'mysql',
    'auto_timestamp' => 'datetime',
    'datetime_field' => 'created_at,updated_at',
    'datetime_format' => 'Y-m-d H:i:s',
    'connections' => [
        'mysql' => [
            'type' => 'mysql',
            'hostname' => env('DB_HOST', '127.0.0.1'),
            'hostport' => env('DB_PORT', '3306'),
            'database' => env('DB_NAME', 'tangkuai_beauty_dev'),
            'username' => env('DB_USER', 'tangkuai_dev'),
            'password' => env('DB_PASS', ''),
            'charset' => 'utf8mb4',
            'prefix' => '',
            'trigger_sql' => false,
            'params' => [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                (PHP_VERSION_ID >= 80400 ? \Pdo\Mysql::ATTR_INIT_COMMAND : PDO::MYSQL_ATTR_INIT_COMMAND)
                    => "SET time_zone = '+08:00'",
            ],
        ],
    ],
];
