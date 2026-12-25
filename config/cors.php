<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // The app's own origins are always allowed; CORS_ALLOWED_ORIGINS can only add
    // to them, so a wrong value in .env cannot take the live site down.
    'allowed_origins' => array_values(array_unique(array_filter(array_merge([
        'https://zaku.abysoft.my.id',
        'https://www.zaku.abysoft.my.id',
        'http://localhost:8000',
        'http://127.0.0.1:8000',
    ], array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 7200,

    'supports_credentials' => true,

];
