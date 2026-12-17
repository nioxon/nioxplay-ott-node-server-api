<?php

namespace App\Console\Commands;

use App\Services\HeartbeatService;
use Illuminate\Console\Command;

class EdgeHeartbeatCommand extends Command
{
    protected $signature = 'niox:edge-heartbeat';
    protected $description = 'Send hardware telemetry heartbeat to nioxapi Master Cloud and process remote sync commands';

    public function handle(HeartbeatService $heartbeat): int
    {
        $ok = $heartbeat->ping();
        if ($ok) {
            $this->info('Heartbeat acknowledged by Master Cloud.');
            return Command::SUCCESS;
        }

        $this->warn('Heartbeat skipped or failed (offline or unprovisioned).');
        return Command::FAILURE;
    }
}
