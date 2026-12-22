<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class SyncFromCloudCommand extends Command
{
    protected $signature = 'ott:sync-cloud
        {--force : Force sync even if errors occur}
        {--images-only : Sync catalog database and images/posters/subtitles only (skip large video/HLS files)}
        {--videos-only : Sync catalog database and video/HLS files only (skip images/posters/subtitles)}
        {--videos-first : Download videos/HLS streams before images}';

    protected $description = 'Synchronize content catalog database and media assets (including CDN & HLS chunks) from cloud server to local server.';

    protected array $visitedDownloads = [];

    protected array $stats = [
        'downloaded' => 0,
        'cached' => 0,
        'missing' => 0,
        'failed' => 0,
        'bytes' => 0,
    ];

    public function handle(): int
    {
        $serverUrl = config('services.cloud_sync.server_url');
        $token = config('services.cloud_sync.token');

        if (empty($serverUrl) || empty($token)) {
            $this->error('Error: Cloud Sync Server URL or Token is not configured in .env.');
            $this->comment('Please define CLOUD_SERVER_URL and CLOUD_SYNC_TOKEN in your local .env file.');
            return Command::FAILURE;
        }

        $publicRoot = Storage::disk('public')->path('');
        if (!is_dir($publicRoot) && !@mkdir($publicRoot, 0775, true) && !is_dir($publicRoot)) {
            $this->error("Storage directory could not be created: {$publicRoot}");
            return Command::FAILURE;
        }
        if (!is_writable($publicRoot)) {
            $this->error("Storage directory is not writable by current user: {$publicRoot}");
            $this->comment('Run with www-data or fix ownership: sudo chown -R www-data:www-data ' . dirname($publicRoot));
            return Command::FAILURE;
        }
        if (!is_link(public_path('storage')) && !is_dir(public_path('storage'))) {
            try {
                Artisan::call('storage:link');
            } catch (\Throwable $e) {
                $this->warn('Could not verify public/storage symlink: ' . $e->getMessage());
            }
        }

        $this->info('====================================================');
        $this->info('Starting OTT Cloud-to-Local Catalog Sync...');
        $this->info('Cloud Endpoint: ' . $serverUrl);
        $this->info('====================================================');

        try {
            $response = Http::withoutVerifying()
                ->withToken($token)
                ->withOptions([
                    'force_ip_resolve' => 'v4',
                    'connect_timeout' => 15,
                    'timeout' => 180,
                ])
                ->get(rtrim($serverUrl, '/') . '/api/v1/sync/cloud-data');

            if (!$response->successful()) {
                $this->error('Failed to connect to cloud server. HTTP Status: ' . $response->status());
                return Command::FAILURE;
            }

            $payload = $response->json();
            if (empty($payload['status']) || empty($payload['data'])) {
                $this->error('Invalid payload format received from cloud server.');
                return Command::FAILURE;
            }

            $data = $payload['data'];
        } catch (\Throwable $e) {
            $this->error('HTTP request error: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $this->info('Fetched cloud catalog payload. Updating local database tables...');

        $isMysql = DB::getDriverName() === 'mysql';
        try {
            if ($isMysql) {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
            }

            DB::transaction(function () use ($data) {
                foreach ($data as $table => $rows) {
                    if (!Schema::hasTable($table)) {
                        continue;
                    }
                    $this->comment("Updating table: {$table} (" . count($rows) . ' rows)...');

                    $columnsMeta = Schema::getColumns($table);
                    $allowedColumns = [];
                    $requiredDefaults = [];
                    foreach ($columnsMeta as $colInfo) {
                        $colName = $colInfo['name'];
                        $allowedColumns[$colName] = true;

                        if (empty($colInfo['nullable']) && $colInfo['default'] === null && empty($colInfo['auto_increment'])) {
                            $typeName = strtolower((string) ($colInfo['type_name'] ?? ''));
                            if (str_contains($typeName, 'int') || str_contains($typeName, 'decimal') || str_contains($typeName, 'float') || str_contains($typeName, 'double') || str_contains($typeName, 'bit')) {
                                $requiredDefaults[$colName] = 0;
                            } elseif (str_contains($typeName, 'datetime') || str_contains($typeName, 'timestamp')) {
                                $requiredDefaults[$colName] = now()->toDateTimeString();
                            } elseif ($typeName === 'date') {
                                $requiredDefaults[$colName] = now()->toDateString();
                            } else {
                                $requiredDefaults[$colName] = '';
                            }
                        }
                    }

                    DB::table($table)->delete();

                    $filteredRows = [];
                    foreach ($rows as $r) {
                        $raw = (array) $r;
                        $row = array_intersect_key($raw, $allowedColumns);

                        // Map cloud legacy column equivalents if target column missing
                        if ($table === 'series' && isset($allowedColumns['series_genre_id']) && !isset($row['series_genre_id'])) {
                            $row['series_genre_id'] = (string) ($raw['series_genres'] ?? '');
                        }

                        foreach ($row as $k => $v) {
                            if (is_array($v) || is_object($v)) {
                                $row[$k] = json_encode($v);
                            }
                        }

                        foreach ($requiredDefaults as $reqCol => $fallbackVal) {
                            if (!array_key_exists($reqCol, $row) || $row[$reqCol] === null) {
                                $row[$reqCol] = $fallbackVal;
                            }
                        }

                        $filteredRows[] = $row;
                    }

                    $chunks = array_chunk($filteredRows, 200);
                    foreach ($chunks as $chunk) {
                        if (!empty($chunk)) {
                            DB::table($table)->insert($chunk);
                        }
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->error('Database write error during synchronization: ' . $e->getMessage());
            if (!$this->option('force')) {
                return Command::FAILURE;
            }
        } finally {
            if ($isMysql) {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        }

        Cache::forget('web_settings');
        Cache::forget('web_settings_storage');
        if (function_exists('clear_api_cache')) {
            clear_api_cache();
        }

        $settings = Schema::hasTable('settings') ? DB::table('settings')->first() : null;
        if ($settings && ($settings->storage_disk ?? '') === 's3' && !empty($settings->aws_access_key_id)) {
            config([
                'filesystems.disks.s3.key' => $settings->aws_access_key_id,
                'filesystems.disks.s3.secret' => $settings->aws_secret_access_key,
                'filesystems.disks.s3.region' => $settings->aws_default_region,
                'filesystems.disks.s3.bucket' => $settings->aws_bucket,
                'filesystems.disks.s3.endpoint' => $settings->aws_endpoint,
                'filesystems.disks.s3.use_path_style_endpoint' => (bool) $settings->aws_use_path_style_endpoint,
            ]);
        }

        $bucket = $settings->aws_bucket ?? env('AWS_BUCKET', 'niox-main-bucket');
        $rawMediaUrls = $this->collectMediaUrls();

        // Filter out non-syncable third-party URLs (e.g. YouTube) up-front and partition images vs videos
        $imageUrls = [];
        $videoUrls = [];
        foreach ($rawMediaUrls as $url) {
            if (!$this->extractRelativePath((string) $url, $bucket)) {
                continue;
            }
            if ($this->isVideoOrPlaylistUrl((string) $url)) {
                $videoUrls[] = $url;
            } else {
                $imageUrls[] = $url;
            }
        }

        if ($this->option('images-only') && $this->option('videos-only')) {
            $this->error('Cannot combine --images-only and --videos-only.');
            return Command::FAILURE;
        }

        if ($this->option('images-only')) {
            $videoUrls = [];
        } elseif ($this->option('videos-only')) {
            $imageUrls = [];
        }

        $queue = $this->option('videos-first')
            ? array_merge($videoUrls, $imageUrls)
            : array_merge($imageUrls, $videoUrls);

        if (empty($queue)) {
            $this->info('No downloadable cloud media assets found.');
            return Command::SUCCESS;
        }

        $this->info(sprintf(
            'Found %d syncable assets (%d images/subtitles, %d videos/HLS). Streaming via CDN first...',
            count($queue),
            count($imageUrls),
            count($videoUrls)
        ));

        $startedAt = microtime(true);
        $total = count($queue);
        foreach ($queue as $idx => $url) {
            $this->downloadFile((string) $url, $settings, [
                'index' => $idx + 1,
                'total' => $total,
            ]);
        }

        if (function_exists('clear_api_cache')) {
            clear_api_cache();
        }

        $elapsed = round(microtime(true) - $startedAt, 1);
        $this->newLine();
        $this->info(sprintf(
            'Sync Summary (%ss): Downloaded=%d (%s) | Cached=%d | Missing(404)=%d | Failed=%d',
            $elapsed,
            $this->stats['downloaded'],
            $this->formatBytes($this->stats['bytes']),
            $this->stats['cached'],
            $this->stats['missing'],
            $this->stats['failed']
        ));
        $this->info('OTT Catalog & Media Sync Completed Successfully!');

        return Command::SUCCESS;
    }

    protected function isVideoOrPlaylistUrl(string $url): bool
    {
        $path = strtolower((string) strtok($url, '?'));
        return (bool) preg_match('/\.(mp4|mov|m4v|webm|mkv|avi|ts|m4s|m3u8)$/', $path);
    }

    protected function collectMediaUrls(): array
    {
        $urls = [];

        if (Schema::hasTable('movie_videos')) {
            foreach (DB::table('movie_videos')->get() as $movie) {
                foreach (['video_image_thumb', 'video_image', 'trailer_url', 'video_url', 'video_url_480', 'video_url_720', 'video_url_1080', 'download_url', 'subtitle_url1', 'subtitle_url2', 'subtitle_url3'] as $field) {
                    if (!empty($movie->$field)) $urls[] = $movie->$field;
                }
            }
        }

        if (Schema::hasTable('episodes')) {
            foreach (DB::table('episodes')->get() as $episode) {
                foreach (['video_image', 'video_url', 'video_url_480', 'video_url_720', 'video_url_1080', 'download_url', 'subtitle_url1', 'subtitle_url2', 'subtitle_url3'] as $field) {
                    if (!empty($episode->$field)) $urls[] = $episode->$field;
                }
            }
        }

        if (Schema::hasTable('series')) {
            foreach (DB::table('series')->get() as $s) {
                if (!empty($s->series_poster)) $urls[] = $s->series_poster;
            }
        }

        if (Schema::hasTable('season')) {
            foreach (DB::table('season')->get() as $season) {
                if (!empty($season->season_poster)) $urls[] = $season->season_poster;
                if (!empty($season->trailer_url)) $urls[] = $season->trailer_url;
            }
        }

        if (Schema::hasTable('slider')) {
            foreach (DB::table('slider')->get() as $slider) {
                if (!empty($slider->slider_image)) $urls[] = $slider->slider_image;
                if (!empty($slider->slider_image_mobile)) $urls[] = $slider->slider_image_mobile;
            }
        }

        if (Schema::hasTable('language')) {
            foreach (DB::table('language')->get() as $lang) {
                if (!empty($lang->language_image)) $urls[] = $lang->language_image;
            }
        }

        if (Schema::hasTable('actor_director')) {
            foreach (DB::table('actor_director')->get() as $actor) {
                if (!empty($actor->ad_image)) $urls[] = $actor->ad_image;
            }
        }

        if (Schema::hasTable('creator_contents')) {
            foreach (DB::table('creator_contents')->get() as $c) {
                foreach (['video_url', 'trailer_url', 'thumbnail', 'thumbnail_url', 'poster_url'] as $field) {
                    if (!empty($c->$field)) $urls[] = $c->$field;
                }
            }
        }

        return array_values(array_unique(array_filter($urls)));
    }

    protected function extractRelativePath(string $url, ?string $bucket): ?string
    {
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            $parsed = parse_url($url);
            $host = strtolower((string) ($parsed['host'] ?? ''));
            $path = (string) ($parsed['path'] ?? '');

            if (str_contains($host, 'backblazeb2.com')) {
                if (!empty($bucket) && str_contains($path, '/' . $bucket . '/')) {
                    $parts = explode('/' . $bucket . '/', $path, 2);
                    $rel = $parts[1] ?? '';
                } elseif (!empty($bucket) && str_contains($path, '/file/' . $bucket . '/')) {
                    $parts = explode('/file/' . $bucket . '/', $path, 2);
                    $rel = $parts[1] ?? '';
                } else {
                    $rel = ltrim($path, '/');
                    if (!empty($bucket) && str_starts_with($rel, $bucket . '/')) {
                        $rel = substr($rel, strlen($bucket) + 1);
                    }
                }
            } elseif (
                $host === 'cdn.nioxplay.com' ||
                $host === 'nioxplay.nioxon.cloud' ||
                str_contains($host, 'nioxplay.') ||
                str_contains($host, 'nioxon.') ||
                str_contains($path, '/storage/')
            ) {
                $rel = str_contains($path, '/storage/')
                    ? (explode('/storage/', $path, 2)[1] ?? '')
                    : ltrim($path, '/');
            } else {
                return null;
            }
        } else {
            $rel = ltrim($url, '/');
            if (str_starts_with($rel, 'storage/')) {
                $rel = substr($rel, strlen('storage/'));
            }
        }

        $rel = strtok($rel, '?') ?: '';
        // Strip traversal sequences safely
        $parts = array_filter(explode('/', str_replace('\\', '/', $rel)), fn ($seg) => $seg !== '' && $seg !== '.' && $seg !== '..');
        $safeRel = implode('/', $parts);

        return $safeRel !== '' ? $safeRel : null;
    }

    protected function resolveCdnBase($settings): string
    {
        $raw = $settings->aws_url ?? config('filesystems.disks.s3.url') ?? env('CDN_URL', '');
        $trimmed = rtrim((string) $raw, '/');
        return $trimmed !== '' ? $trimmed : 'https://cdn.nioxplay.com';
    }

    protected function buildHttpCandidates(string $url, string $relativePath, $settings): array
    {
        $cdnBase = $this->resolveCdnBase($settings);
        $serverUrl = rtrim((string) config('services.cloud_sync.server_url'), '/');
        $candidates = [];

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            if (str_contains(strtolower($url), 'backblazeb2.com') && $cdnBase !== '') {
                $candidates[] = $cdnBase . '/' . $relativePath;
            }
            $candidates[] = $url;
        } else {
            if ($cdnBase !== '') {
                $candidates[] = $cdnBase . '/' . $relativePath;
            }
            $usingCloudS3 = $settings && ($settings->storage_disk ?? '') === 's3';
            if ($serverUrl !== '' && (!$usingCloudS3 || $cdnBase === '')) {
                $candidates[] = $serverUrl . '/' . $relativePath;
                $candidates[] = $serverUrl . '/storage/' . $relativePath;
            }
        }

        return array_values(array_unique(array_filter($candidates)));
    }

    protected function downloadFile(string $url, $settings, ?array $progressCtx = null): void
    {
        if (empty($url) || isset($this->visitedDownloads[$url])) {
            return;
        }
        $this->visitedDownloads[$url] = true;

        $bucket = $settings->aws_bucket ?? env('AWS_BUCKET', 'niox-main-bucket');
        $relativePath = $this->extractRelativePath($url, $bucket);
        if (!$relativePath) {
            return;
        }

        $publicDisk = Storage::disk('public');
        $alreadyCached = $publicDisk->exists($relativePath) && $publicDisk->size($relativePath) > 0;

        $label = basename($relativePath);
        $prefix = $progressCtx
            ? sprintf('[%d/%d %d%%] ', $progressCtx['index'], $progressCtx['total'], (int) floor(($progressCtx['index'] / max(1, $progressCtx['total'])) * 100))
            : '  [HLS] ';

        if ($alreadyCached) {
            $this->stats['cached']++;
            if ($progressCtx) {
                $this->renderLiveLine($prefix . $label . ' (cached)', false);
            }
        } else {
            $streamed = false;
            $sawCdn404 = false;
            $targetPath = $publicDisk->path($relativePath);
            $dir = dirname($targetPath);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                $this->stats['failed']++;
                $this->error("Cannot create directory: {$dir}");
                return;
            }
            $tmpPath = $targetPath . '.part';

            // 1. Try fast Cloudflare CDN / HTTP streaming first (supports HTTP Range resume & live progress)
            $candidates = $this->buildHttpCandidates($url, $relativePath, $settings);
            foreach ($candidates as $candidateUrl) {
                if ($progressCtx) {
                    $this->renderLiveLine($prefix . $label . ' ... connecting', false);
                }
                $result = $this->streamHttpToFile($candidateUrl, $tmpPath, $prefix . $label);
                if ($result['status'] === 'ok') {
                    $streamed = true;
                    $this->stats['bytes'] += $result['bytes'];
                    break;
                }
                if ($result['status'] === 'not_found') {
                    if (str_contains($candidateUrl, 'cdn.nioxplay.com')) {
                        $sawCdn404 = true;
                    }
                    continue;
                }
            }

            // 2. Fallback to S3/Backblaze B2 stream only if HTTP failed (or CDN isn't backing this bucket)
            $canTryS3 = !$streamed && !$sawCdn404 && (($settings && ($settings->storage_disk ?? '') === 's3') || config('filesystems.disks.s3.key'));
            if ($canTryS3) {
                try {
                    $s3Stream = Storage::disk('s3')->readStream($relativePath);
                    if (is_resource($s3Stream)) {
                        $out = fopen($tmpPath, 'wb');
                        if (is_resource($out)) {
                            $copied = stream_copy_to_stream($s3Stream, $out);
                            fclose($out);
                            $streamed = file_exists($tmpPath) && filesize($tmpPath) > 0;
                            if ($streamed && is_int($copied)) {
                                $this->stats['bytes'] += $copied;
                            }
                        }
                        fclose($s3Stream);
                    }
                } catch (\Throwable $e) {
                    if (file_exists($tmpPath) && filesize($tmpPath) === 0) {
                        @unlink($tmpPath);
                    }
                    Log::warning("[CloudSync] S3 fallback failed for {$relativePath}: " . $e->getMessage());
                }
            }

            if ($streamed && file_exists($tmpPath) && filesize($tmpPath) > 0) {
                if (!@rename($tmpPath, $targetPath)) {
                    $this->stats['failed']++;
                    $this->error("Failed moving {$tmpPath} -> {$targetPath}");
                    return;
                }
                $alreadyCached = true;
                $this->stats['downloaded']++;
                if ($progressCtx) {
                    $this->renderLiveLine($prefix . $label . ' -> OK (' . $this->formatBytes((int) filesize($targetPath)) . ')', true);
                }
            } else {
                if ($sawCdn404 && !$canTryS3) {
                    $this->stats['missing']++;
                    if ($progressCtx) {
                        $this->renderLiveLine($prefix . $label . ' -> 404 (not on CDN)', false);
                    }
                } else {
                    $this->stats['failed']++;
                    if ($progressCtx) {
                        $this->renderLiveLine($prefix . $label . ' -> FAILED (will retry next sync)', true);
                    }
                }
            }
        }

        if ($alreadyCached) {
            $this->rewriteCatalogReferencesToLocal($url, $relativePath);

            // Recursively sync HLS child playlists & .ts / .m4s segments for offline playback
            if (str_ends_with(strtolower($relativePath), '.m3u8')) {
                $this->downloadHlsChildren($url, $relativePath, $settings);
            }
        }
    }

    protected function streamHttpToFile(string $downloadUrl, string $tmpPath, string $label): array
    {
        $existingBytes = (file_exists($tmpPath) && filesize($tmpPath) > 0) ? (int) filesize($tmpPath) : 0;

        $ch = curl_init($downloadUrl);
        if ($ch === false) {
            return ['status' => 'error', 'bytes' => 0];
        }

        $httpCode = 0;
        $contentLength = 0;
        $fh = null;
        $isAppend = false;
        $writtenNow = 0;
        $startTick = microtime(true);
        $lastPrint = $startTick;

        $curlOpts = [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_LOW_SPEED_LIMIT => 1024,
            CURLOPT_LOW_SPEED_TIME => 60,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_HEADERFUNCTION => function ($chHandle, $headerLine) use (&$httpCode, &$contentLength, &$fh, &$isAppend, $existingBytes) {
                $trimmed = trim($headerLine);
                if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $trimmed, $m)) {
                    $httpCode = (int) $m[1];
                    $contentLength = 0;
                    // Reset file handle if following a 3xx redirect
                    if (is_resource($fh)) {
                        fclose($fh);
                        $fh = null;
                    }
                    $isAppend = ($httpCode === 206 && $existingBytes > 0);
                } elseif (preg_match('#^Content-Length:\s*(\d+)#i', $trimmed, $m)) {
                    $contentLength = (int) $m[1];
                }
                return strlen($headerLine);
            },
            CURLOPT_WRITEFUNCTION => function ($chHandle, $chunk) use (&$httpCode, &$fh, &$isAppend, &$writtenNow, $tmpPath) {
                if ($httpCode !== 200 && $httpCode !== 206) {
                    return strlen($chunk);
                }
                if (!is_resource($fh)) {
                    $mode = $isAppend ? 'ab' : 'wb';
                    $fh = @fopen($tmpPath, $mode);
                    if (!is_resource($fh)) {
                        return 0;
                    }
                }
                $bytes = fwrite($fh, $chunk);
                if ($bytes === false) {
                    return 0;
                }
                $writtenNow += $bytes;
                return $bytes;
            },
            CURLOPT_PROGRESSFUNCTION => function ($chHandle, $dlTotal, $dlNow) use (&$httpCode, &$isAppend, &$lastPrint, $existingBytes, $startTick, $label) {
                if ($httpCode !== 200 && $httpCode !== 206) {
                    return 0;
                }
                $now = microtime(true);
                if (($now - $lastPrint) < 1.0) {
                    return 0;
                }
                $lastPrint = $now;
                $currentTotal = $isAppend ? ($existingBytes + (int) $dlNow) : (int) $dlNow;
                $totalExpected = ($isAppend && $dlTotal > 0) ? ($existingBytes + (int) $dlTotal) : (int) $dlTotal;
                $speed = $dlNow / max(0.1, $now - $startTick);
                $pct = $totalExpected > 0 ? sprintf(' (%d%%)', min(100, (int) floor(($currentTotal / $totalExpected) * 100))) : '';
                $sizeStr = $totalExpected > 0
                    ? ($this->formatBytes($currentTotal) . ' / ' . $this->formatBytes($totalExpected))
                    : $this->formatBytes($currentTotal);
                $this->renderLiveLine(sprintf('%s ... %s%s [%s/s]', $label, $sizeStr, $pct, $this->formatBytes((int) $speed)), false);
                return 0;
            },
        ];

        if ($existingBytes > 0) {
            $curlOpts[CURLOPT_RANGE] = "{$existingBytes}-";
        }

        curl_setopt_array($ch, $curlOpts);
        $ok = curl_exec($ch);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if (is_resource($fh)) {
            fclose($fh);
        }

        // If existing .part is already >= remote size, restart cleanly from byte 0
        if ($httpCode === 416 && $existingBytes > 0) {
            @unlink($tmpPath);
            return $this->streamHttpToFile($downloadUrl, $tmpPath, $label);
        }

        if ($httpCode === 404 || $httpCode === 403) {
            if (file_exists($tmpPath) && filesize($tmpPath) === 0) {
                @unlink($tmpPath);
            }
            return ['status' => 'not_found', 'bytes' => 0];
        }

        if (!$ok || ($httpCode !== 200 && $httpCode !== 206)) {
            if ($curlErr !== '') {
                Log::warning("[CloudSync] cURL error for {$downloadUrl}: {$curlErr}");
            }
            if (file_exists($tmpPath) && filesize($tmpPath) === 0) {
                @unlink($tmpPath);
            }
            return ['status' => 'error', 'bytes' => $writtenNow];
        }

        clearstatcache(true, $tmpPath);
        $totalExpected = ($isAppend && $contentLength > 0) ? ($existingBytes + $contentLength) : $contentLength;
        $finalSize = file_exists($tmpPath) ? (int) filesize($tmpPath) : 0;
        if ($finalSize <= 0 || ($totalExpected > 0 && $finalSize < $totalExpected)) {
            return ['status' => 'error', 'bytes' => $writtenNow];
        }

        return ['status' => 'ok', 'bytes' => $writtenNow];
    }

    protected function renderLiveLine(string $text, bool $newline): void
    {
        $isTty = function_exists('stream_isatty') ? @stream_isatty(STDOUT) : false;
        if ($isTty) {
            echo "\r\033[K" . $text . ($newline ? PHP_EOL : '');
        } elseif ($newline) {
            $this->line($text);
        }
    }

    protected function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }
        if ($bytes < 1073741824) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        return round($bytes / 1073741824, 2) . ' GB';
    }

    protected function downloadHlsChildren(string $playlistUrl, string $playlistRelPath, $settings): void
    {
        $publicDisk = Storage::disk('public');
        $content = $publicDisk->get($playlistRelPath);
        if (empty($content)) {
            return;
        }

        $cleanPlaylistUrl = strtok($playlistUrl, '?') ?: $playlistUrl;
        $baseUrlDir = str_starts_with($cleanPlaylistUrl, 'http')
            ? (rtrim(dirname($cleanPlaylistUrl), '/') . '/')
            : (rtrim((string) config('services.cloud_sync.server_url'), '/') . '/storage/' . trim(dirname($playlistRelPath), './') . '/');

        foreach (preg_split('/\r\n|\r|\n/', $content) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            // Capture URI="..." inside #EXT-X-MEDIA or #EXT-X-KEY tags
            if (str_starts_with($trimmed, '#')) {
                if (preg_match('/URI="([^"]+)"/', $trimmed, $m)) {
                    $childRef = $m[1];
                } else {
                    continue;
                }
            } else {
                $childRef = $trimmed;
            }

            $childUrl = str_starts_with($childRef, 'http') ? $childRef : ($baseUrlDir . ltrim($childRef, '/'));
            $this->downloadFile($childUrl, $settings);
        }
    }

    protected function rewriteCatalogReferencesToLocal(string $originalUrl, string $relativePath): void
    {
        $localWebPath = 'storage/' . ltrim($relativePath, '/');

        $tableFields = [
            'movie_videos' => ['video_image_thumb', 'video_image', 'trailer_url', 'video_url', 'video_url_480', 'video_url_720', 'video_url_1080', 'download_url', 'subtitle_url1', 'subtitle_url2', 'subtitle_url3'],
            'episodes' => ['video_image', 'video_url', 'video_url_480', 'video_url_720', 'video_url_1080', 'download_url', 'subtitle_url1', 'subtitle_url2', 'subtitle_url3'],
            'series' => ['series_poster'],
            'season' => ['season_poster', 'trailer_url'],
            'slider' => ['slider_image', 'slider_image_mobile'],
            'language' => ['language_image'],
            'actor_director' => ['ad_image'],
        ];

        foreach ($tableFields as $table => $fields) {
            if (!Schema::hasTable($table)) continue;
            $existingCols = array_flip(Schema::getColumnListing($table));
            foreach ($fields as $field) {
                if (!isset($existingCols[$field])) continue;
                DB::table($table)->where($field, $originalUrl)->update([$field => $localWebPath]);
            }
        }

        if (Schema::hasTable('creator_contents')) {
            $creatorCols = array_flip(Schema::getColumnListing('creator_contents'));
            if (isset($creatorCols['video_url']) && isset($creatorCols['local_video_path'])) {
                DB::table('creator_contents')
                    ->where('video_url', 'like', '%' . $relativePath . '%')
                    ->update(['local_video_path' => $relativePath, 'video_url' => $localWebPath]);
            }

            if (isset($creatorCols['local_thumbnail_path'])) {
                $thumbFields = array_values(array_filter(
                    ['thumbnail', 'thumbnail_url', 'poster_url'],
                    fn ($col) => isset($creatorCols[$col])
                ));
                if (!empty($thumbFields)) {
                    DB::table('creator_contents')
                        ->where(function ($q) use ($thumbFields, $relativePath) {
                            foreach ($thumbFields as $idx => $col) {
                                if ($idx === 0) {
                                    $q->where($col, 'like', '%' . $relativePath . '%');
                                } else {
                                    $q->orWhere($col, 'like', '%' . $relativePath . '%');
                                }
                            }
                        })
                        ->update(['local_thumbnail_path' => $relativePath]);
                }
            }
        }
    }
}
