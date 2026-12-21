<?php


return [
    'api_url' => env('NIOXADS_API_URL', 'https://nioxapi.test'),
    'device_id' => env('NIOXADS_DEVICE_ID'),
    'api_token' => env('NIOXADS_API_TOKEN', env('NIOXADS_DEVICE_TOKEN')),
];
