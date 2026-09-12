<?php
namespace App\Services;

use Illuminate\Support\Facades\Http;

class HeartbeatService
{
    protected $apiUrl;
    protected $deviceId;
    protected $apiToken;

    public function __construct()
    {
        $this->apiUrl = config('nioxads.api_url');
        $this->deviceId = config('nioxads.device_id');
        $this->apiToken = config('nioxads.api_token');
    }

    public function ping()
    {
        if (!app(NetworkService::class)->isOnline()) {
            return false; // 🚫 No internet, device is naturally offline
        }

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'X-Device-UID' => $this->deviceId,
                    'X-Device-Secret' => $this->apiToken,
                ])->post($this->apiUrl.'/api/v1/device/heartbeat', [
                    'device_id' => $this->deviceId,
                    'device_uid' => $this->deviceId,
                    'api_token' => $this->apiToken,
                    'device_secret' => $this->apiToken,
                ]);

            if ($response->successful()) {
                return true;
            }

            \Log::warning('[HeartbeatService] Failed to send heartbeat.', ['status' => $response->status(), 'response' => $response->body()]);
            return false;

        } catch (\Exception $e) {
            \Log::error('[HeartbeatService] Exception occurred: ' . $e->getMessage());
            return false;
        }
    }
}