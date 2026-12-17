<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class NetworkService
{
    public function isOnline(): bool
    {
        $probes = array_filter([
            config('nioxads.api_url') ? rtrim((string) config('nioxads.api_url'), '/') . '/api/v1/health' : null,
            config('services.cloud_sync.server_url') ? rtrim((string) config('services.cloud_sync.server_url'), '/') . '/api/v1/health' : null,
            'https://1.1.1.1/cdn-cgi/trace',
        ]);

        foreach ($probes as $url) {
            try {
                $response = Http::withoutVerifying()->timeout(3)->get($url);
                if ($response->successful()) {
                    return true;
                }
            } catch (\Throwable $e) {
                // Try next probe
            }
        }

        return false;
    }
}
