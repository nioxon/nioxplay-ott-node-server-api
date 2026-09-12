<?php
namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use App\Models\Creative;


class MediaDownloadService
{
    // 🔥 MAIN ENTRY
    public function syncMedia(array $activeCreativeIds)
    {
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
            return false; // 🚫 no internet → skip
        }
        try {

            // ✅ Skip if already downloaded & not updated
            if (
                $creative->is_downloaded &&
                $creative->downloaded_at &&
                $creative->updated_at <= $creative->downloaded_at
            ) {
                \Log::info("[MediaDownloadService] Creative ID: {$creative->id} already up-to-date.");
                return true;
            }

            \Log::info("[MediaDownloadService] Starting download for Creative ID: {$creative->id} from {$creative->file_url}");

            // 🛡️ Added withoutVerifying() to prevent cURL SSL Error 60 on local .test domains
            $response = Http::withoutVerifying()->timeout(60)->get($creative->file_url);

            if (!$response->successful()) {
                \Log::error("[MediaDownloadService] Download failed for Creative ID: {$creative->id}. HTTP Status: " . $response->status());
                return false;
            }

            $cleanUrl = strtok($creative->file_url, '?');
            $extension = pathinfo($cleanUrl, PATHINFO_EXTENSION);
            $filename = 'ad_' . $creative->id . ($extension ? '.' . $extension : '.mp4');
            $path = 'ads/' . $filename;

            Storage::disk('local')->put($path, $response->body());

            $creative->update([
                'local_path' => $path,
                'is_downloaded' => true,
                'downloaded_at' => now()
            ]);

            \Log::info("[MediaDownloadService] Successfully downloaded and saved Creative ID: {$creative->id} to {$path}");
            return true;

        } catch (\Exception $e) {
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
        if (
            $creative->is_downloaded &&
            $creative->local_path &&
            Storage::disk('local')->exists($creative->local_path)
        ) {
            return url("/api/v1/device/play-ad/{$creative->id}");
        }

        return $creative->file_url;
    }
}
