<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Models\Campaign;
use App\Models\Device;

class DeviceSyncController extends Controller
{
    /**
     * Pull active ads/campaigns for the requesting device.
     */
    public function pull(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'device_id' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => 'Invalid data', 'errors' => $validator->errors()], 400);
        }

        try {
            $deviceId = $request->input('device_id', config('app.device_id', 'BUS_001'));

            if (!$deviceId) {
                return response()->json(['status' => false, 'message' => 'Missing device_id'], 400);
            }

            // Auto-register/Update the device as online during a pull request
            Device::updateOrCreate(
                ['device_id' => $deviceId],
                [
                    'last_seen_at' => now(),
                    'api_token' => $request->input('api_token', 'auto-registered')
                ]
            );
            
            // Fetch ads/campaigns from the database tailored to this specific device
            $ads = Campaign::where('status', 'active')
                     ->where(function($query) {
                         $query->whereNull('start_date')
                               ->orWhereDate('start_date', '<=', now());
                     })
                     ->where(function($query) {
                         $query->whereNull('end_date')
                               ->orWhereDate('end_date', '>=', now());
                     })
                     ->with('creatives') 
                     ->get();

            return response()->json([
                'status' => true,
                'device_id' => $deviceId,
                'data' => [
                    'campaigns' => $ads,
                    'server_time' => now()
                ]
            ]);

        } catch (\Exception $e) {
            Log::error("Error pulling ads for device: " . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Failed to pull ads'], 500);
        }
    }

    /**
     * Receive heartbeat from device to update its online status.
     */
    public function heartbeat(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'device_id' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => 'Invalid data', 'errors' => $validator->errors()], 400);
        }

        try {
            $deviceId = $request->input('device_id', config('app.device_id', 'BUS_001'));

            if (!$deviceId) {
                return response()->json(['status' => false, 'message' => 'Missing device_id'], 400);
            }

            // Update the device's last seen status in the database
            Device::updateOrCreate(
                ['device_id' => $deviceId],
                [
                    'last_seen_at' => now(),
                    'api_token' => $request->input('api_token', 'auto-registered')
                ]
            );

            return response()->json([
                'status' => true,
                'message' => 'Heartbeat received'
            ]);

        } catch (\Exception $e) {
            Log::error("Error processing heartbeat: " . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Failed to process heartbeat'], 500);
        }
    }

    /**
     * Handle initial or full synchronization
     */
    public function sync(Request $request)
    {
        try {
            $deviceId = $request->input('device_id', config('app.device_id', 'BUS_001'));
            
            if ($deviceId) {
                Device::updateOrCreate(
                    ['device_id' => $deviceId],
                    [
                        'last_seen_at' => now(),
                        'api_token' => $request->input('api_token', 'auto-registered')
                    ]
                );
            }

            // SyncService sends device logs to this endpoint, so we process them here
            $logs = $request->input('logs', []);
            if (!empty($logs) && is_array($logs)) {
                foreach ($logs as $log) {
                    \App\Models\AdLog::create($log);
                }
            }

            return response()->json(['status' => true, 'message' => 'Sync successful']);
        } catch (\Exception $e) {
            Log::error("Error processing sync: " . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Failed to sync data'], 500);
        }
    }

    /**
     * Handle logs synchronization
     */
    public function syncLogs(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'device_id' => 'nullable|string|max:255',
            'logs' => 'nullable|array'
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => 'Invalid data', 'errors' => $validator->errors()], 400);
        }

        try {
            $deviceId = $request->input('device_id', config('app.device_id', 'BUS_001'));
            $logs = $request->input('logs', []);

            if ($deviceId) {
                Device::updateOrCreate(
                    ['device_id' => $deviceId],
                    [
                        'last_seen_at' => now(),
                        'api_token' => $request->input('api_token', 'auto-registered')
                    ]
                );
            }

            foreach ($logs as $log) {
                \App\Models\AdLog::create($log);
            }

            return response()->json([
                'status' => true, 
                'message' => 'Logs synced successfully',
                'processed' => count($logs)
            ]);

        } catch (\Exception $e) {
            Log::error("Error processing log sync: " . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Failed to sync logs'], 500);
        }
    }

    /**
     * Uplink Sync local edge node passengers to Master Cloud nioxapi
     */
    public function syncPassengers(Request $request)
    {
        try {
            $deviceId = $request->input('device_id', config('app.device_id', 'BUS_001'));
            $passengers = \App\Models\User::where('usertype', 'User')
                ->latest()
                ->limit(50)
                ->get()
                ->map(function ($u) {
                    return [
                        'mobile' => $u->phone,
                        'name'   => $u->name,
                        'gender' => 'unspecified',
                        'watching_profile' => 'Edge Bus User'
                    ];
                })
                ->toArray();

            if (empty($passengers)) {
                return response()->json(['status' => true, 'message' => 'No passengers to sync', 'count' => 0]);
            }

            $response = \Illuminate\Support\Facades\Http::timeout(5)->post('https://master-api.nioxon.cloud/api/admin/v1/passengers/sync-local', [
                'device_id' => $deviceId,
                'users'     => $passengers,
            ]);

            return response()->json([
                'status' => $response->successful(),
                'message' => 'Edge passengers synced to master cloud',
                'count' => count($passengers),
                'master_response' => $response->json()
            ]);
        } catch (\Exception $e) {
            Log::error("Error syncing edge passengers to master: " . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Uplink sync failed: ' . $e->getMessage()], 500);
        }
    }
}