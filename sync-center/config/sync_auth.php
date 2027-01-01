<?php

return [
    'enabled' => filter_var(env('SYNC_AUTH_ENABLED', true), FILTER_VALIDATE_BOOL),
    'name' => env('SYNC_AUTH_NAME', 'SyncDeck Operator'),
    'username' => env('SYNC_AUTH_USERNAME', 'admin'),
    'email' => env('SYNC_AUTH_EMAIL', 'admin@syncdeck.local'),
    'password' => env('SYNC_AUTH_PASSWORD', ''),
    'password_hash' => env('SYNC_AUTH_PASSWORD_HASH', ''),
];
