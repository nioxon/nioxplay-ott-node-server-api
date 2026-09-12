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
        $deviceId = config('nioxads.device_id');
        
        $this->line("Cloud API URL:  " . ($apiUrl ?: 'Not Set (Fallback to test mode)'));
        $this->line("Local Device ID: " . ($deviceId ?: 'Not Set'));

        $this->warn('Executing synchronization handler...');
        $result = $syncService->sync();

        if ($result) {
            $this->info('Synchronization completed successfully!');
        } else {
            $this->error('Synchronization skipped or failed. Check storage/logs/laravel.log for details.');
        }

        $this->info('====================================================');
        return Command::SUCCESS;
    }
}
