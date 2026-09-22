<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => false,
            'report' => false,
            'permissions' => [
                'file' => [
                    'public' => 0644,
                    'private' => 0600,
                ],
                'dir' => [
                    'public' => 0755,
                    'private' => 0700,
                ],
            ],
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('BACKBLAZE_KEY_ID', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('BACKBLAZE_APPLICATION_KEY', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('BACKBLAZE_REGION', env('AWS_DEFAULT_REGION', 'us-east-005')),
            'bucket' => env('BACKBLAZE_BUCKET', env('AWS_BUCKET')),
            'url' => env('CDN_URL', env('BACKBLAZE_CDN_URL', env('BACKBLAZE_URL', env('AWS_URL', 'https://cdn.nioxplay.com')))),
            'endpoint' => env('BACKBLAZE_ENDPOINT', env('AWS_ENDPOINT', 'https://s3.us-east-005.backblazeb2.com')),
            'use_path_style_endpoint' => env('BACKBLAZE_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', true)),
            'options' => [
                'ACL' => '',
            ],
            'throw' => false,
            'report' => false,
        ],

        'b2' => [
            'driver' => 's3',
            'key' => env('BACKBLAZE_KEY_ID', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('BACKBLAZE_APPLICATION_KEY', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('BACKBLAZE_REGION', env('AWS_DEFAULT_REGION', 'us-east-005')),
            'bucket' => env('BACKBLAZE_BUCKET', env('AWS_BUCKET')),
            'url' => env('CDN_URL', env('BACKBLAZE_CDN_URL', env('BACKBLAZE_URL', env('AWS_URL', 'https://cdn.nioxplay.com')))),
            'endpoint' => env('BACKBLAZE_ENDPOINT', env('AWS_ENDPOINT', 'https://s3.us-east-005.backblazeb2.com')),
            'use_path_style_endpoint' => env('BACKBLAZE_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', true)),
            'options' => [
                'ACL' => '',
            ],
            'throw' => false,
            'report' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
