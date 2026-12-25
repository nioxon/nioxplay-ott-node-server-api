<?php

namespace App\Services;

use App\Models\Creative;
use App\Models\MediaSyncTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Low-Speed Tolerant, Byte-Resumable Cloud Media Downloader.
 *
 * Designed for moving buses on 2G/3G/4G hotspots:
 *  - Uses HTTP Range byte-offset `.part` resumption so interrupted downloads never restart from 0.
 *  - Tolerates slow speeds down to 512 B/s for 120s before failing over cleanly.
 *  - Walks fallback origins: CDN Worker -> Original URL -> Cloud Origin (/storage + root) -> S3 Stream.
 *  - Streams HLS playlists & parallel small `.ts`/`.m4s` chunks with live progress persistence.
 */
class ResumableMediaDownloader
{
    public function configureS3FromSettings($settings): void
    {
        if ($settings && ($settings->storage_disk ?? '') === 's3' && !empty($settings->aws_access_key_id)) {
            config([
                'filesystems.disks.s3.key' => $settings->aws_access_key_id,
                'filesystems.disks.s3.secret' => $settings->aws_secret_access_key,
                'filesystems.disks.s3.region' => $settings->aws_default_region ?: config('filesystems.disks.s3.region'),
                'filesystems.disks.s3.bucket' => $settings->aws_bucket ?: config('filesystems.disks.s3.bucket'),
                'filesystems.disks.s3.endpoint' => $settings->aws_endpoint ?: config('filesystems.disks.s3.endpoint'),
                'filesystems.disks.s3.use_path_style_endpoint' => (bool) ($settings->aws_use_path_style_endpoint ?? true),
            ]);
            Storage::forgetDisk('s3');
        }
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
        $parts = array_filter(explode('/', str_replace('\\', '/', $rel)), fn ($seg) => $seg !== '' && $seg !== '.' && $seg !== '..');
        $safeRel = implode('/', $parts);

        return $safeRel !== '' ? $safeRel : null;
    }

    public function resolveCdnBase($settings): string
    {
        $raw = $settings->aws_url ?? config('filesystems.disks.s3.url') ?? env('CDN_URL', '');
        $trimmed = rtrim((string) $raw, '/');
        return $trimmed !== '' ? $trimmed : 'https://cdn.nioxplay.com';
    }

    public function buildHttpCandidates(string $url, string $relativePath, $settings): array
    {
        $cdnBase = $this->resolveCdnBase($settings);
        $serverUrl = rtrim((string) config('services.cloud_sync.server_url'), '/');
        $masterApiUrl = rtrim((string) config('nioxads.api_url'), '/');
        $candidates = [];

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            if ($cdnBase !== '') {
                $candidates[] = $cdnBase . '/' . $relativePath;
            }
            $candidates[] = $url;
            if ($serverUrl !== '') {
                $candidates[] = $serverUrl . '/' . $relativePath;
                $candidates[] = $serverUrl . '/storage/' . $relativePath;
            }
            if ($masterApiUrl !== '' && !str_contains($masterApiUrl, '.test')) {
                $candidates[] = $masterApiUrl . '/' . $relativePath;
                $candidates[] = $masterApiUrl . '/storage/' . $relativePath;
            }
        } else {
            if ($cdnBase !== '') {
                $candidates[] = $cdnBase . '/' . $relativePath;
            }
            if ($serverUrl !== '') {
                $candidates[] = $serverUrl . '/' . $relativePath;
                $candidates[] = $serverUrl . '/storage/' . $relativePath;
            }
            if ($masterApiUrl !== '' && !str_contains($masterApiUrl, '.test')) {
                $candidates[] = $masterApiUrl . '/' . $relativePath;
                $candidates[] = $masterApiUrl . '/storage/' . $relativePath;
            }
        }

        return array_values(array_unique(array_filter($candidates)));
    }

    public function processTask(MediaSyncTask $task): bool
    {
        $settings = Schema::hasTable('settings') ? DB::table('settings')->first() : null;
        $this->configureS3FromSettings($settings);

        $task->refresh();
        if ($task->status === 'paused') {
            return true;
        }

        $task->update([
            'status' => 'downloading',
            'attempts' => $task->attempts + 1,
            'started_at' => $task->started_at ?: now(),
            'last_error' => null,
        ]);

        if ($task->entity_type === 'ad' && $task->entity_id) {
            return $this->processAdCreativeTask($task);
        }

        $publicDisk = Storage::disk('public');
        $rel = ltrim((string) $task->relative_path, '/');
        if ($rel === '') {
            $task->update(['status' => 'failed', 'last_error' => 'Empty relative path']);
            return false;
        }

        $targetPath = $publicDisk->path($rel);
        $alreadyCached = $publicDisk->exists($rel) && $publicDisk->size($rel) > 0;

        if (!$alreadyCached) {
            $dlResult = $this->downloadWithFallbacks($task->source_url, $rel, $targetPath, $settings, $task);
            if (!$dlResult['ok']) {
                $status = $dlResult['all_404'] ? 'missing_404' : 'failed';
                $task->update([
                    'status' => $status,
                    'speed_bps' => 0,
                    'last_error' => mb_substr((string) ($dlResult['error'] ?? 'Download failed'), 0, 500),
                ]);
                return $dlResult['all_404'];
            }
        } else {
            $sz = (int) $publicDisk->size($rel);
            $task->update([
                'bytes_downloaded' => $sz,
                'total_bytes' => $sz,
                'progress_pct' => 100,
            ]);
        }

        // If HLS playlist, download child playlists and segments with resumable parallel batching FIRST
        if (str_ends_with(strtolower($rel), '.m3u8')) {
            $hlsResult = $this->syncHlsSegments($task->source_url, $rel, $settings, $task);
            if (!$hlsResult['ok']) {
                $task->update([
                    'status' => 'failed',
                    'speed_bps' => 0,
                    'last_error' => mb_substr((string) ($hlsResult['error'] ?? 'Incomplete HLS segments'), 0, 500),
                ]);
                return false;
            }
        }

        $this->rewriteCatalogReferencesToLocal($task->source_url, $rel);

        $finalSize = file_exists($targetPath) ? (int) filesize($targetPath) : $task->bytes_downloaded;
        $task->update([
            'status' => 'completed',
            'progress_pct' => 100,
            'speed_bps' => 0,
            'bytes_downloaded' => max($task->bytes_downloaded, $finalSize),
            'total_bytes' => max($task->total_bytes, $finalSize),
            'completed_at' => now(),
            'last_error' => null,
        ]);

        if (function_exists('clear_api_cache')) {
            clear_api_cache();
        }
        return true;
    }

    protected function processAdCreativeTask(MediaSyncTask $task): bool
    {
        $creative = Creative::find($task->entity_id);
        if (!$creative || empty($creative->file_url)) {
            $task->update(['status' => 'missing_404', 'last_error' => 'Ad creative or source URL not found']);
            return true;
        }

        $cleanUrl = strtok((string) $creative->file_url, '?') ?: '';
        $ext = pathinfo($cleanUrl, PATHINFO_EXTENSION);
        $filename = 'ad_' . $creative->id . ($ext ? '.' . $ext : '.mp4');
        $relPath = 'ads/' . $filename;
        $localDisk = Storage::disk('local');
        @mkdir($localDisk->path('ads'), 0775, true);
        $targetPath = $localDisk->path($relPath);

        if ($localDisk->exists($relPath) && $localDisk->size($relPath) > 0 && $creative->is_downloaded) {
            $sz = (int) $localDisk->size($relPath);
            $task->update([
                'status' => 'completed',
                'bytes_downloaded' => $sz,
                'total_bytes' => $sz,
                'progress_pct' => 100,
                'speed_bps' => 0,
                'completed_at' => now(),
            ]);
            return true;
        }

        $settings = \Illuminate\Support\Facades\Schema::hasTable('settings')
            ? \Illuminate\Support\Facades\DB::table('settings')->first()
            : null;
        $this->configureS3FromSettings($settings);
        $bucket = $settings->aws_bucket ?? env('AWS_BUCKET', 'niox-main-bucket');
        $srcUrl = trim((string) $creative->file_url);
        $s3Rel = $this->extractRelativePath($srcUrl, $bucket) ?: ltrim($srcUrl, '/');
        $res = $this->downloadWithFallbacks($srcUrl, $s3Rel, $targetPath, $settings, $task);
        if (!$res['ok']) {
            $task->update([
                'status' => ($res['http_code'] ?? 0) === 404 ? 'missing_404' : 'failed',
                'speed_bps' => 0,
                'last_error' => $res['error'] ?? 'Ad download failed',
            ]);
            return ($res['http_code'] ?? 0) === 404;
        }

        $busCdnDir = '/opt/nioxon/media/hls/ads';
        if (is_dir('/opt/nioxon/media/hls') && !is_dir($busCdnDir)) {
            @mkdir($busCdnDir, 0775, true);
        }
        if (is_dir($busCdnDir) && is_writable($busCdnDir)) {
            @copy($targetPath, $busCdnDir . '/' . $filename);
        }

        $creative->update([
            'local_path' => $relPath,
            'is_downloaded' => true,
            'downloaded_at' => now(),
        ]);

        $finalSize = file_exists($targetPath) ? (int) filesize($targetPath) : $res['bytes'];
        $task->update([
            'status' => 'completed',
            'bytes_downloaded' => $finalSize,
            'total_bytes' => $finalSize,
            'progress_pct' => 100,
            'speed_bps' => 0,
            'completed_at' => now(),
            'last_error' => null,
        ]);
        return true;
    }

    public function downloadWithFallbacks(string $url, string $rel, string $targetPath, $settings, ?MediaSyncTask $task = null): array
    {
        $candidates = $this->buildHttpCandidates($url, $rel, $settings);
        $attemptsLog = [];
        $all404 = true;

        foreach ($candidates as $candidateUrl) {
            $res = $this->streamRangeToFile($candidateUrl, $targetPath, $task);
            if ($res['ok']) {
                return ['ok' => true, 'all_404' => false, 'bytes' => $res['bytes']];
            }
            if (!in_array($res['http_code'], [404, 403], true)) {
                $all404 = false;
            }
            $host = parse_url($candidateUrl, PHP_URL_HOST) ?: 'http';
            $attemptsLog[] = "{$host}:{$res['http_code']}";
        }

        // Try authenticated S3/Backblaze B2 stream fallback whenever S3 credentials exist
        $hasS3 = (($settings && ($settings->storage_disk ?? '') === 's3') || !empty(config('filesystems.disks.s3.key')));
        if ($hasS3) {
            $s3Ok = $this->tryS3Stream($rel, $targetPath);
            if ($s3Ok['ok']) {
                return ['ok' => true, 'all_404' => false, 'bytes' => $s3Ok['bytes']];
            }
            if (!empty($s3Ok['error'])) {
                $attemptsLog[] = $s3Ok['error'];
            }
        }

        $summaryErr = !empty($attemptsLog)
            ? (implode(' | ', $attemptsLog) . " (path: {$rel})")
            : "No downloadable origin for {$rel}";
        return ['ok' => false, 'all_404' => $all404, 'error' => $summaryErr];
    }

    /**
     * Streams URL to $targetPath using `.part` staging and HTTP Range resumption.
     * Tuned specifically for low-bandwidth / unstable cellular links.
     */
    public function streamRangeToFile(string $downloadUrl, string $targetPath, ?MediaSyncTask $task = null): array
    {
        $dir = dirname($targetPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'http_code' => 0, 'bytes' => 0, 'error' => "Cannot create directory {$dir}"];
        }

        $tmpPath = $targetPath . '.part';
        $existingBytes = (file_exists($tmpPath) && filesize($tmpPath) > 0) ? (int) filesize($tmpPath) : 0;

        $ch = curl_init($downloadUrl);
        if ($ch === false) {
            return ['ok' => false, 'http_code' => 0, 'bytes' => 0, 'error' => 'curl_init failed'];
        }

        $httpCode = 0;
        $contentLength = 0;
        $fh = null;
        $isAppend = false;
        $writtenNow = 0;
        $startedAt = microtime(true);
        $lastDbTick = $startedAt;

        $opts = [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 6,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 0,
            // Survive 2G/3G bus connections: tolerate down to 512 B/s for 120 seconds
            CURLOPT_LOW_SPEED_LIMIT => 512,
            CURLOPT_LOW_SPEED_TIME => 120,
            CURLOPT_BUFFERSIZE => 131072,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$httpCode, &$contentLength, &$fh, &$isAppend, $existingBytes) {
                $trimmed = trim($line);
                if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $trimmed, $m)) {
                    $httpCode = (int) $m[1];
                    $contentLength = 0;
                    if (is_resource($fh)) {
                        fclose($fh);
                        $fh = null;
                    }
                    $isAppend = ($httpCode === 206 && $existingBytes > 0);
                } elseif (preg_match('#^Content-Length:\s*(\d+)#i', $trimmed, $m)) {
                    $contentLength = (int) $m[1];
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$httpCode, &$fh, &$isAppend, &$writtenNow, $tmpPath) {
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
            CURLOPT_PROGRESSFUNCTION => function ($c, $dlTotal, $dlNow) use ($task, &$httpCode, &$isAppend, &$lastDbTick, $existingBytes, $startedAt) {
                if (!$task || ($httpCode !== 200 && $httpCode !== 206)) {
                    return 0;
                }
                $now = microtime(true);
                if (($now - $lastDbTick) < 1.5) {
                    return 0;
                }
                $lastDbTick = $now;

                // Honor Pause/Stop requests promptly
                $curStatus = MediaSyncTask::where('id', $task->id)->value('status');
                if ($curStatus === 'paused') {
                    return 1; // Aborts cURL cleanly while keeping .part file intact
                }

                $curBytes = $isAppend ? ($existingBytes + (int) $dlNow) : (int) $dlNow;
                $totBytes = ($isAppend && $dlTotal > 0) ? ($existingBytes + (int) $dlTotal) : (int) $dlTotal;
                $speed = (int) ($dlNow / max(0.2, $now - $startedAt));
                $pct = $totBytes > 0 ? min(99, (int) floor(($curBytes / $totBytes) * 100)) : $task->progress_pct;

                MediaSyncTask::where('id', $task->id)->update([
                    'bytes_downloaded' => $curBytes,
                    'total_bytes' => $totBytes,
                    'speed_bps' => $speed,
                    'progress_pct' => $pct,
                ]);
                return 0;
            },
        ];

        if ($existingBytes > 0) {
            $opts[CURLOPT_RANGE] = "{$existingBytes}-";
        }
        if (defined('CURL_HTTP_VERSION_2TLS')) {
            $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
        }

        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if (is_resource($fh)) {
            fclose($fh);
        }

        if ($httpCode === 416 && $existingBytes > 0) {
            @unlink($tmpPath);
            return $this->streamRangeToFile($downloadUrl, $targetPath, $task);
        }

        if (!$ok || ($httpCode !== 200 && $httpCode !== 206)) {
            if (file_exists($tmpPath) && filesize($tmpPath) === 0) {
                @unlink($tmpPath);
            }
            return [
                'ok' => false,
                'http_code' => $httpCode,
                'bytes' => $writtenNow,
                'error' => $curlErr ?: "HTTP status {$httpCode}",
            ];
        }

        clearstatcache(true, $tmpPath);
        $expectedTotal = ($isAppend && $contentLength > 0) ? ($existingBytes + $contentLength) : $contentLength;
        $finalSize = file_exists($tmpPath) ? (int) filesize($tmpPath) : 0;
        if ($finalSize <= 0 || ($expectedTotal > 0 && $finalSize < $expectedTotal)) {
            return [
                'ok' => false,
                'http_code' => $httpCode,
                'bytes' => $finalSize,
                'error' => "Partial download ({$finalSize}/{$expectedTotal} bytes) — saved .part for resume",
            ];
        }

        if (!@rename($tmpPath, $targetPath)) {
            return ['ok' => false, 'http_code' => $httpCode, 'bytes' => $finalSize, 'error' => 'Rename failed'];
        }

        return ['ok' => true, 'http_code' => $httpCode, 'bytes' => $finalSize];
    }

    protected function tryS3Stream(string $relativePath, string $targetPath): array
    {
        $tmpPath = $targetPath . '.part';
        $dir = dirname($targetPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        try {
            $s3Stream = Storage::disk('s3')->readStream($relativePath);
            if (!is_resource($s3Stream)) {
                return ['ok' => false, 'bytes' => 0, 'error' => 'S3 object unreadable'];
            }
            $out = fopen($tmpPath, 'wb');
            if (!is_resource($out)) {
                fclose($s3Stream);
                return ['ok' => false, 'bytes' => 0, 'error' => 'Cannot open target for S3 write'];
            }
            $copied = stream_copy_to_stream($s3Stream, $out);
            fclose($out);
            fclose($s3Stream);
            if (file_exists($tmpPath) && filesize($tmpPath) > 0 && @rename($tmpPath, $targetPath)) {
                return ['ok' => true, 'bytes' => (int) filesize($targetPath)];
            }
        } catch (\Throwable $e) {
            if (file_exists($tmpPath) && filesize($tmpPath) === 0) {
                @unlink($tmpPath);
            }
            return ['ok' => false, 'bytes' => 0, 'error' => 'S3 error: ' . $e->getMessage()];
        }
        return ['ok' => false, 'bytes' => 0, 'error' => 'S3 copy empty'];
    }

    public function isHlsPlaylistFullyCached(string $playlistRel, ?string $bucket = null): bool
    {
        $publicDisk = Storage::disk('public');
        $playlistRel = ltrim($playlistRel, '/');
        if (!$publicDisk->exists($playlistRel) || $publicDisk->size($playlistRel) <= 0) {
            return false;
        }

        $playlists = [$playlistRel];
        $visited = [];
        $hasMediaSegments = false;

        while (!empty($playlists)) {
            $curRel = array_shift($playlists);
            if (isset($visited[$curRel])) continue;
            $visited[$curRel] = true;

            if (!$publicDisk->exists($curRel) || $publicDisk->size($curRel) <= 0) {
                return false;
            }

            $content = $publicDisk->get($curRel);
            if (empty($content)) return false;

            $dir = trim(dirname($curRel), './');
            $prefix = $dir !== '' ? ($dir . '/') : '';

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

                if (str_starts_with($childRef, 'http://') || str_starts_with($childRef, 'https://') || str_starts_with($childRef, '/')) {
                    $childRel = $this->extractRelativePath($childRef, $bucket);
                } else {
                    $childRel = ltrim($prefix . ltrim($childRef, '/'), '/');
                }
                if (!$childRel) continue;

                if (str_ends_with(strtolower($childRel), '.m3u8')) {
                    $playlists[] = $childRel;
                } else {
                    $hasMediaSegments = true;
                    if (!$publicDisk->exists($childRel) || $publicDisk->size($childRel) <= 0) {
                        return false;
                    }
                }
            }
        }

        return $hasMediaSegments || count($visited) > 0;
    }

    protected function syncHlsSegments(string $playlistUrl, string $playlistRel, $settings, MediaSyncTask $task): array
    {
        $publicDisk = Storage::disk('public');
        $bucket = $settings->aws_bucket ?? env('AWS_BUCKET', 'niox-main-bucket');
        $cdnBase = $this->resolveCdnBase($settings);

        $playlists = [['url' => $playlistUrl, 'rel' => $playlistRel]];
        $visited = [];
        $segments = [];

        while (!empty($playlists)) {
            $cur = array_shift($playlists);
            if (isset($visited[$cur['rel']])) continue;
            $visited[$cur['rel']] = true;

            $content = $publicDisk->exists($cur['rel']) ? $publicDisk->get($cur['rel']) : '';
            if (empty($content)) continue;

            $cleanUrl = strtok($cur['url'], '?') ?: $cur['url'];
            $curDir = trim(dirname($cur['rel']), './');
            $baseUrlDir = str_starts_with($cleanUrl, 'http')
                ? (rtrim(dirname($cleanUrl), '/') . '/')
                : ($cdnBase . '/' . ($curDir !== '' ? ($curDir . '/') : ''));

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

                if (str_starts_with($childRef, 'http://') || str_starts_with($childRef, 'https://')) {
                    $childUrl = $childRef;
                    $childRel = $this->extractRelativePath($childUrl, $bucket);
                } elseif (str_starts_with($childRef, '/')) {
                    $childRel = $this->extractRelativePath($childRef, $bucket);
                    $childUrl = $childRel ? ($cdnBase . '/' . $childRel) : '';
                } else {
                    $childRel = ltrim(($curDir !== '' ? ($curDir . '/') : '') . ltrim($childRef, '/'), '/');
                    $childUrl = $baseUrlDir . ltrim($childRef, '/');
                }
                if (!$childRel || !$childUrl) continue;

                if (str_ends_with(strtolower($childRel), '.m3u8')) {
                    if (!($publicDisk->exists($childRel) && $publicDisk->size($childRel) > 0)) {
                        $subRes = $this->downloadWithFallbacks($childUrl, $childRel, $publicDisk->path($childRel), $settings);
                        if (!$subRes['ok']) {
                            return ['ok' => false, 'error' => "Child playlist failed ({$childRel}): " . ($subRes['error'] ?? '')];
                        }
                    }
                    $playlists[] = ['url' => $childUrl, 'rel' => $childRel];
                } else {
                    $segments[$childRel] = ['url' => $childUrl, 'rel' => $childRel];
                }
            }
        }

        if (empty($segments)) {
            return ['ok' => true];
        }

        $totalSegs = count($segments);
        $doneSegs = 0;
        $totalBytes = 0;
        $failedSegs = 0;
        $lastErr = '';
        $startedAt = microtime(true);

        foreach ($segments as $seg) {
            if (MediaSyncTask::where('id', $task->id)->value('status') === 'paused') {
                return ['ok' => false, 'error' => 'Paused by operator'];
            }
            $segTarget = $publicDisk->path($seg['rel']);
            if ($publicDisk->exists($seg['rel']) && $publicDisk->size($seg['rel']) > 0) {
                $totalBytes += (int) $publicDisk->size($seg['rel']);
                $doneSegs++;
            } else {
                $res = $this->downloadWithFallbacks($seg['url'], $seg['rel'], $segTarget, $settings);
                $doneSegs++;
                if ($res['ok']) {
                    $totalBytes += (int) ($res['bytes'] ?? 0);
                } else {
                    $failedSegs++;
                    $lastErr = (string) ($res['error'] ?? 'Segment error');
                }
            }

            if ($doneSegs === $totalSegs || ($doneSegs % 5) === 0) {
                $elapsed = max(0.2, microtime(true) - $startedAt);
                MediaSyncTask::where('id', $task->id)->update([
                    'bytes_downloaded' => $totalBytes,
                    'progress_pct' => min(99, (int) floor(($doneSegs / $totalSegs) * 100)),
                    'speed_bps' => (int) ($totalBytes / $elapsed),
                ]);
            }
        }

        if ($failedSegs > 0 && $failedSegs === $totalSegs) {
            return ['ok' => false, 'error' => $lastErr ?: 'All HLS segments failed'];
        }
        return ['ok' => true];
    }

    public function rewriteCatalogReferencesToLocal(string $originalUrl, string $relativePath): void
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
            $creatorCols = $tableColsCache['creator_contents'] ??= (Schema::hasTable('creator_contents')
                ? array_flip(Schema::getColumnListing('creator_contents'))
                : false);
            if ($creatorCols !== false) {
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
                                    if ($idx === 0) $q->where($col, 'like', '%' . $relativePath . '%');
                                    else $q->orWhere($col, 'like', '%' . $relativePath . '%');
                                }
                            })
                            ->update(['local_thumbnail_path' => $relativePath]);
                    }
                }
            }
        }
    }
}
