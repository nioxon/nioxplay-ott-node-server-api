<?php

namespace App\Console\Commands;

use App\Services\HeartbeatService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

class EdgeProvisionCommand extends Command
{
    protected $signature = 'niox:provision {code : Activation Code (NX-XXXXXX)} {--cloud=https://master-api.nioxon.cloud : Cloud Master API URL} {--mac= : Optional device MAC address}';
    protected $description = 'Link this local bus edge server to Master Cloud using an employee activation key and verify heartbeat';

    public function handle(): int
    {
        $code = strtoupper(trim((string) $this->argument('code')));
        $cloudUrl = rtrim((string) $this->option('cloud'), '/');

        if (!preg_match('/^https?:\/\/[a-zA-Z0-9.-]+(:\d+)?$/', $cloudUrl)) {
            $this->error('Invalid --cloud URL format.');
            return Command::FAILURE;
        }

        $payload = [
            'activation_code' => $code,
            'node_ip' => env('EDGE_LAN_IP', '192.168.1.2'),
        ];
        if ($this->option('mac')) {
            $payload['mac_address'] = trim((string) $this->option('mac'));
        }

        $this->info("Provisioning edge server against {$cloudUrl} with key {$code}...");

        try {
            $response = Http::timeout(20)->asJson()->post($cloudUrl . '/api/v1/device/provision', $payload);
        } catch (\Throwable $e) {
            $this->error('Network error contacting Master Cloud: ' . $e->getMessage());
            return Command::FAILURE;
        }

        if (!$response->successful()) {
            $this->error('Provisioning failed (HTTP ' . $response->status() . '): ' . ($response->json('message') ?? $response->body()));
            return Command::FAILURE;
        }

        $data = $response->json('data', $response->json());
        $deviceUid = $data['device_uid'] ?? $data['device_id'] ?? null;
        $deviceSecret = $data['device_secret'] ?? null;

        if (empty($deviceUid) || empty($deviceSecret)) {
            $this->error('Master Cloud response did not include device credentials.');
            return Command::FAILURE;
        }

        $updates = [
            'IS_BUS_SERVER' => 'true',
            'EDGE_LAN_IP' => $data['edge_ip'] ?? '192.168.1.2',
            'NIOXADS_API_URL' => $cloudUrl,
            'NIOX_MASTER_API_URL' => $cloudUrl . '/api/v1/ads/track',
            'NIOXADS_DEVICE_ID' => $deviceUid,
            'NIOXADS_API_TOKEN' => $deviceSecret,
            'NIOXADS_DEVICE_TOKEN' => $deviceSecret,
        ];

        if (!empty($data['bus_id'])) {
            $updates['BUS_ID'] = (string) $data['bus_id'];
        }
        if (!empty($data['ott_cloud_url'])) {
            $updates['CLOUD_SERVER_URL'] = $data['ott_cloud_url'];
        }
        if (!empty($data['ott_cloud_sync_token'])) {
            $updates['CLOUD_SYNC_TOKEN'] = $data['ott_cloud_sync_token'];
        }

        $this->writeEnvValues($updates);

        config([
            'nioxads.api_url' => $cloudUrl,
            'nioxads.device_id' => $deviceUid,
            'nioxads.api_token' => $deviceSecret,
        ]);

        $this->info("Saved credentials for Device UID: {$deviceUid}");
        Artisan::call('config:clear');

        $ok = app(HeartbeatService::class)->ping();
        if ($ok) {
            $this->info('✅ Verification heartbeat succeeded! Bus node is now LIVE on Admin Console.');
            return Command::SUCCESS;
        }

        $this->warn('Provisioned, but verification heartbeat did not succeed yet.');
        return Command::SUCCESS;
    }

    protected function writeEnvValues(array $pairs): void
    {
        $envPath = base_path('.env');
        $content = file_exists($envPath) ? file_get_contents($envPath) : '';

        foreach ($pairs as $key => $val) {
            $safeVal = str_replace(["\r", "\n"], '', (string) $val);
            $line = "{$key}={$safeVal}";
            if (preg_match("/^{$key}=.*/m", $content)) {
                $content = preg_replace("/^{$key}=.*/m", $line, $content);
            } else {
                $content = rtrim($content) . "\n{$line}\n";
            }
        }

        file_put_contents($envPath, $content);
    }
}
