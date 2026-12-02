<?php

return [
    'login' => [
        'max_attempts' => (int) env('EBH_LOGIN_MAX_ATTEMPTS', 5),
        'window_seconds' => (int) env('EBH_LOGIN_WINDOW_SECONDS', 900),
    ],
    'session' => [
        'idle_timeout_seconds' => (int) env('EBH_SESSION_IDLE_TIMEOUT_SECONDS', 1800),
        'absolute_timeout_seconds' => (int) env('EBH_SESSION_ABSOLUTE_TIMEOUT_SECONDS', 28800),
    ],
];
