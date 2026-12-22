<?php

namespace App\Console\Commands;

use App\Jobs\SyncMediaFileJob;
use App\Models\Creative;
use App\Models\MediaSyncTask;
use App\Services\MediaDownloadService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class LibraryManageCommand extends Command
{
    protected $signature = 'ott:library
        {action : list|fetch|delete-local|queue-status|retry-failed|pause-queue}
        {--type=all : all|movies|series|masala|ads|movie|episode|ad}
        {--id= : Target item ID for fetch or delete-local}
        {--missing : Fetch all missing items in the selected --type category}
        {--search= : Filter items by title or filename}
        {--status=all : all|downloaded|missing}';

    protected $description = 'Inspect, queue background downloads for, or manage local offline media files across Movies, Web-Series, Masala Shorts, and Ads.';

    public function handle(): int
    {
        $action = strtolower((string) $this->argument('action'));
        if ($action === 'list') {
            return $this->handleList();
        }
        if ($action === 'fetch') {
            return $this->handleFetch();
        }
        if ($action === 'delete-local') {
            return $this->handleDeleteLocal();
        }
        if ($action === 'queue-status') {
            return $this->handleQueueStatus();
        }
        if ($action === 'retry-failed') {
            return $this->handleRetryFailed();
        }
        if ($action === 'pause-queue') {
            return $this->handlePauseQueue();
        }

        $this->line(json_encode(['ok' => false, 'error' => "Unsupported action: {$action}"]));
        return Command::FAILURE;
    }

    protected function handleList(): int
    {
        $type = strtolower((string) $this->option('type'));
        $search = strtolower(trim((string) $this->option('search')));
        $statusFilter = strtolower((string) $this->option('status'));

        $syncCmd = new SyncFromCloudCommand();
        $downloader = app(\App\Services\ResumableMediaDownloader::class);
        $settings = Schema::hasTable('settings') ? DB::table('settings')->first() : null;
        $bucket = $settings->aws_bucket ?? env('AWS_BUCKET', 'niox-main-bucket');
        $publicDisk = Storage::disk('public');
        $localDisk = Storage::disk('local');

        $allItems = [];
        $summary = [
            'movies' => ['total' => 0, 'downloaded' => 0, 'missing' => 0, 'bytes' => 0],
            'series' => ['total' => 0, 'downloaded' => 0, 'missing' => 0, 'bytes' => 0],
            'masala' => ['total' => 0, 'downloaded' => 0, 'missing' => 0, 'bytes' => 0],
            'ads'    => ['total' => 0, 'downloaded' => 0, 'missing' => 0, 'bytes' => 0],
        ];

        $inspectPublicMedia = function (?string $primaryUrl, ?string $thumbUrl) use ($syncCmd, $downloader, $bucket, $publicDisk): array {
            $rel = $primaryUrl ? $syncCmd->extractRelativePath($primaryUrl, $bucket) : null;
            $thumbRel = $thumbUrl ? $syncCmd->extractRelativePath($thumbUrl, $bucket) : null;
            $downloaded = false;
            $bytes = 0;

            if ($rel && $publicDisk->exists($rel) && $publicDisk->size($rel) > 0) {
                $fullPath = $publicDisk->path($rel);
                if (str_ends_with(strtolower($rel), '.m3u8')) {
                    $downloaded = $downloader->isHlsPlaylistFullyCached($rel, $bucket);
                    $bytes = $this->hlsDirectorySizeBytes(dirname($fullPath), $fullPath);
                } else {
                    $downloaded = true;
                    $bytes = (int) filesize($fullPath);
                }
            }
            if ($thumbRel && $publicDisk->exists($thumbRel)) {
                $bytes += (int) $publicDisk->size($thumbRel);
            }

            return [
                'downloaded' => $downloaded,
                'bytes' => $bytes,
                'local_path' => $rel ?: '',
                'source_url' => (string) ($primaryUrl ?: ''),
            ];
        };

        // 1. Movies
        if (Schema::hasTable('movie_videos')) {
            foreach (DB::table('movie_videos')->orderByDesc('id')->get() as $m) {
                $primary = $m->video_url ?: ($m->video_url_1080 ?: ($m->video_url_720 ?: ($m->video_url_480 ?: $m->download_url)));
                $thumb = $m->video_image ?: $m->video_image_thumb;
                $info = $inspectPublicMedia($primary, $thumb);
                $summary['movies']['total']++;
                $summary['movies'][$info['downloaded'] ? 'downloaded' : 'missing']++;
                $summary['movies']['bytes'] += $info['bytes'];

                if (in_array($type, ['all', 'movies', 'movie'], true)) {
                    $allItems[] = [
                        'id' => (int) $m->id,
                        'category' => 'movies',
                        'item_type' => 'movie',
                        'title' => (string) ($m->video_title ?: "Movie #{$m->id}"),
                        'subtitle' => trim(($m->duration ?: '') . ($m->status ? ' • Active' : ' • Inactive'), ' •'),
                        'media_kind' => str_ends_with(strtolower((string) $primary), '.m3u8') ? 'HLS' : 'Video',
                        'downloaded' => $info['downloaded'],
                        'bytes' => $info['bytes'],
                        'size_human' => $this->formatBytes($info['bytes']),
                        'local_path' => $info['local_path'],
                        'source_url' => $info['source_url'],
                        'has_source' => $primary !== null && trim((string) $primary) !== '',
                    ];
                }
            }
        }

        // 2. Web Series Episodes
        if (Schema::hasTable('episodes')) {
            $seriesMap = Schema::hasTable('series')
                ? DB::table('series')->pluck('series_name', 'id')->toArray()
                : [];
            $seasonMap = Schema::hasTable('season')
                ? DB::table('season')->pluck('season_name', 'id')->toArray()
                : [];

            foreach (DB::table('episodes')->orderByDesc('id')->get() as $ep) {
                $primary = $ep->video_url ?: ($ep->video_url_1080 ?: ($ep->video_url_720 ?: ($ep->video_url_480 ?: $ep->download_url)));
                $info = $inspectPublicMedia($primary, $ep->video_image);
                $summary['series']['total']++;
                $summary['series'][$info['downloaded'] ? 'downloaded' : 'missing']++;
                $summary['series']['bytes'] += $info['bytes'];

                if (in_array($type, ['all', 'series', 'episode'], true)) {
                    $sName = $seriesMap[$ep->episode_series_id] ?? 'Series';
                    $seName = $seasonMap[$ep->episode_season_id] ?? '';
                    $epTitle = trim((string) $sName . ($ep->video_title ? ' — ' . $ep->video_title : " — Ep #{$ep->id}"));
                    $allItems[] = [
                        'id' => (int) $ep->id,
                        'category' => 'series',
                        'item_type' => 'episode',
                        'title' => $epTitle,
                        'subtitle' => trim(($seName ?: '') . ($ep->duration ? ' • ' . $ep->duration : ''), ' •'),
                        'media_kind' => str_ends_with(strtolower((string) $primary), '.m3u8') ? 'HLS' : 'Episode',
                        'downloaded' => $info['downloaded'],
                        'bytes' => $info['bytes'],
                        'size_human' => $this->formatBytes($info['bytes']),
                        'local_path' => $info['local_path'],
                        'source_url' => $info['source_url'],
                        'has_source' => $primary !== null && trim((string) $primary) !== '',
                    ];
                }
            }
        }

        // 3. Masala / Creator Shorts
        if (Schema::hasTable('creator_contents')) {
            foreach (DB::table('creator_contents')->orderByDesc('id')->get() as $c) {
                $primary = $c->video_url ?: $c->local_video_path;
                $thumb = $c->thumbnail ?: ($c->thumbnail_url ?: ($c->poster_url ?? null));
                $info = $inspectPublicMedia($primary, $thumb);
                $summary['masala']['total']++;
                $summary['masala'][$info['downloaded'] ? 'downloaded' : 'missing']++;
                $summary['masala']['bytes'] += $info['bytes'];

                if (in_array($type, ['all', 'masala'], true)) {
                    $allItems[] = [
                        'id' => (int) $c->id,
                        'category' => 'masala',
                        'item_type' => 'masala',
                        'title' => (string) ($c->title ?: "Masala #{$c->id}"),
                        'subtitle' => trim(($c->content_type ?: 'Short') . ' • ' . ($c->approval_status ?: 'approved'), ' •'),
                        'media_kind' => 'Short',
                        'downloaded' => $info['downloaded'],
                        'bytes' => $info['bytes'],
                        'size_human' => $this->formatBytes($info['bytes']),
                        'local_path' => $info['local_path'],
                        'source_url' => $info['source_url'],
                        'has_source' => $primary !== null && trim((string) $primary) !== '',
                    ];
                }
            }
        }

        // 4. Ads Creatives & Campaigns
        if (Schema::hasTable('creatives')) {
            $campMap = Schema::hasTable('campaigns')
                ? DB::table('campaigns')->get()->keyBy('id')
                : collect();

            foreach (DB::table('creatives')->orderByDesc('id')->get() as $cr) {
                $camp = $campMap->get($cr->campaign_id);
                $localRel = (string) ($cr->local_path ?: '');
                $downloaded = false;
                $bytes = 0;

                if ($localRel !== '' && $localDisk->exists($localRel) && $localDisk->size($localRel) > 0) {
                    $downloaded = true;
                    $bytes = (int) $localDisk->size($localRel);
                } else {
                    $cleanUrl = strtok((string) $cr->file_url, '?') ?: '';
                    $ext = pathinfo($cleanUrl, PATHINFO_EXTENSION);
                    $guessRel = 'ads/ad_' . $cr->id . ($ext ? '.' . $ext : '.mp4');
                    if ($localDisk->exists($guessRel) && $localDisk->size($guessRel) > 0) {
                        $downloaded = true;
                        $bytes = (int) $localDisk->size($guessRel);
                        $localRel = $guessRel;
                    }
                }

                $summary['ads']['total']++;
                $summary['ads'][$downloaded ? 'downloaded' : 'missing']++;
                $summary['ads']['bytes'] += $bytes;

                if (in_array($type, ['all', 'ads', 'ad'], true)) {
                    $campName = $camp ? $camp->name : "Campaign #{$cr->campaign_id}";
                    $campStatus = $camp ? ($camp->status ?? 'active') : 'active';
                    $allItems[] = [
                        'id' => (int) $cr->id,
                        'category' => 'ads',
                        'item_type' => 'ad',
                        'title' => "{$campName} (Ad #{$cr->id})",
                        'subtitle' => trim(strtoupper((string) ($cr->type ?: 'video')) . " • {$cr->duration}s • {$campStatus}", ' •'),
                        'media_kind' => ucfirst((string) ($cr->type ?: 'Ad')),
                        'downloaded' => $downloaded,
                        'bytes' => $bytes,
                        'size_human' => $this->formatBytes($bytes),
                        'local_path' => $localRel,
                        'source_url' => (string) ($cr->file_url ?: ''),
                        'has_source' => !empty($cr->file_url),
                    ];
                }
            }
        }

        // Apply search & status filters
        $filtered = array_values(array_filter($allItems, function ($item) use ($search, $statusFilter) {
            if ($statusFilter === 'downloaded' && !$item['downloaded']) return false;
            if ($statusFilter === 'missing' && $item['downloaded']) return false;
            if ($search !== '') {
                $hay = strtolower($item['title'] . ' ' . $item['subtitle'] . ' ' . $item['local_path'] . ' ' . $item['source_url']);
                if (!str_contains($hay, $search)) return false;
            }
            return true;
        }));

        $totals = ['total' => 0, 'downloaded' => 0, 'missing' => 0, 'bytes' => 0];
        foreach ($summary as $cat => &$s) {
            $s['size_human'] = $this->formatBytes($s['bytes']);
            $totals['total'] += $s['total'];
            $totals['downloaded'] += $s['downloaded'];
            $totals['missing'] += $s['missing'];
            $totals['bytes'] += $s['bytes'];
        }
        unset($s);
        $totals['size_human'] = $this->formatBytes($totals['bytes']);

        $this->line(json_encode([
            'ok' => true,
            'totals' => $totals,
            'summary' => $summary,
            'items' => $filtered,
        ]));
        return Command::SUCCESS;
    }

    protected function handleFetch(): int
    {
        $type = strtolower((string) $this->option('type'));
        $id = (int) $this->option('id');
        $fetchMissing = (bool) $this->option('missing');

        $urlsToSync = [];
        $adsToSync = [];

        $collectMovieUrls = function ($row): array {
            $u = [];
            foreach (['video_image_thumb', 'video_image', 'trailer_url', 'video_url', 'video_url_480', 'video_url_720', 'video_url_1080', 'download_url', 'subtitle_url1', 'subtitle_url2', 'subtitle_url3'] as $f) {
                if (!empty($row->$f)) $u[] = $row->$f;
            }
            return $u;
        };

        $collectEpisodeUrls = function ($row): array {
            $u = [];
            foreach (['video_image', 'video_url', 'video_url_480', 'video_url_720', 'video_url_1080', 'download_url', 'subtitle_url1', 'subtitle_url2', 'subtitle_url3'] as $f) {
                if (!empty($row->$f)) $u[] = $row->$f;
            }
            return $u;
        };

        $collectMasalaUrls = function ($row): array {
            $u = [];
            foreach (['video_url', 'trailer_url', 'thumbnail', 'thumbnail_url', 'poster_url'] as $f) {
                if (!empty($row->$f)) $u[] = $row->$f;
            }
            return $u;
        };

        if ($id > 0) {
            if ($type === 'movie' || $type === 'movies') {
                $row = DB::table('movie_videos')->where('id', $id)->first();
                if ($row) $urlsToSync = $collectMovieUrls($row);
            } elseif ($type === 'episode' || $type === 'series') {
                $row = DB::table('episodes')->where('id', $id)->first();
                if ($row) $urlsToSync = $collectEpisodeUrls($row);
            } elseif ($type === 'masala') {
                $row = DB::table('creator_contents')->where('id', $id)->first();
                if ($row) $urlsToSync = $collectMasalaUrls($row);
            } elseif ($type === 'ad' || $type === 'ads') {
                $cr = Creative::find($id);
                if ($cr) $adsToSync[] = $cr;
            }
        } elseif ($fetchMissing) {
            if (in_array($type, ['all', 'movies', 'movie'], true) && Schema::hasTable('movie_videos')) {
                foreach (DB::table('movie_videos')->get() as $row) $urlsToSync = array_merge($urlsToSync, $collectMovieUrls($row));
            }
            if (in_array($type, ['all', 'series', 'episode'], true) && Schema::hasTable('episodes')) {
                foreach (DB::table('episodes')->get() as $row) $urlsToSync = array_merge($urlsToSync, $collectEpisodeUrls($row));
            }
            if (in_array($type, ['all', 'masala'], true) && Schema::hasTable('creator_contents')) {
                foreach (DB::table('creator_contents')->get() as $row) $urlsToSync = array_merge($urlsToSync, $collectMasalaUrls($row));
            }
            if (in_array($type, ['all', 'ads', 'ad'], true) && Schema::hasTable('creatives')) {
                $adsToSync = Creative::all()->all();
            }
        }

        if (empty($urlsToSync) && empty($adsToSync)) {
            $this->error('No matching downloadable media URL found for that item.');
            return Command::FAILURE;
        }

        // Prefer durable Laravel Queue + ResumableMediaDownloader jobs whenever media_sync_tasks table exists
        if (Schema::hasTable('media_sync_tasks')) {
            $syncCmd = new SyncFromCloudCommand();
            $settings = Schema::hasTable('settings') ? DB::table('settings')->first() : null;
            $bucket = $settings->aws_bucket ?? env('AWS_BUCKET', 'niox-main-bucket');
            $queued = 0;

            foreach ($urlsToSync as $u) {
                $rel = $syncCmd->extractRelativePath((string) $u, $bucket);
                if (!$rel) continue;
                $task = MediaSyncTask::updateOrCreate(
                    ['relative_path' => $rel, 'entity_type' => $type],
                    [
                        'category' => in_array($type, ['movie', 'movies'], true) ? 'movies' : (in_array($type, ['episode', 'series'], true) ? 'series' : 'masala'),
                        'entity_id' => $id ?: null,
                        'title' => basename($rel),
                        'source_url' => (string) $u,
                        'status' => 'pending',
                        'priority' => 15,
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

            foreach ($adsToSync as $cr) {
                $task = MediaSyncTask::updateOrCreate(
                    ['relative_path' => 'ads/ad_' . $cr->id, 'entity_type' => 'ad'],
                    [
                        'category' => 'ads',
                        'entity_id' => (int) $cr->id,
                        'title' => "Ad Creative #{$cr->id}",
                        'source_url' => (string) $cr->file_url,
                        'status' => 'pending',
                        'priority' => 10,
                        'attempts' => 0,
                        'bytes_downloaded' => 0,
                        'total_bytes' => 0,
                        'speed_bps' => 0,
                        'progress_pct' => 0,
                        'last_error' => null,
                    ]
                );
                SyncMediaFileJob::dispatch($task->id);
                $queued++;
            }

            if ($queued > 0) {
                $syncCmd->ensureMediaWorkerRunning();
            }

            $this->info("Sync Summary: Queued={$queued} job(s) on media-sync worker | Downloaded=0 (0 B) | Cached=0 | Missing=0 | Failed=0");
            return Command::SUCCESS;
        }

        $stats = ['downloaded' => 0, 'cached' => 0, 'missing' => 0, 'failed' => 0, 'bytes' => 0];
        if (!empty($urlsToSync)) {
            $syncCmd = new SyncFromCloudCommand();
            $syncCmd->setOutput($this->output);
            $stats = $syncCmd->resolveSettingsAndUrlsSync($urlsToSync, 6);
        }

        if (!empty($adsToSync)) {
            /** @var MediaDownloadService $dlSvc */
            $dlSvc = app(MediaDownloadService::class);
            $localDisk = Storage::disk('local');
            foreach ($adsToSync as $idx => $cr) {
                if (!$cr->local_path || !$localDisk->exists($cr->local_path)) {
                    $cr->is_downloaded = false;
                    $cr->downloaded_at = null;
                    $cr->save();
                }
                $this->line(sprintf('[%d/%d %d%%] Ad #%d (%s)', $idx + 1, count($adsToSync), (int) floor((($idx + 1) / count($adsToSync)) * 100), $cr->id, basename((string) $cr->file_url)));
                if ($dlSvc->download($cr)) {
                    $stats['downloaded']++;
                } else {
                    $stats['failed']++;
                }
            }
        }

        $this->info(sprintf(
            'Sync Summary: Downloaded=%d (%s) | Cached=%d | Missing=%d | Failed=%d',
            $stats['downloaded'],
            $this->formatBytes((int) $stats['bytes']),
            $stats['cached'],
            $stats['missing'],
            $stats['failed']
        ));

        return $stats['failed'] > 0 && $stats['downloaded'] === 0 && $stats['cached'] === 0
            ? Command::FAILURE
            : Command::SUCCESS;
    }

    protected function handleDeleteLocal(): int
    {
        $type = strtolower((string) $this->option('type'));
        $id = (int) $this->option('id');
        if ($id <= 0) {
            $this->line(json_encode(['ok' => false, 'error' => 'Invalid item ID.']));
            return Command::FAILURE;
        }

        $syncCmd = new SyncFromCloudCommand();
        $settings = Schema::hasTable('settings') ? DB::table('settings')->first() : null;
        $bucket = $settings->aws_bucket ?? env('AWS_BUCKET', 'niox-main-bucket');
        $publicDisk = Storage::disk('public');
        $freed = 0;

        $removePublicMedia = function (?string $url) use ($syncCmd, $bucket, $publicDisk, &$freed): void {
            if (!$url) return;
            $rel = $syncCmd->extractRelativePath($url, $bucket);
            if (!$rel || !$publicDisk->exists($rel)) return;
            $full = $publicDisk->path($rel);
            if (str_ends_with(strtolower($rel), '.m3u8')) {
                $dir = dirname($full);
                if (is_dir($dir)) {
                    foreach (scandir($dir) ?: [] as $entry) {
                        if ($entry === '.' || $entry === '..') continue;
                        $p = $dir . DIRECTORY_SEPARATOR . $entry;
                        if (is_file($p) && preg_match('/\.(m3u8|ts|m4s|key|mp4)$/i', $entry)) {
                            $freed += (int) filesize($p);
                            @unlink($p);
                        }
                    }
                }
            } elseif (is_file($full)) {
                $freed += (int) filesize($full);
                @unlink($full);
            }
        };

        if ($type === 'movie' || $type === 'movies') {
            $row = DB::table('movie_videos')->where('id', $id)->first();
            if ($row) {
                foreach (['video_url', 'video_url_480', 'video_url_720', 'video_url_1080', 'trailer_url', 'download_url'] as $f) {
                    $removePublicMedia($row->$f ?? null);
                }
            }
        } elseif ($type === 'episode' || $type === 'series') {
            $row = DB::table('episodes')->where('id', $id)->first();
            if ($row) {
                foreach (['video_url', 'video_url_480', 'video_url_720', 'video_url_1080', 'download_url'] as $f) {
                    $removePublicMedia($row->$f ?? null);
                }
            }
        } elseif ($type === 'masala') {
            $row = DB::table('creator_contents')->where('id', $id)->first();
            if ($row) {
                $removePublicMedia($row->video_url ?? null);
                $removePublicMedia($row->local_video_path ?? null);
                $removePublicMedia($row->trailer_url ?? null);
                if (Schema::hasColumn('creator_contents', 'local_video_path')) {
                    DB::table('creator_contents')->where('id', $id)->update(['local_video_path' => null]);
                }
            }
        } elseif ($type === 'ad' || $type === 'ads') {
            $cr = Creative::find($id);
            if ($cr) {
                $localDisk = Storage::disk('local');
                if ($cr->local_path && $localDisk->exists($cr->local_path)) {
                    $freed += (int) $localDisk->size($cr->local_path);
                    $localDisk->delete($cr->local_path);
                }
                if ($cr->local_path) {
                    $busMirror = '/opt/nioxon/media/hls/ads/' . basename($cr->local_path);
                    if (is_file($busMirror)) {
                        @unlink($busMirror);
                    }
                }
                $cr->update(['local_path' => null, 'is_downloaded' => false, 'downloaded_at' => null]);
            }
        } else {
            $this->line(json_encode(['ok' => false, 'error' => "Unknown type: {$type}"]));
            return Command::FAILURE;
        }

        if (function_exists('clear_api_cache')) {
            clear_api_cache();
        }

        $this->line(json_encode([
            'ok' => true,
            'freed_bytes' => $freed,
            'freed_human' => $this->formatBytes($freed),
            'message' => 'Deleted local file (' . $this->formatBytes($freed) . ' freed). Metadata preserved as Cloud Only.',
        ]));
        return Command::SUCCESS;
    }

    protected function handleQueueStatus(): int
    {
        if (!Schema::hasTable('media_sync_tasks')) {
            $this->line(json_encode([
                'ok' => true,
                'table_ready' => false,
                'counts' => ['pending' => 0, 'downloading' => 0, 'completed' => 0, 'failed' => 0, 'missing_404' => 0, 'paused' => 0],
                'active_jobs' => [],
                'recent_jobs' => [],
                'worker_active' => false,
            ]));
            return Command::SUCCESS;
        }

        $rows = DB::table('media_sync_tasks')
            ->select('status', DB::raw('COUNT(*) as cnt'), DB::raw('COALESCE(SUM(bytes_downloaded),0) as dl_sum'), DB::raw('COALESCE(SUM(total_bytes),0) as tot_sum'))
            ->groupBy('status')
            ->get();

        $counts = ['pending' => 0, 'downloading' => 0, 'completed' => 0, 'failed' => 0, 'missing_404' => 0, 'paused' => 0];
        $bytesDone = 0;
        $bytesTotal = 0;
        foreach ($rows as $r) {
            if (isset($counts[$r->status])) {
                $counts[$r->status] = (int) $r->cnt;
            }
            $bytesDone += (int) $r->dl_sum;
            $bytesTotal += (int) $r->tot_sum;
        }

        $active = MediaSyncTask::where('status', 'downloading')
            ->orderByDesc('updated_at')
            ->limit(8)
            ->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'title' => $t->title ?: basename($t->relative_path),
                'category' => $t->category,
                'progress_pct' => $t->progress_pct,
                'bytes_human' => $this->formatBytes((int) $t->bytes_downloaded),
                'total_human' => $t->total_bytes > 0 ? $this->formatBytes((int) $t->total_bytes) : '--',
                'speed_human' => $this->formatBytes((int) $t->speed_bps) . '/s',
            ])->values();

        $totalSpeed = (int) MediaSyncTask::where('status', 'downloading')->sum('speed_bps');

        $recent = MediaSyncTask::orderByDesc('updated_at')
            ->limit(18)
            ->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'title' => $t->title ?: basename($t->relative_path),
                'category' => $t->category,
                'status' => $t->status,
                'attempts' => $t->attempts,
                'progress_pct' => $t->progress_pct,
                'bytes_human' => $this->formatBytes((int) $t->bytes_downloaded),
                'last_error' => $t->last_error,
                'updated_at' => $t->updated_at ? $t->updated_at->diffForHumans() : '',
            ])->values();

        $workerPid = trim((string) @shell_exec('pgrep -f "queue=media-sync" 2>/dev/null'));

        $this->line(json_encode([
            'ok' => true,
            'table_ready' => true,
            'worker_active' => $workerPid !== '',
            'counts' => $counts,
            'total_speed_bps' => $totalSpeed,
            'total_speed_human' => $this->formatBytes($totalSpeed) . '/s',
            'bytes_downloaded_human' => $this->formatBytes($bytesDone),
            'bytes_total_human' => $this->formatBytes($bytesTotal),
            'active_jobs' => $active,
            'recent_jobs' => $recent,
        ]));
        return Command::SUCCESS;
    }

    protected function handleRetryFailed(): int
    {
        if (!Schema::hasTable('media_sync_tasks')) {
            $this->line(json_encode(['ok' => false, 'error' => 'Run migrations first (media_sync_tasks missing).']));
            return Command::FAILURE;
        }
        $tasks = MediaSyncTask::whereIn('status', ['failed', 'paused', 'missing_404'])->get();
        foreach ($tasks as $t) {
            $t->update([
                'status' => 'pending',
                'attempts' => 0,
                'speed_bps' => 0,
                'last_error' => null,
            ]);
            SyncMediaFileJob::dispatch($t->id);
        }
        if ($tasks->count() > 0) {
            (new SyncFromCloudCommand())->ensureMediaWorkerRunning();
        }
        $this->line(json_encode(['ok' => true, 'requeued' => $tasks->count(), 'message' => "Re-queued {$tasks->count()} media jobs onto media-sync worker."]));
        return Command::SUCCESS;
    }

    protected function handlePauseQueue(): int
    {
        if (!Schema::hasTable('media_sync_tasks')) {
            $this->line(json_encode(['ok' => true, 'paused' => 0, 'message' => 'Nothing queued.']));
            return Command::SUCCESS;
        }
        $affected = MediaSyncTask::whereIn('status', ['pending', 'downloading'])->update([
            'status' => 'paused',
            'speed_bps' => 0,
        ]);
        $this->line(json_encode([
            'ok' => true,
            'paused' => $affected,
            'message' => "Paused {$affected} job(s). Partial .part downloads are kept safe on disk for instant resume.",
        ]));
        return Command::SUCCESS;
    }

    protected function hlsDirectorySizeBytes(string $dir, string $fallbackFile): int
    {
        if (!is_dir($dir)) {
            return is_file($fallbackFile) ? (int) filesize($fallbackFile) : 0;
        }
        $total = 0;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $p = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_file($p) && preg_match('/\.(m3u8|ts|m4s|key)$/i', $entry)) {
                $total += (int) filesize($p);
            }
        }
        return $total ?: (is_file($fallbackFile) ? (int) filesize($fallbackFile) : 0);
    }

    protected function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) return $bytes . ' B';
        if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
        if ($bytes < 1073741824) return round($bytes / 1048576, 1) . ' MB';
        return round($bytes / 1073741824, 2) . ' GB';
    }
}
