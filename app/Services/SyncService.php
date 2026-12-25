<?php
namespace App\Services;

use Illuminate\Support\Facades\Http;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\AdLog;

class SyncService
{
    protected $apiUrl;
    protected $deviceId;
    protected $apiToken;
    public ?string $lastError = null;
    public array $summary = [];

    public function __construct()
    {
        $configuredUrl = (string) config('nioxads.api_url');
        $this->apiUrl = ($configuredUrl !== '' && !str_contains($configuredUrl, '.test'))
            ? rtrim($configuredUrl, '/')
            : 'https://master-api.nioxon.cloud';
        $this->deviceId = config('nioxads.device_id');
        $this->apiToken = config('nioxads.api_token');
    }

    public function sync()
    {
        $this->lastError = null;
        $this->summary = [];

        if (!app(NetworkService::class)->isOnline()) {
            $this->lastError = 'Server detected as OFFLINE — skipping Ads sync.';
            \Log::warning('[SyncService] Device is detected as OFFLINE. Skipping sync.');
            return false; // 🚫 no internet → skip
        }

        if (empty($this->deviceId) || empty($this->apiToken)) {
            return $this->syncFromCloudCatalogFallback();
        }

        try {
            $lastSyncRaw = setting('last_sync') ?? now()->subDays(1);
            
            // 🛡️ Sanitize lastSync to guarantee string payload
            if (is_array($lastSyncRaw) || is_object($lastSyncRaw)) {
                $lastSync = method_exists($lastSyncRaw, 'toDateTimeString') ? $lastSyncRaw->toDateTimeString() : json_encode($lastSyncRaw);
            } else {
                $lastSync = (string) $lastSyncRaw;
            }

            \Log::info('[SyncService] Starting sync...', ['device_id' => $this->deviceId, 'api_url' => $this->apiUrl, 'last_sync' => $lastSync]);

            // 🔥 Get unsynced local logs to push to the global server
            $unsyncedLogs = AdLog::where('is_synced', false)->get();

            // ⬆️ 1. PUSH OFFLINE LOGS FIRST
            if ($unsyncedLogs->count() > 0) {
                \Log::info('[SyncService] Pushing ' . $unsyncedLogs->count() . ' offline logs to Cloud...');
                
                $batchUuid = \Illuminate\Support\Str::uuid()->toString();
                $logsPayload = $unsyncedLogs->map(function ($log) {
                    $campaign = Campaign::find($log->campaign_id);
                    return [
                        'event_uuid' => \Illuminate\Support\Str::uuid()->toString(),
                        'event_type' => $log->event,
                        'occurred_at' => $log->played_at ? $log->played_at->toIso8601String() : now()->toIso8601String(),
                        'campaign_id' => $log->campaign_id,
                        'campaign_name' => $campaign ? $campaign->name : null,
                        'title' => $campaign ? $campaign->name : null,
                        'creative_id' => $log->creative_id,
                        'placement_type' => $log->placement_type ?: 'video_player',
                        'delivery_channel' => 'bus_transit',
                        'session_id' => $log->session_id,
                        'pod_index' => $log->pod_index ?? 1,
                        'total_pod_ads' => $log->total_pod_ads ?? 1,
                        'content_id' => $log->content_id,
                        'content_type' => $log->content_type,
                        'content_title' => $log->content_title,
                        'bus_id' => $log->bus_id,
                        'user_id' => $log->user_id,
                        'mobile' => $log->user_phone ?: $log->mobile,
                        'seat_number' => $log->seat_number,
                        'watch_duration' => $log->watch_duration,
                        'completed' => $log->completed,
                        'payload' => [
                            'placement_type' => $log->placement_type ?: 'video_player',
                            'delivery_channel' => 'bus_transit',
                            'session_id' => $log->session_id,
                            'pod_index' => $log->pod_index ?? 1,
                            'total_pod_ads' => $log->total_pod_ads ?? 1,
                            'content_id' => $log->content_id,
                            'content_type' => $log->content_type,
                            'content_title' => $log->content_title,
                            'ip_address' => $log->ip_address,
                            'mobile' => $log->user_phone ?: $log->mobile,
                            'user_id' => $log->user_id,
                            'seat_number' => $log->seat_number,
                            'device_model' => $log->device_model,
                            'watch_duration' => $log->watch_duration,
                            'completed' => $log->completed,
                        ]
                    ];
                })->toArray();

                $logResponse = Http::withoutVerifying()->asJson()
                    ->timeout(30)
                    ->withHeaders([
                        'X-Device-UID' => $this->deviceId,
                        'X-Device-Secret' => $this->apiToken,
                    ])->post($this->apiUrl.'/api/v1/device/sync', [
                        'device_id' => $this->deviceId,
                        'device_uid' => $this->deviceId,
                        'api_token' => $this->apiToken,
                        'device_secret' => $this->apiToken,
                        'batch_uuid' => $batchUuid,
                        'sent_at' => now()->toIso8601String(),
                        'logs'      => $logsPayload,
                        'events'    => $logsPayload
                    ]);

                if ($logResponse->successful()) {
                    AdLog::whereIn('id', $unsyncedLogs->pluck('id'))->update(['is_synced' => true]);
                    \Log::info('[SyncService] Push logs response successful.', ['status' => $logResponse->status(), 'response' => $logResponse->json()]);
                } elseif ($logResponse->status() === 404 || strpos($logResponse->body(), 'Invalid device') !== false) {
                    \Log::warning('[SyncService] Push skipped. Invalid device or not found on Master Server.', ['device_id' => $this->deviceId, 'response' => $logResponse->json()]);
                } else {
                    \Log::error('[SyncService] Failed to push logs.', ['status' => $logResponse->status(), 'response' => $logResponse->body()]);
                }
            }

            // ⬇️ 2. DOWNLOAD CAMPAIGNS AND CREATIVES
            $response = Http::withoutVerifying()->asJson()
                ->timeout(30)
                ->withHeaders([
                    'X-Device-UID' => $this->deviceId,
                    'X-Device-Secret' => $this->apiToken,
                ])->post($this->apiUrl.'/api/v1/device/pull', [
                    'device_id' => $this->deviceId,
                    'device_uid' => $this->deviceId, 
                    'api_token' => $this->apiToken,
                    'device_secret' => $this->apiToken,
                    'last_sync' => $lastSync
                ]);

            if ($response->status() === 404) {
                $this->lastError = "Device '{$this->deviceId}' not found on Master Server ({$this->apiUrl}) — re-run: sudo nioxon link-bus <CODE>";
                \Log::warning('[SyncService] Pull skipped. Device not found on Master Server.', ['device_id' => $this->deviceId]);
                return false;
            } elseif (!$response->successful()) {
                $this->lastError = "Master Server HTTP {$response->status()}: " . mb_substr($response->body(), 0, 200);
                \Log::error('[SyncService] Master Server API Failed', ['status' => $response->status(), 'response' => $response->body()]);
                return false;
            }
            \Log::info('[SyncService] Pull data response successful.', ['status' => $response->status(), 'response' => $response->json()]);

            $responseData = $response->json();
            $data = $responseData['data'] ?? [];
            return $this->persistPulledPayload($data, $responseData);
        } catch (\Exception $e) {
            $this->lastError = $e->getMessage();
            \Log::error('[SyncService] Exception occurred: ' . $e->getMessage() . ' at line ' . $e->getLine());
            return false;
        }
    }

    protected function persistPulledPayload(array $data, array $responseData = []): bool
    {
        $campaigns = $data['campaigns'] ?? [];
        $creatives = [];

        $serverTimeRaw = $data['server_time'] ?? now();
        if (is_array($serverTimeRaw) || is_object($serverTimeRaw)) {
            $serverTime = method_exists($serverTimeRaw, 'toDateTimeString') ? $serverTimeRaw->toDateTimeString() : json_encode($serverTimeRaw);
        } else {
            $serverTime = (string) $serverTimeRaw;
        }

        $validCampaignColumns = array_flip(\Illuminate\Support\Facades\Schema::getColumnListing('campaigns'));
        $validCreativeColumns = array_flip(\Illuminate\Support\Facades\Schema::getColumnListing('creatives'));

        foreach ($campaigns as $c) {
            $c = (array) $c;
            if (isset($c['creatives']) && is_array($c['creatives'])) {
                foreach ($c['creatives'] as $cr) {
                    $cr = (array) $cr;
                    $cr['campaign_id'] = $c['id'];
                    $creatives[] = $cr;
                }
            }

            if (isset($c['type'])) {
                $c['format'] = in_array($c['type'], ['banner', 'image']) ? 'banner' : 'video';
            }
            if (isset($c['start_at']) && !isset($c['start_date'])) {
                $c['start_date'] = date('Y-m-d', strtotime($c['start_at']));
            }
            if (isset($c['end_at']) && !isset($c['end_date'])) {
                $c['end_date'] = date('Y-m-d', strtotime($c['end_at']));
            }
            if (!isset($c['ad_type'])) {
                $c['ad_type'] = 'digital';
            }
            if (!isset($c['category'])) {
                $c['category'] = 'Other';
            }
            if (!isset($c['status']) || in_array(strtolower((string) $c['status']), ['active', 'approved'], true)) {
                $c['status'] = 'active';
            }
            if (!isset($c['is_deleted'])) {
                $c['is_deleted'] = 0;
            }

            unset($c['creatives'], $c['type']);
            $c = array_intersect_key($c, $validCampaignColumns);

            foreach ($c as $key => $val) {
                if (is_array($val) || is_object($val)) {
                    $c[$key] = json_encode($val);
                }
            }
            if (isset($c['id'])) {
                Campaign::updateOrCreate(['id' => $c['id']], $c);
            }
        }

        if (!empty($data['creatives']) && is_array($data['creatives'])) {
            foreach ($data['creatives'] as $cr) {
                $creatives[] = (array) $cr;
            }
        }

        foreach ($creatives as $cr) {
            $cr = (array) $cr;
            if (isset($cr['url'])) {
                $cr['file_url'] = $cr['url'];
            }
            unset($cr['local_path'], $cr['is_downloaded'], $cr['downloaded_at']);
            $cr = array_intersect_key($cr, $validCreativeColumns);

            foreach ($cr as $key => $val) {
                if (is_array($val) || is_object($val)) {
                    $cr[$key] = json_encode($val);
                }
            }
            if (isset($cr['id'])) {
                Creative::updateOrCreate(['id' => $cr['id']], $cr);
            }
        }

        $contents = $data['contents'] ?? $responseData['contents'] ?? [];
        if (!empty($contents) && is_array($contents)) {
            $validContentColumns = array_flip(\Illuminate\Support\Facades\Schema::getColumnListing('creator_contents'));
            foreach ($contents as $cnt) {
                $cnt = (array) $cnt;
                unset($cnt['creator']);
                $cnt = array_intersect_key($cnt, $validContentColumns);
                foreach ($cnt as $key => $val) {
                    if (is_array($val) || is_object($val)) {
                        $cnt[$key] = json_encode($val);
                    }
                }
                if (isset($cnt['id'])) {
                    \App\Models\CreatorContent::updateOrCreate(['id' => $cnt['id']], $cnt);
                }
            }
            \Log::info('[SyncService] Successfully synced ' . count($contents) . ' creator content items.');
        }

        $adSettings = $data['ad_settings'] ?? $responseData['ad_settings'] ?? null;
        if (!empty($adSettings) && (is_array($adSettings) || is_object($adSettings))) {
            $adSettingsArray = (array) $adSettings;
            if (isset($adSettingsArray[0]) && (is_array($adSettingsArray[0]) || is_object($adSettingsArray[0]))) {
                foreach ($adSettingsArray as $row) {
                    $r = (array) $row;
                    if (!empty($r['key'])) {
                        \Illuminate\Support\Facades\DB::table('ad_settings')->updateOrInsert(
                            ['key' => $r['key']],
                            ['value' => $r['value'] ?? null, 'updated_at' => now(), 'created_at' => now()]
                        );
                    }
                }
            } else {
                \Illuminate\Support\Facades\DB::table('ad_settings')->updateOrInsert(
                    ['key' => 'global_ad_config'],
                    ['value' => json_encode($adSettingsArray), 'updated_at' => now(), 'created_at' => now()]
                );
                $isGlobalEnabled = !empty($adSettingsArray['ads_global_enabled']);
                \Illuminate\Support\Facades\DB::table('ad_settings')->updateOrInsert(
                    ['key' => 'ad_on_off'],
                    ['value' => $isGlobalEnabled ? 'on' : 'off', 'updated_at' => now(), 'created_at' => now()]
                );
                foreach ($adSettingsArray as $k => $v) {
                    $val = is_bool($v) ? ($v ? '1' : '0') : (is_array($v) ? json_encode($v) : (string) $v);
                    \Illuminate\Support\Facades\DB::table('ad_settings')->updateOrInsert(
                        ['key' => $k],
                        ['value' => $val, 'updated_at' => now(), 'created_at' => now()]
                    );
                }
            }
            \Log::info('[SyncService] Successfully synced global ad settings into edge node.');
        }

        try {
            setting('last_sync', $serverTime);
        } catch (\Throwable $t) {
            \Log::warning('[SyncService] Failed to save last_sync setting.', ['error' => $t->getMessage()]);
        }

        $activeIds = collect($creatives)->pluck('id')->filter()->values()->all();

        /** @var MediaDownloadService $dlSvc */
        $dlSvc = app(MediaDownloadService::class);
        $dlSvc->syncMedia($activeIds);

        $this->summary = [
            'campaigns' => count($campaigns),
            'creatives' => count($activeIds),
            'downloaded' => $dlSvc->stats['downloaded'] ?? 0,
            'cached' => $dlSvc->stats['cached'] ?? 0,
            'failed' => $dlSvc->stats['failed'] ?? 0,
            'download_error' => $dlSvc->lastError,
        ];

        \Log::info('[SyncService] Sync completed.', $this->summary);
        return true;
    }

    /**
     * Fallback ads sync for Unlinked Golden Master servers (Master API first, then Cloud OTT export).
     */
    protected function syncFromCloudCatalogFallback(): bool
    {
        $cloudUrl = rtrim((string) (config('services.cloud_sync.server_url') ?: env('CLOUD_SERVER_URL', 'https://nioxplay.nioxon.cloud')), '/');
        $cloudToken = (string) (config('services.cloud_sync.token') ?: env('CLOUD_SYNC_TOKEN', ''));
        if ($cloudToken === '') {
            $this->lastError = 'Device not linked and CLOUD_SYNC_TOKEN is missing.';
            return false;
        }

        // 1. Direct export from Master Core API (nioxapi)
        try {
            $masterRes = Http::withoutVerifying()->timeout(30)->withToken($cloudToken)->get($this->apiUrl . '/api/v1/node/ads-export');
            if ($masterRes->successful() && !empty($masterRes->json('status'))) {
                $mData = $masterRes->json('data') ?? [];
                if (!empty($mData['campaigns'])) {
                    return $this->persistPulledPayload($mData, $masterRes->json() ?? []);
                }
            }
        } catch (\Throwable $e) {
            \Log::info('[SyncService] Master ads-export fallback unavailable, trying Cloud OTT export: ' . $e->getMessage());
        }

        // 2. Fallback to Cloud OTT export (nioxplay.nioxon.cloud)
        if ($cloudUrl === '') {
            $this->lastError = 'CLOUD_SERVER_URL is not configured.';
            return false;
        }

        try {
            $res = Http::withoutVerifying()->timeout(30)->withToken($cloudToken)->get($cloudUrl . '/api/v1/sync/cloud-data');
            if (!$res->successful() || empty($res->json('status'))) {
                $this->lastError = 'Cloud ads export returned HTTP ' . $res->status();
                return false;
            }
            $data = $res->json('data') ?? [];
            return $this->persistPulledPayload($data, $res->json() ?? []);
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            \Log::error('[SyncService] Cloud fallback error: ' . $e->getMessage());
            return false;
        }
    }
}
