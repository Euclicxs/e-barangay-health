<?php
/**
 * Example configuration. Copy to config.local.php and adjust.
 * config.local.php is gitignored and takes precedence.
 */
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'e_barangay_health',
        'user' => 'root',
        'password' => '',
    ],
    'app' => [
        'base_path' => '/e-barangay-health',
        'timezone' => 'Asia/Manila',
        'debug' => false,
        'session_name' => 'EBH_SESSION',
        'idle_timeout' => 1800,
        'absolute_timeout' => 28800,
        'login_max_attempts' => 5,
        'login_window' => 900,
    ],
];
