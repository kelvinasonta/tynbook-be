<?php

$frontend = rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/');
$public = rtrim((string) env('PUBLIC_URL', ''), '/');
$admin = rtrim((string) env('ADMIN_URL', ''), '/');

return [
    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_unique(array_filter([
        $frontend,
        $public !== '' ? $public : null,
        $admin !== '' ? $admin : null,
        env('APP_ENV') === 'local' ? 'http://localhost:5173' : null,
        env('APP_ENV') === 'local' ? 'http://127.0.0.1:5173' : null,
        env('APP_ENV') === 'local' ? 'http://localhost:5174' : null,
        env('APP_ENV') === 'local' ? 'http://127.0.0.1:5174' : null,
        env('APP_ENV') === 'local' ? 'http://localhost:8081' : null,
        env('APP_ENV') === 'local' ? 'http://127.0.0.1:8081' : null,
        env('APP_ENV') === 'local' ? 'http://localhost:8082' : null,
        env('APP_ENV') === 'local' ? 'http://127.0.0.1:8082' : null,
        env('APP_ENV') === 'local' ? 'http://localhost:8083' : null,
        env('APP_ENV') === 'local' ? 'http://127.0.0.1:8083' : null,
        env('APP_ENV') === 'local' ? 'http://localhost:8080' : null,
    ]))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'Origin',
        'X-Organization-Id',
        'X-Business-Id',
        'X-Requested-With',
        'X-XSRF-TOKEN',
    ],

    'exposed_headers' => ['Content-Disposition'],

    'max_age' => 3600,

    'supports_credentials' => true,
];
