<?php
declare(strict_types=1);

$environment = (string) env('APP_ENV', 'production');
$requestedSimulation = (string) env('PAYMENT_SIMULATION', '0') === '1';

return [
    'environment' => $environment,
    // Simulation is impossible unless the server explicitly identifies as local.
    'simulation_enabled' => $environment === 'local' && $requestedSimulation,
];
