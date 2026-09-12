<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class SyncFromCloudCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ott:sync-cloud {--force : Force sync even if errors occur}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Synchronize content catalog database and media assets from cloud server to local server.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $serverUrl = config('services.cloud_sync.server_url');
        $token = config('services.cloud_sync.token');

        if (empty($serverUrl) || empty($token)) {
            $this->error('Error: Cloud Sync Server URL or Token is not configured in .env.');
            $this->comment('Please define CLOUD_SERVER_URL and CLOUD_SYNC_TOKEN in your local .env file.');
            return Command::FAILURE;
        }

        $this->info("====================================================");
        $this->info("Starting OTT Cloud-to-Local Catalog Sync...");
        $this->info("Cloud Endpoint: " . $serverUrl);
        $this->info("====================================================");

        // 1. Fetch JSON data export from cloud
        $this->comment("Fetching catalog database rows from Cloud server...");
        try {
            $response = Http::withoutVerifying()
                ->withToken($token)
                ->timeout(180)
                ->get(rtrim($serverUrl, '/') . '/api/v1/sync/cloud-data');

            if (!$response->successful()) {
                $this->error("Failed to connect to cloud server. HTTP Status: " . $response->status());
                $this->error($response->body());
                return Command::FAILURE;
            }

            $payload = $response->json();
            if (empty($payload['status']) || empty($payload['data'])) {
                $this->error("Invalid payload format received from cloud server.");
                return Command::FAILURE;
            }

            $data = $payload['data'];
        } catch (\Exception $e) {
            $this->error("HTTP request error: " . $e->getMessage());
            return Command::FAILURE;
        }

        $this->info("Successfully fetched data payload! Mirroring database tables...");

        // 2. Clear and update database tables in a transaction
        try {
            DB::transaction(function () use ($data) {
                foreach ($data as $table => $rows) {
                    $this->comment("Updating table: {$table} (" . count($rows) . " rows)...");
                    DB::table($table)->truncate();
                    foreach ($rows as $row) {
                        DB::table($table)->insert((array) $row);
                    }
                }
            });
        } catch (\Exception $e) {
            $this->error("Database write error during synchronization: " . $e->getMessage());
            if (!$this->option('force')) {
                return Command::FAILURE;
            }
        }

        $this->info("Database sync complete. Clearing platform settings caches...");
        \Illuminate\Support\Facades\Cache::forget('web_settings');
        \Illuminate\Support\Facades\Cache::forget('web_settings_storage');

        // 3. Temporarily load B2 S3 credentials to fetch files directly from the private bucket
        $settings = DB::table('settings')->first();
        if ($settings && $settings->storage_disk === 's3' && !empty($settings->aws_access_key_id)) {
            $this->comment("Configuring transient S3/B2 client for secure downloads...");
            config([
                'filesystems.disks.s3.key' => $settings->aws_access_key_id,
                'filesystems.disks.s3.secret' => $settings->aws_secret_access_key,
                'filesystems.disks.s3.region' => $settings->aws_default_region,
                'filesystems.disks.s3.bucket' => $settings->aws_bucket,
                'filesystems.disks.s3.endpoint' => $settings->aws_endpoint,
                'filesystems.disks.s3.use_path_style_endpoint' => (bool) $settings->aws_use_path_style_endpoint,
            ]);
        }

        // 4. Collect and download referenced media assets
        $this->comment("Scanning database tables to extract media URLs...");
        $mediaUrls = $this->collectMediaUrls();

        if (empty($mediaUrls)) {
            $this->info("No media files found to sync.");
            return Command::SUCCESS;
        }

        $this->info("Found " . count($mediaUrls) . " unique media files. Downloading assets to local disk...");

        $bar = $this->output->createProgressBar(count($mediaUrls));
        $bar->start();

        foreach ($mediaUrls as $url) {
            $this->downloadFile($url, $settings);
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);
        $this->info("====================================================");
        $this->info("OTT Catalog Sync Completed Successfully!");
        $this->info("====================================================");

        return Command::SUCCESS;
    }

    /**
     * Collect all media URLs from catalog tables.
     */
    protected function collectMediaUrls()
    {
        $urls = [];

        // Movies media
        $movies = DB::table('movie_videos')->get();
        foreach ($movies as $movie) {
            $fields = [
                'video_image_thumb', 'video_image', 'trailer_url', 'video_url',
                'video_url_480', 'video_url_720', 'video_url_1080', 'download_url',
                'subtitle_url1', 'subtitle_url2', 'subtitle_url3'
            ];
            foreach ($fields as $field) {
                if (!empty($movie->$field)) {
                    $urls[] = $movie->$field;
                }
            }
        }

        // Episodes media
        $episodes = DB::table('episodes')->get();
        foreach ($episodes as $episode) {
            $fields = [
                'video_image', 'video_url', 'video_url_480', 'video_url_720', 'video_url_1080',
                'download_url', 'subtitle_url1', 'subtitle_url2', 'subtitle_url3'
            ];
            foreach ($fields as $field) {
                if (!empty($episode->$field)) {
                    $urls[] = $episode->$field;
                }
            }
        }

        // Series poster
        $series = DB::table('series')->get();
        foreach ($series as $s) {
            if (!empty($s->series_poster)) {
                $urls[] = $s->series_poster;
            }
        }

        // Season poster
        $seasons = DB::table('season')->get();
        foreach ($seasons as $season) {
            if (!empty($season->season_poster)) {
                $urls[] = $season->season_poster;
            }
            if (!empty($season->trailer_url)) {
                $urls[] = $season->trailer_url;
            }
        }

        // Slider image
        $sliders = DB::table('slider')->get();
        foreach ($sliders as $slider) {
            if (!empty($slider->slider_image)) {
                $urls[] = $slider->slider_image;
            }
        }

        // Language image
        $languages = DB::table('language')->get();
        foreach ($languages as $lang) {
            if (!empty($lang->language_image)) {
                $urls[] = $lang->language_image;
            }
        }

        // Actor image
        $actors = DB::table('actor_director')->get();
        foreach ($actors as $actor) {
            if (!empty($actor->ad_image)) {
                $urls[] = $actor->ad_image;
            }
        }

        // Creator contents (Podcasts, Documentaries, Devotionals, News, Short Movies)
        if (\Illuminate\Support\Facades\Schema::hasTable('creator_contents')) {
            $creatorContents = DB::table('creator_contents')->get();
            foreach ($creatorContents as $c) {
                $fields = ['video_url', 'trailer_url', 'thumbnail', 'thumbnail_url', 'poster_url'];
                foreach ($fields as $field) {
                    if (!empty($c->$field)) {
                        $urls[] = $c->$field;
                    }
                }
            }
        }

        return array_unique(array_filter($urls));
    }

    /**
     * Download individual media file and write to local public disk.
     */
    protected function downloadFile($url, $settings)
    {
        if (empty($url)) {
            return;
        }

        $bucket = $settings->aws_bucket ?? env('AWS_BUCKET', 'NioxPlay');
        $relativePath = null;

        // Parse absolute S3/B2/local URLs or relative paths
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            if (str_contains($url, 'backblazeb2.com')) {
                // Backblaze B2 URL (path-style, virtual host, or native f005)
                if (!empty($bucket) && str_contains($url, '/' . $bucket . '/')) {
                    $parts = explode('/' . $bucket . '/', $url, 2);
                    $relativePath = $parts[1] ?? null;
                } elseif (str_contains($url, '/file/' . $bucket . '/')) {
                    $parts = explode('/file/' . $bucket . '/', $url, 2);
                    $relativePath = $parts[1] ?? null;
                } else {
                    $parsed = parse_url($url, PHP_URL_PATH);
                    $relativePath = ltrim($parsed, '/');
                    if (!empty($bucket) && str_starts_with($relativePath, $bucket . '/')) {
                        $relativePath = substr($relativePath, strlen($bucket) + 1);
                    }
                }
            } elseif (str_contains($url, '/storage/')) {
                $parts = explode('/storage/', $url, 2);
                $relativePath = $parts[1] ?? null;
            } else {
                // External third-party links (e.g. YouTube, TMDb, Unsplash)
                return;
            }
        } else {
            $relativePath = ltrim($url, '/');
        }

        if (empty($relativePath)) {
            return;
        }

        // Strip query string (such as presigned tokens) for local disk path storage
        $relativePath = strtok($relativePath, '?');

        // Path traversal defense
        $relativePath = str_replace(['..', '//'], ['', '/'], $relativePath);
        $relativePath = ltrim($relativePath, '/');

        // Check if file already exists in local storage
        if (Storage::disk('public')->exists($relativePath)) {
            $this->updateLocalReferencePaths($relativePath);
            return;
        }

        try {
            $fileContents = null;

            // 1. If stored on Backblaze B2 / S3, download via S3 Client (transiently configured)
            if (($settings && $settings->storage_disk === 's3') || config('filesystems.disks.s3.key')) {
                try {
                    $fileContents = Storage::disk('s3')->get($relativePath);
                } catch (\Throwable $s3Ex) {
                    // Fall back to HTTP
                }
            }

            // 2. Fall back to downloading via HTTP request (works seamlessly if $url is presigned)
            if (!$fileContents) {
                $downloadUrl = $url;
                if (!str_starts_with($url, 'http')) {
                    $serverUrl = config('services.cloud_sync.server_url');
                    $downloadUrl = rtrim($serverUrl, '/') . '/storage/' . $relativePath;
                }

                $response = Http::withoutVerifying()->timeout(300)->get($downloadUrl);
                if ($response->successful()) {
                    $fileContents = $response->body();
                }
            }

            if ($fileContents) {
                Storage::disk('public')->put($relativePath, $fileContents);
                $this->updateLocalReferencePaths($relativePath);
            } else {
                Log::warning("[CloudSync] Could not retrieve file contents for media asset: " . $url);
            }
        } catch (\Exception $e) {
            Log::error("[CloudSync] Failed to download media file: " . $url . " | Error: " . $e->getMessage());
        }
    }

    /**
     * Updates local file paths for creator contents so edge passengers stream locally
     */
    protected function updateLocalReferencePaths($relativePath)
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('creator_contents')) {
            return;
        }

        // Match video
        DB::table('creator_contents')
            ->where('video_url', 'like', '%' . $relativePath . '%')
            ->update(['local_video_path' => $relativePath]);

        // Match thumbnail
        DB::table('creator_contents')
            ->where(function ($q) use ($relativePath) {
                $q->where('thumbnail', 'like', '%' . $relativePath . '%')
                  ->orWhere('thumbnail_url', 'like', '%' . $relativePath . '%');
            })
            ->update(['local_thumbnail_path' => $relativePath]);
    }
}
