<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use App\Models\Creative;


class MediaDownloadService
{
    public ?string $lastError = null;
    public array $stats = ['downloaded' => 0, 'cached' => 0, 'failed' => 0];

    // 🔥 MAIN ENTRY
    public function syncMedia(array $activeCreativeIds)
    {
        $this->stats = ['downloaded' => 0, 'cached' => 0, 'failed' => 0];
        $this->lastError = null;
        $this->downloadPending();
        $this->cleanupUnused($activeCreativeIds);
    }

    // ==============================
    // 📥 DOWNLOAD LOGIC
    // ==============================
    public function downloadPending()
    {
        $creatives = Creative::all();

        foreach ($creatives as $creative) {
            $this->download($creative);
        }
    }

    public function download(Creative $creative)
    {
        if (!app(NetworkService::class)->isOnline()) {
            $this->lastError = 'Server detected as offline';
            return false; // 🚫 no internet → skip
        }
        try {
            $localDisk = Storage::disk('local');
            $cleanUrl = strtok((string) $creative->file_url, '?') ?: '';
            $extension = pathinfo($cleanUrl, PATHINFO_EXTENSION);
            $filename = 'ad_' . $creative->id . ($extension ? '.' . $extension : '.mp4');
            $path = 'ads/' . $filename;

            // Verify actual disk file existence (do not trust stale DB flags alone)
            $diskHasFile = $creative->local_path
                && $localDisk->exists($creative->local_path)
                && $localDisk->size($creative->local_path) > 0;

            if (
                $diskHasFile &&
                $creative->is_downloaded &&
                $creative->downloaded_at &&
                $creative->updated_at <= $creative->downloaded_at
            ) {
                $this->stats['cached']++;
                \Log::info("[MediaDownloadService] Creative ID: {$creative->id} already up-to-date.");
                return true;
            }

            if (empty($creative->file_url)) {
                $this->stats['failed']++;
                $this->lastError = "Creative #{$creative->id} has empty file_url";
                return false;
            }

            \Log::info("[MediaDownloadService] Starting resumable download for Creative ID: {$creative->id} from {$creative->file_url}");

            $fullDir = $localDisk->path('ads');
            if (!file_exists($fullDir)) {
                @mkdir($fullDir, 0775, true);
            }
            $targetPath = $localDisk->path($path);

            /** @var ResumableMediaDownloader $downloader */
            $downloader = app(ResumableMediaDownloader::class);
            $settings = Schema::hasTable('settings') ? DB::table('settings')->first() : null;
            $downloader->configureS3FromSettings($settings);
            $bucket = $settings->aws_bucket ?? env('AWS_BUCKET', 'niox-main-bucket');

            $rawUrl = trim((string) $creative->file_url);
            $rel = $downloader->extractRelativePath($rawUrl, $bucket) ?: ltrim($rawUrl, '/');
            $res = $downloader->downloadWithFallbacks($rawUrl, $rel, $targetPath, $settings);

            if (!$res['ok']) {
                $this->stats['failed']++;
                $this->lastError = "Creative #{$creative->id}: " . ($res['error'] ?? 'Download failed');
                \Log::error("[MediaDownloadService] Download failed for Creative ID: {$creative->id} — {$this->lastError}");
                return false;
            }

            // Also mirror to /opt/nioxon/media/hls/ads if in-bus local CDN directory exists
            $busCdnDir = '/opt/nioxon/media/hls/ads';
            if (is_dir('/opt/nioxon/media/hls') && !is_dir($busCdnDir)) {
                @mkdir($busCdnDir, 0775, true);
            }
            if (is_dir($busCdnDir) && is_writable($busCdnDir)) {
                @copy($targetPath, $busCdnDir . '/' . $filename);
            }

            $creative->update([
                'local_path' => $path,
                'is_downloaded' => true,
                'downloaded_at' => now()
            ]);

            $this->stats['downloaded']++;
            \Log::info("[MediaDownloadService] Successfully downloaded and saved Creative ID: {$creative->id} to {$path} (" . round(filesize($targetPath) / 1024 / 1024, 2) . " MB)");
            return true;

        } catch (\Exception $e) {
            $this->stats['failed']++;
            $this->lastError = $e->getMessage();
            \Log::error("[MediaDownloadService] Exception while downloading Creative ID: {$creative->id} - " . $e->getMessage());
            return false;
        }
    }

    // ==============================
    // 🧹 CLEANUP LOGIC
    // ==============================
    public function cleanupUnused(array $activeIds)
    {
        $creatives = Creative::whereNotIn('id', $activeIds)->get();

        foreach ($creatives as $creative) {

            // 🔐 Skip recently played creatives
            if ($creative->last_played_at && now()->diffInHours($creative->last_played_at) < 12) {
                continue;
            }

            // 🔐 Skip recently downloaded (grace period)
            if ($creative->downloaded_at && now()->diffInHours($creative->downloaded_at) < 24) {
                continue;
            }

            // ✅ Delete file safely
            if ($creative->local_path && Storage::disk('local')->exists($creative->local_path)) {
                Storage::disk('local')->delete($creative->local_path);
            }

            // ✅ Delete DB record
            $creative->delete();
        }
    }

    // ==============================
    // 🎬 FAILSAFE URL RESOLVER
    // ==============================
    public function getPlayableUrl(Creative $creative)
    {
        $ext = pathinfo((string) ($creative->local_path ?: strtok((string) $creative->file_url, '?') ?: 'ad.mp4'), PATHINFO_EXTENSION) ?: 'mp4';
        $filename = $creative->local_path ? basename($creative->local_path) : ('ad_' . $creative->id . '.' . $ext);

        // 1. Prefer direct Nginx static /hls/ads/ (supports HTTP byte-ranges + zero-PHP sendfile)
        if ($filename && is_file('/opt/nioxon/media/hls/ads/' . $filename) && filesize('/opt/nioxon/media/hls/ads/' . $filename) > 0) {
            return url('/hls/ads/' . $filename);
        }

        // 2. Fallback to Laravel Storage::disk('local') or /opt/nioxon/media/ served via /api/v1/device/play-ad/{id}
        if (
            ($creative->local_path && Storage::disk('local')->exists($creative->local_path)) ||
            ($creative->local_path && is_file('/opt/nioxon/media/' . ltrim($creative->local_path, '/')))
        ) {
            return url("/api/v1/device/play-ad/{$creative->id}");
        }

        // 3. Last resort: normalize raw file URL (resolves any local storage relative path or CDN URL)
        return function_exists('niox_media_url')
            ? niox_media_url($creative->file_url)
            : $creative->file_url;
    }
}
