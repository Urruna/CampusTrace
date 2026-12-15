<?php

declare(strict_types=1);

return [
    'app_name' => 'CampusTrace',
    'app_url' => 'http://localhost:8080',
    'timezone' => 'Asia/Shanghai',
    'debug' => false,

    'db_host' => '127.0.0.1',
    'db_port' => 3306,
    'db_name' => 'campustrace_baseline',
    'db_user' => 'campustrace_app',
    'db_password' => 'CHANGE_ME',
    'db_charset' => 'utf8mb4',

    'session_name' => 'CampusTraceSession',
    'session_idle_timeout' => 1800,
    'invite_attempt_limit' => 5,
    'invite_attempt_window' => 900,
    'invite_lock_seconds' => 900,
    'storage_dir' => dirname(__DIR__) . '/storage/baseline_images',
    'image_max_bytes' => 2097152,
    'image_max_dimension' => 5000,
    'image_max_pixels' => 12000000,
    'image_max_files' => 10,
    'image_jpeg_quality' => 88,
    'log_dir' => dirname(__DIR__) . '/storage/logs',
];

