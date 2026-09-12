<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

class GeneratePostmanCollection extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'postman:generate';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Automatically generate a Postman collection from API routes';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Scanning routes and generating Postman Collection...');

        $collection = [
            'info' => [
                'name' => config('app.name', 'OTT Platform') . ' API Collection',
                'description' => 'Auto-generated Postman collection for App and Admin APIs.',
                'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            ],
            'item' => [],
            'variable' => [
                ['key' => 'base_url', 'value' => url('/')],
                ['key' => 'admin_token', 'value' => 'YOUR_ADMIN_TOKEN_HERE'],
                ['key' => 'user_token', 'value' => 'YOUR_USER_TOKEN_HERE'],
            ],
        ];

        $routes = Route::getRoutes()->get();
        $folders = [];

        foreach ($routes as $route) {
            $uri = $route->uri();
            
            // Only process our API routes
            if (!Str::startsWith($uri, ['api/', 'admin/api/'])) {
                continue;
            }

            $methods = array_filter($route->methods(), fn($m) => $m !== 'HEAD');
            $method = reset($methods) ?: 'GET';

            // Check for auth middleware
            $middlewares = $route->gatherMiddleware();
            $isProtected = in_array('auth:sanctum', $middlewares);

            // Group routing logic
            $group = Str::startsWith($uri, 'admin/api/') ? 'Admin API' : 'App API';
            $prefixIndex = Str::startsWith($uri, 'admin/api/') ? 3 : 2;
            
            $segments = explode('/', $uri);
            $subFolderRaw = $segments[$prefixIndex] ?? 'General';
            $subFolder = Str::title(str_replace(['-', '_'], ' ', $subFolderRaw));

            $headers = [
                ['key' => 'Accept', 'value' => 'application/json'],
            ];

            if (in_array($method, ['POST', 'PUT', 'PATCH'])) {
                $headers[] = ['key' => 'Content-Type', 'value' => 'application/json'];
            }

            if ($isProtected) {
                $tokenVar = $group === 'Admin API' ? '{{admin_token}}' : '{{user_token}}';
                $headers[] = ['key' => 'Authorization', 'value' => "Bearer $tokenVar"];
            }

            $postmanRequest = [
                'name' => $route->getName() ?: ('/' . $uri),
                'request' => [
                    'method' => $method,
                    'header' => $headers,
                    'url' => [
                        'raw' => '{{base_url}}/' . $uri,
                        'host' => ['{{base_url}}'],
                        'path' => explode('/', $uri)
                    ]
                ],
                'response' => []
            ];

            // Add empty raw JSON body for applicable request methods
            if (in_array($method, ['POST', 'PUT', 'PATCH'])) {
                $postmanRequest['request']['body'] = [
                    'mode' => 'raw',
                    'raw' => "{}"
                ];
            }

            // Build internal grouping array
            if (!isset($folders[$group])) {
                $folders[$group] = [];
            }
            if (!isset($folders[$group][$subFolder])) {
                $folders[$group][$subFolder] = [];
            }
            $folders[$group][$subFolder][] = $postmanRequest;
        }

        // Format array to Postman folder specification
        foreach ($folders as $groupName => $subFolders) {
            $groupItem = ['name' => $groupName, 'item' => []];
            foreach ($subFolders as $subFolderName => $requests) {
                $groupItem['item'][] = [
                    'name' => $subFolderName,
                    'item' => $requests
                ];
            }
            $collection['item'][] = $groupItem;
        }

        $json = json_encode($collection, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        
        $destination = base_path('postman-collection.json');
        file_put_contents($destination, $json);

        $this->info("Postman collection successfully generated at: {$destination}");
    }
}
