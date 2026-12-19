<?php

return [
    // base64 Ed25519 secret key (64 bytes). Generate with: php artisan license:keygen
    'private_key' => env('LICENSE_PRIVATE_KEY'),
    'public_key' => env('LICENSE_PUBLIC_KEY'),

    // Minutes a client may keep working without reaching this server
    'grace_minutes' => (int) env('LICENSE_GRACE_MINUTES', 120),
];
