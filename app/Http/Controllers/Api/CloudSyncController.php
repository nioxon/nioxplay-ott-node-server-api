<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CloudSyncController extends Controller
{
    /**
     * Export database catalog tables for local sync.
     */
    public function export(Request $request)
    {
        $configuredToken = config('services.cloud_sync.token');

        // Fail-close if the cloud sync token is not configured
        if (empty($configuredToken)) {
            Log::warning('[CloudSync] Sync attempt rejected: CLOUD_SYNC_TOKEN is not configured on this server.');
            return response()->json([
                'status' => false,
                'message' => 'Synchronization is disabled on this server.'
            ], 403);
        }

        // Validate sync bearer token
        $requestToken = $request->bearerToken();
        if (empty($requestToken) || !hash_equals($configuredToken, $requestToken)) {
            Log::warning('[CloudSync] Unauthorized sync request from IP: ' . $request->ip());
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized.'
            ], 401);
        }

        try {
            // Retrieve all content catalog tables
            $data = [
                'settings'        => DB::table('settings')->get(),
                'language'        => DB::table('language')->get(),
                'genres'          => DB::table('genres')->get(),
                'actor_director'  => DB::table('actor_director')->get(),
                'series'          => DB::table('series')->get(),
                'season'          => DB::table('season')->get(),
                'episodes'        => DB::table('episodes')->get(),
                'movie_videos'    => DB::table('movie_videos')->get(),
                'slider'          => DB::table('slider')->get(),
                'home_sections'   => DB::table('home_sections')->get(),
            ];

            return response()->json([
                'status' => true,
                'data' => $data
            ]);
        } catch (\Exception $e) {
            Log::error('[CloudSync] Export execution error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to export data.'
            ], 500);
        }
    }
}
