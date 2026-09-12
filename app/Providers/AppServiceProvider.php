<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->extend('url', function ($urlGenerator, $app) {
            return new class($app->make('router')->getRoutes(), $app->make('request'), $app->make('config')->get('app.asset_url')) extends \Illuminate\Routing\UrlGenerator {
                public function to($path, $extra = [], $secure = null)
                {
                    if (is_string($path)) {
                        $trimmed = ltrim($path, '/');
                        if (str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://')) {
                            // If local offline server is forcing local storage, rewrite S3 and cloud local URLs to point to local public storage
                            if (env('FORCE_LOCAL_STORAGE') === true || env('FORCE_LOCAL_STORAGE') === 'true') {
                                $bucket = config('filesystems.disks.s3.bucket', 'NioxPlay');
                                if (empty($bucket)) {
                                    $bucket = 'NioxPlay';
                                }
                                $pattern = '/' . preg_quote($bucket, '/') . '\//';
                                $parts = preg_split($pattern, $trimmed, 2);
                                if (count($parts) === 2) {
                                    return parent::to('storage/' . $parts[1], $extra, $secure);
                                }

                                if (str_contains($trimmed, '/storage/')) {
                                    $parts = explode('/storage/', $trimmed, 2);
                                    if (count($parts) === 2) {
                                        return parent::to('storage/' . $parts[1], $extra, $secure);
                                    }
                                }
                            }

                            // Check if it's an S3 URL and needs to be presigned
                            $endpoint = config('filesystems.disks.s3.endpoint');
                            $bucket = config('filesystems.disks.s3.bucket');
                            $cdnUrl = config('filesystems.disks.s3.url');
                            if ($endpoint && $bucket) {
                                $endpointHost = parse_url($endpoint, PHP_URL_HOST);
                                $cdnHost = $cdnUrl ? parse_url($cdnUrl, PHP_URL_HOST) : null;
                                $urlHost = parse_url($trimmed, PHP_URL_HOST);
                                if ($urlHost) {
                                    $isS3Endpoint = ($endpointHost && $urlHost === $endpointHost);
                                    $isCdnEndpoint = ($cdnHost && $urlHost === $cdnHost);
                                    
                                    if ($isS3Endpoint && str_contains($trimmed, '/' . $bucket . '/')) {
                                        $pattern = '/' . preg_quote($bucket, '/') . '\//';
                                        $parts = preg_split($pattern, $trimmed, 2);
                                        if (count($parts) === 2) {
                                            try {
                                                return \Illuminate\Support\Facades\Storage::disk('s3')->temporaryUrl($parts[1], now()->addHours(24));
                                            } catch (\Exception $e) {
                                                \Illuminate\Support\Facades\Log::error('URL Generator S3 Sign Error: ' . $e->getMessage());
                                            }
                                        }
                                    } elseif ($isCdnEndpoint) {
                                        $path = parse_url($trimmed, PHP_URL_PATH);
                                        if ($path) {
                                            $key = ltrim($path, '/');
                                            try {
                                                return \Illuminate\Support\Facades\Storage::disk('s3')->temporaryUrl($key, now()->addHours(24));
                                            } catch (\Exception $e) {
                                                \Illuminate\Support\Facades\Log::error('URL Generator S3 CDN Sign Error: ' . $e->getMessage());
                                            }
                                        }
                                    }
                                }
                            }
                            return $trimmed;
                        }
                    }
                    return parent::to($path, $extra, $secure);
                }
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        try {
            if (\Schema::hasTable('settings')) {
                // If local offline server is forcing local storage, override database configurations completely
                if (env('FORCE_LOCAL_STORAGE') === true || env('FORCE_LOCAL_STORAGE') === 'true') {
                    config(['filesystems.default' => 'public']);
                } else {
                    $storage = \Cache::remember('web_settings_storage', 86400, function () {
                        $row = \DB::table('settings')->select([
                            'storage_disk', 
                            'aws_access_key_id', 
                            'aws_secret_access_key', 
                            'aws_default_region', 
                            'aws_bucket', 
                            'aws_endpoint', 
                            'aws_url', 
                            'aws_use_path_style_endpoint'
                        ])->first();
                        return $row ? (array) $row : null;
                    });

                    if ($storage && (is_object($storage) || !is_array($storage))) {
                        \Illuminate\Support\Facades\Cache::forget('web_settings_storage');
                        $storage = null;
                    }

                    if ($storage && !empty($storage['storage_disk'])) {
                        $activeDisk = $storage['storage_disk'];
                        if ($activeDisk === 'local') {
                            $activeDisk = 'public'; // Map Local setting to Laravel's public disk for public URL accessibility
                        }
                        config(['filesystems.default' => $activeDisk]);
                        if ($storage['storage_disk'] === 's3') {
                            config([
                                'filesystems.disks.s3.key' => $storage['aws_access_key_id'] ?? null,
                                'filesystems.disks.s3.secret' => $storage['aws_secret_access_key'] ?? null,
                                'filesystems.disks.s3.region' => $storage['aws_default_region'] ?? null,
                                'filesystems.disks.s3.bucket' => $storage['aws_bucket'] ?? null,
                                'filesystems.disks.s3.endpoint' => $storage['aws_endpoint'] ?? null,
                                'filesystems.disks.s3.url' => $storage['aws_url'] ?? null,
                                'filesystems.disks.s3.use_path_style_endpoint' => (bool) ($storage['aws_use_path_style_endpoint'] ?? true),
                            ]);
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            // Silence exceptions during database setup or artisan command executions
        }
    }
}
