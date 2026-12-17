<?php
declare(strict_types=1);

return [
    'commands' => [
        'reminder:generate' => app\command\GenerateReminders::class,
        'db:migrate' => app\command\DatabaseMigrate::class,
        'admin:create' => app\command\AdminCreate::class,
        'order:close-timeout' => app\command\CloseOnlineOrders::class,
        'face:worker' => app\command\FaceScanWorker::class,
    ],
];
