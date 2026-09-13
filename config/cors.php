<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Seamlessly supports local bus streaming (192.168.4.1, localhost:8080)
    | and local development (*.test, localhost).
    |
    */

    'paths' => [
        'api/*',
        'admin/api/*',
        'sanctum/csrf-cookie',
        'storage/*',
    ],

    'allowed_methods' => ['*'],

    'allowed_origins' => [
        'https://admin.nioxplay.com',
        'https://nioxplay.com',
        'https://creators.nioxplay.com',
        'https://ads.nioxplay.com',
        'https://nioxon.ink',
        'http://localhost:5173',
        'http://localhost:5174',
        'http://localhost:5175',
        'http://localhost:5176',
        'http://localhost:3000',
        'http://localhost:8080',
    ],

    'allowed_origins_patterns' => [
        '#^https?://localhost(:[0-9]+)?$#',
        '#^https?://127\.0\.0\.1(:[0-9]+)?$#',
        '#^https?://.*\.test(:[0-9]+)?$#',
        '#^https?://.*\.local(:[0-9]+)?$#',
        '#^https?://192\.168\..*$#',
        '#^https?://10\..*$#',
        '#^https?://.*\.nioxplay\.com$#',
        '#^https?://.*\.nioxon\.cloud$#',
        '#^https?://.*\.nioxon\.ink$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Authorization'],

    'max_age' => 86400,

    'supports_credentials' => true,

];
