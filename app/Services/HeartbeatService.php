<?php

namespace App\Services;

use App\Models\AdLog;
use App\Models\Campaign;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class HeartbeatService
{
    protected $apiUrl;
    protected $deviceId;
    protected $apiToken;

    public function __construct()
    {
        $this->apiUrl = rtrim((string) config('nioxads.api_url', ''), '/');
        $this->deviceId = config('nioxads.device_id');
        $this->apiToken = config('nioxads.api_token');
    }

    public function ping(?string $ackSyncToken = null): bool
    {
        if (empty($this->apiUrl) || empty($this->deviceId) || empty($this->apiToken)) {
            return false;
        }

        if (!app(NetworkService::class)->isOnline()) {
            return false;
        }

        try {
            $telemetry = $this->collectTelemetry();
            $payload = array_merge([
                'device_id' => $this->deviceId,
                'device_uid' => $this->deviceId,
                'api_token' => $this->apiToken,
                'device_secret' => $this->apiToken,
            ], $telemetry);

            if ($ackSyncToken) {
                $payload['ack_sync_token'] = $ackSyncToken;
            }

            $startedAt = microtime(true);
            $response = Http::timeout(10)
                ->withHeaders([
                    'X-Device-UID' => $this->deviceId,
                    'X-Device-Secret' => $this->apiToken,
                ])
                ->post($this->apiUrl . '/api/v1/device/heartbeat', $payload);

            $rttMs = (int) round((microtime(true) - $startedAt) * 1000);

            if ($response->successful()) {
                try {
                    DB::table('settings')->updateOrInsert(
                        ['id' => 1],
                        ['updated_at' => now()]
                    );
                } catch (\Throwable $ignored) {
                }

                $commands = $response->json('data.commands', []);
                if (!empty($commands['sync_now']) && !empty($commands['sync_token']) && !$ackSyncToken) {
                    $this->executeRemoteSync((string) $commands['sync_token'], $rttMs);
                }

                return true;
            }

            \Log::warning('[HeartbeatService] Failed to send heartbeat.', [
                'status' => $response->status(),
                'response' => $response->body(),
            ]);
            return false;
        } catch (\Throwable $e) {
            \Log::error('[HeartbeatService] Exception occurred: ' . $e->getMessage());
            return false;
        }
    }

    protected function executeRemoteSync(string $syncToken, int $lastLatencyMs): void
    {
        try {
            app(SyncService::class)->sync();
        } catch (\Throwable $e) {
            \Log::warning('[HeartbeatService] Remote SyncService error: ' . $e->getMessage());
        }

        if (!empty(config('services.cloud_sync.server_url')) && !empty(config('services.cloud_sync.token'))) {
            try {
                Artisan::call('ott:sync-cloud');
            } catch (\Throwable $e) {
                \Log::warning('[HeartbeatService] Remote ott:sync-cloud error: ' . $e->getMessage());
            }
        }

        // Send confirmation heartbeat with ack_sync_token
        $this->ping($syncToken);
    }

    public function collectTelemetry(): array
    {
        $diskPath = is_dir('/opt/nioxon') ? '/opt/nioxon' : base_path();
        $freeBytes = @disk_free_space($diskPath);
        $totalBytes = @disk_total_space($diskPath);

        $diskFreeMb = $freeBytes !== false ? (int) round($freeBytes / 1048576) : null;
        $diskTotalMb = $totalBytes !== false ? (int) round($totalBytes / 1048576) : null;
        $storagePct = ($diskTotalMb && $diskFreeMb !== null && $diskTotalMb > 0)
            ? round((($diskTotalMb - $diskFreeMb) / $diskTotalMb) * 100, 1)
            : null;

        $cpuTemp = null;
        if (is_readable('/sys/class/thermal/thermal_zone0/temp')) {
            $rawTemp = trim((string) @file_get_contents('/sys/class/thermal/thermal_zone0/temp'));
            if (is_numeric($rawTemp)) {
                $cpuTemp = round(((float) $rawTemp) / 1000, 1);
            }
        }

        $catalogCount = 0;
        try {
            $catalogCount = (int) DB::table('movie_videos')->count()
                + (int) DB::table('series')->count();
        } catch (\Throwable $e) {
        }

        $unsyncedLogs = 0;
        try {
            $unsyncedLogs = (int) AdLog::where(function ($q) {
                $q->where('is_synced', false)->orWhereNull('is_synced');
            })->count();
        } catch (\Throwable $e) {
        }

        $activeAds = 0;
        try {
            $activeAds = (int) Campaign::where('status', 'active')->count();
        } catch (\Throwable $e) {
        }

        return array_filter([
            'app_version' => env('NIOX_EDGE_VERSION', 'NIOX-EDGE-v2.0'),
            'firmware_version' => env('NIOX_EDGE_VERSION', 'NIOX-EDGE-v2.0'),
            'node_ip' => env('EDGE_LAN_IP', '192.168.1.2'),
            'cpu_temp_c' => $cpuTemp,
            'disk_free_mb' => $diskFreeMb,
            'disk_total_mb' => $diskTotalMb,
            'storage_usage_percent' => $storagePct,
            'ott_catalog_count' => $catalogCount,
            'ott_catalog_version' => "{$catalogCount} titles local",
            'ad_manifest_version' => "{$activeAds} campaigns cached",
            'unsynced_logs_count' => $unsyncedLogs,
            'latency_ms' => 15,
        ], fn ($v) => $v !== null);
    }
}
