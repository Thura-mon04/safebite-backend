<?php

$configuredOrigins = array_filter(array_map(
    'trim',
    explode(',', (string) env('FRONTEND_ORIGINS', 'http://localhost:5173,http://127.0.0.1:5173')),
));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_values($configuredOrigins),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['Retry-After'],
    'max_age' => 0,
    'supports_credentials' => false,
];
