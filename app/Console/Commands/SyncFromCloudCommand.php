<?php

namespace App\Console\Commands;

use App\Jobs\SyncMediaFileJob;
use App\Models\MediaSyncTask;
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
        {--videos-first : Download videos/HLS streams before images}
        {--inline : Download sequentially/inline instead of dispatching Laravel Queue jobs}
        {--concurrency=6 : Number of parallel HTTP download streams (1-12)}';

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

        $concurrency = max(1, min(12, (int) $this->option('concurrency')));
        $startedAt = microtime(true);

        if (!$this->option('inline') && Schema::hasTable('media_sync_tasks')) {
            return $this->dispatchQueueJobs($settings, $bucket, (bool) $this->option('images-only'), (bool) $this->option('videos-only'), $startedAt);
        }

        $this->info(sprintf(
            'Found %d syncable assets (%d images/subtitles, %d videos/HLS). Starting %dx parallel CDN sync...',
            count($queue),
            count($imageUrls),
            count($videoUrls),
            $concurrency
        ));

        $this->syncQueueInParallel($queue, $settings, $concurrency, $startedAt);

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

    protected function dispatchQueueJobs($settings, ?string $bucket, bool $imagesOnly, bool $videosOnly, float $startedAt): int
    {
        $batchId = (string) \Illuminate\Support\Str::uuid();
        $publicDisk = Storage::disk('public');
        $descriptors = $this->collectRichMediaDescriptors($settings, $bucket);

        $queued = 0;
        $cached = 0;
        $alreadyActive = 0;
        $downloader = app(\App\Services\ResumableMediaDownloader::class);

        foreach ($descriptors as $desc) {
            $isVid = $this->isVideoOrPlaylistUrl($desc['url']);
            if ($imagesOnly && $isVid) continue;
            if ($videosOnly && !$isVid) continue;

            $rel = $desc['rel'];
            if (!$rel) continue;

            $isCached = false;
            if ($desc['entity_type'] === 'ad') {
                $localDisk = Storage::disk('local');
                $cleanAdUrl = strtok((string) $desc['url'], '?') ?: '';
                $ext = pathinfo($cleanAdUrl, PATHINFO_EXTENSION);
                $adRel = 'ads/ad_' . $desc['entity_id'] . ($ext ? '.' . $ext : '.mp4');
                $isCached = $localDisk->exists($adRel) && $localDisk->size($adRel) > 0;
            } elseif ($publicDisk->exists($rel) && $publicDisk->size($rel) > 0) {
                $isCached = str_ends_with(strtolower($rel), '.m3u8')
                    ? $downloader->isHlsPlaylistFullyCached($rel, $bucket)
                    : true;
            }
            if ($isCached) {
                $cached++;
                if ($desc['entity_type'] === 'ad' && !empty($desc['entity_id'])) {
                    DB::table('creatives')->where('id', (int) $desc['entity_id'])->update([
                        'local_path' => $rel,
                        'is_downloaded' => 1,
                        'downloaded_at' => now(),
                    ]);
                } else {
                    $this->rewriteCatalogReferencesToLocal($desc['url'], $rel);
                }
                continue;
            }

            $existing = MediaSyncTask::where('entity_type', $desc['entity_type'])
                ->where('relative_path', $rel)
                ->first();

            if ($existing && in_array($existing->status, ['pending', 'downloading'], true)) {
                $alreadyActive++;
                continue;
            }

            $task = MediaSyncTask::updateOrCreate(
                ['relative_path' => $rel, 'entity_type' => $desc['entity_type']],
                [
                    'batch_id' => $batchId,
                    'category' => $desc['category'],
                    'entity_id' => $desc['entity_id'],
                    'title' => mb_substr($desc['title'], 0, 250),
                    'source_url' => $desc['url'],
                    'status' => 'pending',
                    'priority' => $desc['priority'],
                    'attempts' => 0,
                    'bytes_downloaded' => 0,
                    'total_bytes' => 0,
                    'speed_bps' => 0,
                    'progress_pct' => 0,
                    'last_error' => null,
                    'started_at' => null,
                    'completed_at' => null,
                ]
            );

            SyncMediaFileJob::dispatch($task->id);
            $queued++;
        }

        if ($queued > 0) {
            $this->ensureMediaWorkerRunning();
        }

        if (function_exists('clear_api_cache')) {
            clear_api_cache();
        }

        $elapsed = round(microtime(true) - $startedAt, 1);
        $this->info(sprintf(
            'Sync Summary (%ss): Queued=%d jobs (%s) | Cached=%d | AlreadyQueued=%d | Missing=0 | Failed=0',
            $elapsed,
            $queued,
            'media-sync worker',
            $cached,
            $alreadyActive
        ));
        $this->info('Background Laravel Queue workers (SyncMediaFileJob) are now downloading with HTTP Range resume.');
        return Command::SUCCESS;
    }

    public function ensureMediaWorkerRunning(): void
    {
        $running = trim((string) @shell_exec('pgrep -f "queue=media-sync" 2>/dev/null'));
        if ($running !== '') {
            return;
        }
        $conn = config('queue.default') === 'redis' ? 'redis-media' : 'database-media';
        $artisan = base_path('artisan');
        $log = storage_path('logs/media-worker.log');
        $cmd = sprintf(
            'nohup php %s queue:work %s --queue=media-sync --stop-when-empty --sleep=2 --tries=5 --timeout=3600 --memory=256 >> %s 2>&1 &',
            escapeshellarg($artisan),
            escapeshellarg($conn),
            escapeshellarg($log)
        );
        @pclose(@popen($cmd, 'r'));
    }

    protected function collectRichMediaDescriptors($settings, ?string $bucket): array
    {
        $items = [];
        $seen = [];
        $push = function (string $cat, string $entityType, ?int $entityId, string $title, ?string $url, int $priority) use (&$items, &$seen, $bucket) {
            $url = trim((string) $url);
            if ($url === '' || isset($seen[$url])) return;
            $rel = $this->extractRelativePath($url, $bucket);
            if (!$rel) return;
            $seen[$url] = true;
            $items[] = [
                'category' => $cat,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'title' => $title,
                'url' => $url,
                'rel' => $rel,
                'priority' => $priority,
            ];
        };

        if (Schema::hasTable('slider')) {
            foreach (DB::table('slider')->get() as $sl) {
                $push('artwork', 'slider', (int) $sl->id, ($sl->slider_title ?: 'Slider #' . $sl->id), $sl->slider_image ?? null, 15);
                $push('artwork', 'slider', (int) $sl->id, ($sl->slider_title ?: 'Slider #' . $sl->id) . ' (Mobile)', $sl->slider_image_mobile ?? null, 15);
            }
        }
        if (Schema::hasTable('language')) {
            foreach (DB::table('language')->get() as $lang) {
                $push('artwork', 'language', (int) $lang->id, $lang->language_name ?: 'Language #' . $lang->id, $lang->language_image ?? null, 18);
            }
        }
        if (Schema::hasTable('movie_videos')) {
            foreach (DB::table('movie_videos')->get() as $m) {
                $t = $m->video_title ?: ('Movie #' . $m->id);
                foreach (['video_image', 'video_image_thumb'] as $f) $push('movies', 'movie', (int) $m->id, "$t (Poster)", $m->$f ?? null, 20);
                foreach (['video_url', 'video_url_1080', 'video_url_720', 'video_url_480', 'trailer_url', 'download_url', 'subtitle_url1', 'subtitle_url2', 'subtitle_url3'] as $f) {
                    $push('movies', 'movie', (int) $m->id, $t, $m->$f ?? null, 30);
                }
            }
        }
        if (Schema::hasTable('series')) {
            foreach (DB::table('series')->get() as $s) {
                $push('series', 'series', (int) $s->id, ($s->series_name ?: 'Series #' . $s->id) . ' (Poster)', $s->series_poster ?? null, 20);
            }
        }
        if (Schema::hasTable('season')) {
            foreach (DB::table('season')->get() as $se) {
                $t = $se->season_name ?: ('Season #' . $se->id);
                $push('series', 'season', (int) $se->id, "$t (Poster)", $se->season_poster ?? null, 20);
                $push('series', 'season', (int) $se->id, "$t (Trailer)", $se->trailer_url ?? null, 35);
            }
        }
        if (Schema::hasTable('episodes')) {
            foreach (DB::table('episodes')->get() as $ep) {
                $t = $ep->video_title ?: ('Episode #' . $ep->id);
                $push('series', 'episode', (int) $ep->id, "$t (Poster)", $ep->video_image ?? null, 22);
                foreach (['video_url', 'video_url_1080', 'video_url_720', 'video_url_480', 'download_url', 'subtitle_url1', 'subtitle_url2', 'subtitle_url3'] as $f) {
                    $push('series', 'episode', (int) $ep->id, $t, $ep->$f ?? null, 32);
                }
            }
        }
        if (Schema::hasTable('creator_contents')) {
            foreach (DB::table('creator_contents')->get() as $c) {
                $t = $c->title ?: ('Masala #' . $c->id);
                foreach (['thumbnail', 'thumbnail_url', 'poster_url'] as $f) $push('masala', 'masala', (int) $c->id, "$t (Thumb)", $c->$f ?? null, 22);
                foreach (['video_url', 'trailer_url'] as $f) $push('masala', 'masala', (int) $c->id, $t, $c->$f ?? null, 28);
            }
        }
        if (Schema::hasTable('creatives')) {
            $campNames = Schema::hasTable('campaigns')
                ? DB::table('campaigns')->pluck('name', 'id')
                : collect();
            foreach (DB::table('creatives')->get() as $cr) {
                $url = trim((string) ($cr->file_url ?? ''));
                if ($url === '' || isset($seen[$url]) || str_contains($url, 'example.com') || str_contains($url, 'e2e-ad.mp4')) {
                    continue;
                }
                $cleanAdUrl = strtok($url, '?') ?: '';
                $ext = pathinfo($cleanAdUrl, PATHINFO_EXTENSION);
                $rel = 'ads/ad_' . (int) $cr->id . ($ext ? '.' . $ext : '.mp4');
                $seen[$url] = true;
                $campName = $campNames->get($cr->campaign_id) ?: ('Campaign #' . $cr->campaign_id);
                $items[] = [
                    'category' => 'ads',
                    'entity_type' => 'ad',
                    'entity_id' => (int) $cr->id,
                    'title' => "{$campName} (Ad #{$cr->id})",
                    'url' => $url,
                    'rel' => $rel,
                    'priority' => 12,
                ];
            }
        }
        if (Schema::hasTable('actor_director')) {
            foreach (DB::table('actor_director')->get() as $a) {
                $push('actors', 'actor', (int) $a->id, $a->ad_name ?: ('Cast #' . $a->id), $a->ad_image ?? null, 90);
            }
        }

        usort($items, fn ($a, $b) => $a['priority'] <=> $b['priority']);
        return $items;
    }

    protected function isVideoOrPlaylistUrl(string $url): bool
    {
        $path = strtolower((string) strtok($url, '?'));
        return (bool) preg_match('/\.(mp4|mov|m4v|webm|mkv|avi|ts|m4s|m3u8)$/', $path);
    }

    protected function syncQueueInParallel(array $queue, $settings, int $concurrency, float $startedAt): void
    {
        $bucket = $settings->aws_bucket ?? env('AWS_BUCKET', 'niox-main-bucket');
        $publicDisk = Storage::disk('public');

        $total = count($queue);
        $processed = 0;
        $pendingHttp = [];
        $hlsPlaylists = [];

        foreach ($queue as $url) {
            $url = (string) $url;
            if ($url === '' || isset($this->visitedDownloads[$url])) {
                $processed++;
                continue;
            }
            $this->visitedDownloads[$url] = true;

            $rel = $this->extractRelativePath($url, $bucket);
            if (!$rel) {
                $processed++;
                continue;
            }

            if ($publicDisk->exists($rel) && $publicDisk->size($rel) > 0) {
                $this->stats['cached']++;
                $processed++;
                $this->rewriteCatalogReferencesToLocal($url, $rel);
                if (str_ends_with(strtolower($rel), '.m3u8')) {
                    $hlsPlaylists[] = ['url' => $url, 'rel' => $rel];
                }
                if ($processed === 1 || $processed === $total || ($processed % 20) === 0) {
                    $this->emitStructuredProgress($processed, $total, basename($rel) . ' (cached)', $startedAt);
                }
            } else {
                $pendingHttp[] = ['url' => $url, 'rel' => $rel];
            }
        }

        if (!empty($pendingHttp)) {
            $completed = $this->runCurlMultiDownloads($pendingHttp, $settings, $concurrency, function ($item, $ok, $notFound, $bytes) use (&$processed, $total, &$hlsPlaylists, $startedAt, $settings) {
                $processed++;
                if ($ok) {
                    $this->stats['downloaded']++;
                    $this->stats['bytes'] += $bytes;
                    $this->rewriteCatalogReferencesToLocal($item['url'], $item['rel']);
                    if (str_ends_with(strtolower($item['rel']), '.m3u8')) {
                        $hlsPlaylists[] = ['url' => $item['url'], 'rel' => $item['rel']];
                    }
                    $this->emitStructuredProgress($processed, $total, basename($item['rel']) . ' (' . $this->formatBytes($bytes) . ')', $startedAt, true);
                } elseif ($notFound) {
                    $this->stats['missing']++;
                    $this->emitStructuredProgress($processed, $total, basename($item['rel']) . ' (404 CDN)', $startedAt, false);
                } else {
                    // Fallback to single S3 stream if configured
                    if ($this->tryS3Fallback($item['rel'], $settings)) {
                        $this->stats['downloaded']++;
                        $this->rewriteCatalogReferencesToLocal($item['url'], $item['rel']);
                        if (str_ends_with(strtolower($item['rel']), '.m3u8')) {
                            $hlsPlaylists[] = ['url' => $item['url'], 'rel' => $item['rel']];
                        }
                        $this->emitStructuredProgress($processed, $total, basename($item['rel']) . ' (S3 OK)', $startedAt, true);
                    } else {
                        $this->stats['failed']++;
                        $this->emitStructuredProgress($processed, $total, basename($item['rel']) . ' (FAILED)', $startedAt, true);
                    }
                }
            }, function ($inFlightLabel, $inFlightSpeedBps) use (&$processed, $total, $startedAt) {
                $this->emitStructuredProgress($processed, $total, $inFlightLabel, $startedAt, false, $inFlightSpeedBps);
            });
        }

        // Sync HLS playlists + .ts/.m4s segments in parallel batches
        if (!empty($hlsPlaylists)) {
            $this->syncHlsPlaylistsInParallel($hlsPlaylists, $settings, $concurrency, $startedAt);
        }
    }

    protected function syncHlsPlaylistsInParallel(array $playlists, $settings, int $concurrency, float $startedAt): void
    {
        $publicDisk = Storage::disk('public');
        $bucket = $settings->aws_bucket ?? env('AWS_BUCKET', 'niox-main-bucket');
        $segmentQueue = [];
        $childPlaylists = $playlists;
        $visitedHls = [];

        while (!empty($childPlaylists)) {
            $cur = array_shift($childPlaylists);
            $rel = $cur['rel'];
            if (isset($visitedHls[$rel])) {
                continue;
            }
            $visitedHls[$rel] = true;

            $content = $publicDisk->exists($rel) ? $publicDisk->get($rel) : '';
            if (empty($content)) {
                continue;
            }

            $cleanUrl = strtok($cur['url'], '?') ?: $cur['url'];
            $baseUrlDir = str_starts_with($cleanUrl, 'http')
                ? (rtrim(dirname($cleanUrl), '/') . '/')
                : (rtrim((string) config('services.cloud_sync.server_url'), '/') . '/storage/' . trim(dirname($rel), './') . '/');

            foreach (preg_split('/\r\n|\r|\n/', $content) as $line) {
                $trimmed = trim($line);
                if ($trimmed === '') continue;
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
                if (isset($this->visitedDownloads[$childUrl])) continue;
                $this->visitedDownloads[$childUrl] = true;

                $childRel = $this->extractRelativePath($childUrl, $bucket);
                if (!$childRel) continue;

                if (str_ends_with(strtolower($childRel), '.m3u8')) {
                    if (!($publicDisk->exists($childRel) && $publicDisk->size($childRel) > 0)) {
                        $this->runCurlMultiDownloads([['url' => $childUrl, 'rel' => $childRel]], $settings, 1, function ($item, $ok) {
                            if ($ok) $this->stats['downloaded']++;
                        });
                    } else {
                        $this->stats['cached']++;
                    }
                    $childPlaylists[] = ['url' => $childUrl, 'rel' => $childRel];
                } else {
                    if ($publicDisk->exists($childRel) && $publicDisk->size($childRel) > 0) {
                        $this->stats['cached']++;
                    } else {
                        $segmentQueue[] = ['url' => $childUrl, 'rel' => $childRel];
                    }
                }
            }
        }

        if (empty($segmentQueue)) {
            return;
        }

        $segTotal = count($segmentQueue);
        $segDone = 0;
        $this->line(sprintf('▶ Streaming %d HLS chunks across %d parallel streams...', $segTotal, $concurrency));
        $this->runCurlMultiDownloads($segmentQueue, $settings, $concurrency, function ($item, $ok, $notFound, $bytes) use (&$segDone, $segTotal, $startedAt) {
            $segDone++;
            if ($ok) {
                $this->stats['downloaded']++;
                $this->stats['bytes'] += $bytes;
            } elseif ($notFound) {
                $this->stats['missing']++;
            } else {
                $this->stats['failed']++;
            }
            if ($segDone === 1 || $segDone === $segTotal || ($segDone % 15) === 0) {
                $this->emitStructuredProgress($segDone, $segTotal, 'HLS: ' . basename($item['rel']), $startedAt, $segDone === $segTotal);
            }
        }, function ($inFlightLabel, $inFlightSpeedBps) use (&$segDone, $segTotal, $startedAt) {
            $this->emitStructuredProgress($segDone, $segTotal, 'HLS: ' . $inFlightLabel, $startedAt, false, $inFlightSpeedBps);
        });
    }

    protected function emitStructuredProgress(int $done, int $total, string $label, float $startedAt, bool $always = true, float $instantSpeed = 0.0): void
    {
        static $lastEmit = 0.0;
        $now = microtime(true);
        if (!$always && ($now - $lastEmit) < 0.35) {
            return;
        }
        $lastEmit = $now;

        $pct = $total > 0 ? min(100, (int) floor(($done / $total) * 100)) : 100;
        $elapsed = max(0.25, $now - $startedAt);
        $speedBps = $instantSpeed > 0 ? $instantSpeed : ($this->stats['bytes'] / $elapsed);

        $line = sprintf(
            '[%d/%d %d%%] %s | speed=%s/s | dl=%d (%s) | cached=%d | fail=%d',
            $done,
            $total,
            $pct,
            $label,
            $this->formatBytes((int) $speedBps),
            $this->stats['downloaded'],
            $this->formatBytes($this->stats['bytes']),
            $this->stats['cached'],
            $this->stats['failed']
        );
        $this->renderLiveLine($line, $always);
    }

    protected function runCurlMultiDownloads(array $items, $settings, int $concurrency, callable $onDone, ?callable $onTick = null): int
    {
        $publicDisk = Storage::disk('public');
        $mh = curl_multi_init();
        if ($mh === false) {
            return 0;
        }
        if (defined('CURLMOPT_MAXCONNECTS')) {
            curl_multi_setopt($mh, CURLMOPT_MAXCONNECTS, $concurrency * 2);
        }

        // Reuse DNS cache & SSL sessions across parallel transfers
        $sh = function_exists('curl_share_init') ? curl_share_init() : null;
        if ($sh) {
            curl_share_setopt($sh, CURLSHOPT_SHARE, CURL_LOCK_DATA_DNS);
            curl_share_setopt($sh, CURLSHOPT_SHARE, CURL_LOCK_DATA_SSL_SESSION);
        }

        $queue = array_values($items);
        $activeHandles = []; // (int)$ch => state array
        $completedCount = 0;
        $lastTickEmit = microtime(true);

        $attachNext = function () use (&$queue, &$activeHandles, $mh, $sh, $publicDisk, $settings) {
            while (!empty($queue)) {
                $item = array_shift($queue);
                $targetPath = $publicDisk->path($item['rel']);
                $dir = dirname($targetPath);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    $this->stats['failed']++;
                    continue;
                }
                $tmpPath = $targetPath . '.part';
                $candidates = $this->buildHttpCandidates($item['url'], $item['rel'], $settings);
                if (empty($candidates)) {
                    continue;
                }
                $state = (object) [
                    'item' => $item,
                    'candidates' => $candidates,
                    'cand_idx' => 0,
                    'target' => $targetPath,
                    'tmp' => $tmpPath,
                    'http_code' => 0,
                    'content_length' => 0,
                    'fh' => null,
                    'is_append' => false,
                    'existing_bytes' => (file_exists($tmpPath) && filesize($tmpPath) > 0) ? (int) filesize($tmpPath) : 0,
                    'written' => 0,
                    'saw_cdn_404' => false,
                    'started' => microtime(true),
                ];
                $ch = $this->createEasyDownloadHandle($state, $sh);
                if ($ch) {
                    curl_multi_add_handle($mh, $ch);
                    $activeHandles[(int) $ch] = ['ch' => $ch, 'state' => $state];
                    return true;
                }
            }
            return false;
        };

        for ($i = 0; $i < $concurrency; $i++) {
            if (!$attachNext()) break;
        }

        do {
            do {
                $mrc = curl_multi_exec($mh, $running);
            } while ($mrc === CURLM_CALL_MULTI_PERFORM);

            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                $key = (int) $ch;
                if (!isset($activeHandles[$key])) {
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                    continue;
                }

                $state = $activeHandles[$key]['state'];
                if (is_resource($state->fh)) {
                    fclose($state->fh);
                    $state->fh = null;
                }

                $code = $state->http_code;
                $okTransfer = ($info['result'] === CURLE_OK) && ($code === 200 || $code === 206);
                $urlTried = $state->candidates[$state->cand_idx] ?? '';

                clearstatcache(true, $state->tmp);
                $finalSize = file_exists($state->tmp) ? (int) filesize($state->tmp) : 0;
                $expectedTotal = ($state->is_append && $state->content_length > 0)
                    ? ($state->existing_bytes + $state->content_length)
                    : $state->content_length;

                if ($code === 416 && $state->existing_bytes > 0) {
                    @unlink($state->tmp);
                    $state->existing_bytes = 0;
                    $retrySame = true;
                } else {
                    $retrySame = false;
                }

                $completeOk = $okTransfer && $finalSize > 0 && ($expectedTotal <= 0 || $finalSize >= $expectedTotal);
                if ($completeOk && @rename($state->tmp, $state->target)) {
                    unset($activeHandles[$key]);
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                    $completedCount++;
                    $onDone($state->item, true, false, $state->written ?: $finalSize);
                    $attachNext();
                    continue;
                }

                if (($code === 404 || $code === 403) && str_contains($urlTried, 'cdn.nioxplay.com')) {
                    $state->saw_cdn_404 = true;
                }
                if (file_exists($state->tmp) && filesize($state->tmp) === 0) {
                    @unlink($state->tmp);
                }

                if (!$retrySame) {
                    $state->cand_idx++;
                }

                unset($activeHandles[$key]);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);

                if ($state->cand_idx < count($state->candidates)) {
                    $state->http_code = 0;
                    $state->content_length = 0;
                    $state->is_append = false;
                    $state->written = 0;
                    $nextCh = $this->createEasyDownloadHandle($state, $sh);
                    if ($nextCh) {
                        curl_multi_add_handle($mh, $nextCh);
                        $activeHandles[(int) $nextCh] = ['ch' => $nextCh, 'state' => $state];
                        continue;
                    }
                }

                $completedCount++;
                $onDone($state->item, false, $state->saw_cdn_404, $state->written);
                $attachNext();
            }

            if ($onTick && !empty($activeHandles) && (microtime(true) - $lastTickEmit) >= 0.6) {
                $lastTickEmit = microtime(true);
                $totalSpeed = 0.0;
                $firstLabel = '';
                foreach ($activeHandles as $entry) {
                    $st = $entry['state'];
                    $spd = curl_getinfo($entry['ch'], CURLINFO_SPEED_DOWNLOAD);
                    if (is_numeric($spd)) $totalSpeed += (float) $spd;
                    if ($firstLabel === '') $firstLabel = basename($st->item['rel']);
                }
                $onTick($firstLabel . ' (' . count($activeHandles) . ' active)', $totalSpeed);
            }

            if ($running > 0) {
                if (curl_multi_select($mh, 0.25) === -1) {
                    usleep(10000);
                }
            }
        } while ($running > 0 || !empty($activeHandles));

        curl_multi_close($mh);
        if ($sh) {
            curl_share_close($sh);
        }
        return $completedCount;
    }

    protected function createEasyDownloadHandle(\stdClass $state, $shareHandle = null)
    {
        $url = $state->candidates[$state->cand_idx] ?? '';
        if ($url === '') return null;
        $ch = curl_init($url);
        if ($ch === false) return null;

        if ($shareHandle) {
            curl_setopt($ch, CURLOPT_SHARE, $shareHandle);
        }
        if (defined('CURL_HTTP_VERSION_2TLS')) {
            curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2TLS);
        }

        $opts = [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_LOW_SPEED_LIMIT => 2048,
            CURLOPT_LOW_SPEED_TIME => 45,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use ($state) {
                $trimmed = trim($line);
                if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $trimmed, $m)) {
                    $state->http_code = (int) $m[1];
                    $state->content_length = 0;
                    if (is_resource($state->fh)) {
                        fclose($state->fh);
                        $state->fh = null;
                    }
                    $state->is_append = ($state->http_code === 206 && $state->existing_bytes > 0);
                } elseif (preg_match('#^Content-Length:\s*(\d+)#i', $trimmed, $m)) {
                    $state->content_length = (int) $m[1];
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($c, $chunk) use ($state) {
                if ($state->http_code !== 200 && $state->http_code !== 206) {
                    return strlen($chunk);
                }
                if (!is_resource($state->fh)) {
                    $mode = $state->is_append ? 'ab' : 'wb';
                    $state->fh = @fopen($state->tmp, $mode);
                    if (!is_resource($state->fh)) return 0;
                }
                $bytes = fwrite($state->fh, $chunk);
                if ($bytes === false) return 0;
                $state->written += $bytes;
                return $bytes;
            },
        ];

        if ($state->existing_bytes > 0) {
            $opts[CURLOPT_RANGE] = $state->existing_bytes . '-';
        }
        curl_setopt_array($ch, $opts);
        return $ch;
    }

    protected function tryS3Fallback(string $relativePath, $settings): bool
    {
        $canTryS3 = (($settings && ($settings->storage_disk ?? '') === 's3') || config('filesystems.disks.s3.key'));
        if (!$canTryS3) return false;
        $publicDisk = Storage::disk('public');
        $targetPath = $publicDisk->path($relativePath);
        $tmpPath = $targetPath . '.part';
        try {
            $s3Stream = Storage::disk('s3')->readStream($relativePath);
            if (!is_resource($s3Stream)) return false;
            $out = fopen($tmpPath, 'wb');
            if (!is_resource($out)) {
                fclose($s3Stream);
                return false;
            }
            $copied = stream_copy_to_stream($s3Stream, $out);
            fclose($out);
            fclose($s3Stream);
            if (file_exists($tmpPath) && filesize($tmpPath) > 0 && @rename($tmpPath, $targetPath)) {
                if (is_int($copied)) $this->stats['bytes'] += $copied;
                return true;
            }
        } catch (\Throwable $e) {
            Log::warning("[CloudSync] S3 fallback failed for {$relativePath}: " . $e->getMessage());
        }
        return false;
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

        if (Schema::hasTable('creator_contents')) {
            foreach (DB::table('creator_contents')->get() as $c) {
                foreach (['video_url', 'trailer_url', 'thumbnail', 'thumbnail_url', 'poster_url'] as $field) {
                    if (!empty($c->$field)) $urls[] = $c->$field;
                }
            }
        }

        // Collect cast/crew avatars last so core movies, posters, sliders, and shows sync first
        if (Schema::hasTable('creatives')) {
            $campNames = Schema::hasTable('campaigns')
                ? DB::table('campaigns')->pluck('name', 'id')
                : collect();
            foreach (DB::table('creatives')->get() as $cr) {
                $url = trim((string) ($cr->file_url ?? ''));
                if ($url === '' || isset($seen[$url]) || str_contains($url, 'example.com') || str_contains($url, 'e2e-ad.mp4')) {
                    continue;
                }
                $cleanAdUrl = strtok($url, '?') ?: '';
                $ext = pathinfo($cleanAdUrl, PATHINFO_EXTENSION);
                $rel = 'ads/ad_' . (int) $cr->id . ($ext ? '.' . $ext : '.mp4');
                $seen[$url] = true;
                $campName = $campNames->get($cr->campaign_id) ?: ('Campaign #' . $cr->campaign_id);
                $items[] = [
                    'category' => 'ads',
                    'entity_type' => 'ad',
                    'entity_id' => (int) $cr->id,
                    'title' => "{$campName} (Ad #{$cr->id})",
                    'url' => $url,
                    'rel' => $rel,
                    'priority' => 12,
                ];
            }
        }
        if (Schema::hasTable('actor_director')) {
            foreach (DB::table('actor_director')->get() as $actor) {
                if (!empty($actor->ad_image)) $urls[] = $actor->ad_image;
            }
        }

        return array_values(array_unique(array_filter($urls)));
    }

    public function resolveSettingsAndUrlsSync(array $urls, int $concurrency = 6): array
    {
        $this->visitedDownloads = [];
        $this->stats = ['downloaded' => 0, 'cached' => 0, 'missing' => 0, 'failed' => 0, 'bytes' => 0];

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

        $queue = array_values(array_unique(array_filter(array_map('strval', $urls))));
        if (!empty($queue)) {
            $this->syncQueueInParallel($queue, $settings, max(1, min(12, $concurrency)), microtime(true));
        }

        if (function_exists('clear_api_cache')) {
            clear_api_cache();
        }

        return $this->stats;
    }

    public function extractRelativePath(string $url, ?string $bucket): ?string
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
            if ($serverUrl !== '') {
                $candidates[] = $serverUrl . '/' . $relativePath;
                $candidates[] = $serverUrl . '/storage/' . $relativePath;
            }
        } else {
            if ($cdnBase !== '') {
                $candidates[] = $cdnBase . '/' . $relativePath;
            }
            if ($serverUrl !== '') {
                $candidates[] = $serverUrl . '/' . $relativePath;
                $candidates[] = $serverUrl . '/storage/' . $relativePath;
            }
        }

        return array_values(array_unique(array_filter($candidates)));
    }

    protected function rewriteCatalogReferencesToLocal(string $originalUrl, string $relativePath): void
    {
        $localWebPath = 'storage/' . ltrim($relativePath, '/');
        if ($originalUrl === $localWebPath || $originalUrl === '/' . $localWebPath) {
            return;
        }

        static $tableColsCache = [];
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
            if (!isset($tableColsCache[$table])) {
                $tableColsCache[$table] = Schema::hasTable($table)
                    ? array_flip(Schema::getColumnListing($table))
                    : false;
            }
            $existingCols = $tableColsCache[$table];
            if ($existingCols === false) continue;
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
