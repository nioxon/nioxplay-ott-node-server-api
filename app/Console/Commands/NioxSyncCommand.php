<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\SyncService;

class NioxSyncCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'niox:sync';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Trigger the NIOX Ads campaign offline-online sync loop manually for testing.';

    /**
     * Execute the console command.
     */
    public function handle(SyncService $syncService)
    {
        $this->info('====================================================');
        $this->info('Starting NIOX Campaign Sync Test...');
        $this->info('====================================================');

        $this->warn('Checking server connection and keys...');
        $apiUrl = config('nioxads.api_url');
        if (empty($apiUrl) || str_contains((string) $apiUrl, '.test')) {
            $apiUrl = 'https://master-api.nioxon.cloud';
        }
        $deviceId = config('nioxads.device_id');

        $this->line("Cloud API URL:  " . $apiUrl);
        $this->line("Local Device ID: " . ($deviceId ?: 'Not Set (run: sudo nioxon link-bus <KEY>)'));

        $this->warn('Executing synchronization handler...');
        $result = $syncService->sync();

        if ($result) {
            $s = $syncService->summary;
            $this->info(sprintf(
                'Sync Summary: Campaigns=%d | Creatives=%d | Downloaded=%d | Cached=%d | Failed=%d',
                $s['campaigns'] ?? 0,
                $s['creatives'] ?? 0,
                $s['downloaded'] ?? 0,
                $s['cached'] ?? 0,
                $s['failed'] ?? 0
            ));
            if (!empty($s['download_error'])) {
                $this->warn('Creative warning: ' . $s['download_error']);
            }
            $this->info('Synchronization completed successfully!');
            $this->info('====================================================');
            return Command::SUCCESS;
        }

        $this->error('Synchronization failed: ' . ($syncService->lastError ?: 'Check storage/logs/laravel.log for details.'));
        $this->info('====================================================');
        return Command::FAILURE;
    }
}
