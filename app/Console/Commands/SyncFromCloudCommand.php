<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class SyncFromCloudCommand extends Command
{
    protected $signature = 'ott:sync-cloud {--force : Force sync even if errors occur}';
    protected $description = 'Synchronize content catalog database and media assets (including CDN & HLS chunks) from cloud server to local server.';

    protected array $visitedDownloads = [];

    public function handle(): int
    {
        $serverUrl = config('services.cloud_sync.server_url');
        $token = config('services.cloud_sync.token');

        if (empty($serverUrl) || empty($token)) {
            $this->error('Error: Cloud Sync Server URL or Token is not configured in .env.');
            $this->comment('Please define CLOUD_SERVER_URL and CLOUD_SYNC_TOKEN in your local .env file.');
            return Command::FAILURE;
        }

        $this->info('====================================================');
        $this->info('Starting OTT Cloud-to-Local Catalog Sync...');
        $this->info('Cloud Endpoint: ' . $serverUrl);
        $this->info('====================================================');

        try {
            $response = Http::withoutVerifying()
                ->withToken($token)
                ->timeout(180)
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

        $mediaUrls = $this->collectMediaUrls();
        if (empty($mediaUrls)) {
            $this->info('No media files found to sync.');
            return Command::SUCCESS;
        }

        $this->info('Found ' . count($mediaUrls) . ' unique media references. Streaming assets to disk...');

        $bar = $this->output->createProgressBar(count($mediaUrls));
        $bar->start();
        foreach ($mediaUrls as $url) {
            $this->downloadFile((string) $url, $settings);
            $bar->advance();
        }
        $bar->finish();

        if (function_exists('clear_api_cache')) {
            clear_api_cache();
        }

        $this->newLine(2);
        $this->info('OTT Catalog & Media Sync Completed Successfully!');
        return Command::SUCCESS;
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

    protected function downloadFile(string $url, $settings): void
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

        if (!$alreadyCached) {
            $streamed = false;
            $targetPath = $publicDisk->path($relativePath);
            $dir = dirname($targetPath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $tmpPath = $targetPath . '.part';

            // 1. Try streaming directly from S3 / Backblaze B2 without loading whole file in RAM
            if (($settings && ($settings->storage_disk ?? '') === 's3') || config('filesystems.disks.s3.key')) {
                try {
                    $s3Stream = Storage::disk('s3')->readStream($relativePath);
                    if (is_resource($s3Stream)) {
                        $out = @fopen($tmpPath, 'wb');
                        if (is_resource($out)) {
                            stream_copy_to_stream($s3Stream, $out);
                            fclose($out);
                            $streamed = file_exists($tmpPath) && filesize($tmpPath) > 0;
                        }
                        fclose($s3Stream);
                    }
                } catch (\Throwable $e) {
                    if (file_exists($tmpPath)) @unlink($tmpPath);
                }
            }

            // 2. Fallback: stream directly to disk via HTTP sink (works with cdn.nioxplay.com or signed URLs)
            if (!$streamed) {
                try {
                    $downloadUrl = str_starts_with($url, 'http')
                        ? $url
                        : (rtrim((string) config('services.cloud_sync.server_url'), '/') . '/storage/' . $relativePath);

                    $response = Http::withoutVerifying()
                        ->timeout(600)
                        ->withOptions(['sink' => $tmpPath])
                        ->get($downloadUrl);

                    $streamed = $response->successful() && file_exists($tmpPath) && filesize($tmpPath) > 0;
                    if (!$streamed && file_exists($tmpPath)) {
                        @unlink($tmpPath);
                    }
                } catch (\Throwable $e) {
                    if (file_exists($tmpPath)) @unlink($tmpPath);
                    Log::error("[CloudSync] Failed streaming media file {$url}: " . $e->getMessage());
                }
            }

            if ($streamed && file_exists($tmpPath)) {
                @rename($tmpPath, $targetPath);
                $alreadyCached = true;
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
