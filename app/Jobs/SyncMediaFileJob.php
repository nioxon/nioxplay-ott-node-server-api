<?php

namespace App\Jobs;

use App\Models\MediaSyncTask;
use App\Services\ResumableMediaDownloader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncMediaFileJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public int $timeout = 3600;
    public bool $failOnTimeout = false;
    public array $backoff = [15, 60, 180, 600];

    public function __construct(public int $taskId)
    {
        $conn = config('queue.default') === 'redis' ? 'redis-media' : 'database-media';
        $this->onConnection($conn);
        $this->onQueue('media-sync');
    }

    public function handle(ResumableMediaDownloader $downloader): void
    {
        $task = MediaSyncTask::find($this->taskId);
        if (!$task || $task->status === 'completed' || $task->status === 'paused') {
            return;
        }

        $ok = $downloader->processTask($task);
        if (!$ok) {
            $task->refresh();
            if ($task->status !== 'paused' && $task->status !== 'missing_404') {
                throw new \RuntimeException($task->last_error ?: 'Resumable download failed — scheduled for retry');
            }
        }
    }

    public function failed(\Throwable $e): void
    {
        $task = MediaSyncTask::find($this->taskId);
        if ($task && $task->status !== 'completed' && $task->status !== 'paused') {
            $task->update([
                'status' => 'failed',
                'speed_bps' => 0,
                'last_error' => mb_substr($e->getMessage(), 0, 500),
            ]);
        }
        Log::warning("[SyncMediaFileJob] Task #{$this->taskId} exhausted retries: " . $e->getMessage());
    }
}
