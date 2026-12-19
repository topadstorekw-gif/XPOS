<?php

// Only the system's own address (and any extra origins in XPOS_CORS_ORIGINS) may call the API from a browser.
$origins = array_filter(array_map(fn ($o) => rtrim(trim($o), '/'), explode(',', (string) env('XPOS_CORS_ORIGINS', ''))))
    ?: array_filter([rtrim((string) env('APP_URL', ''), '/')]);

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values($origins),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'Idempotency-Key', 'X-Requested-With', 'X-App-Version'],
    'exposed_headers' => ['Idempotent-Replayed', 'Content-Disposition'],
    'max_age' => 3600,
    'supports_credentials' => false,
];
