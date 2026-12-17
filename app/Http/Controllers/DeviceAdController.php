<?php

namespace App\Http\Controllers;

use App\Models\Creative;
use App\Models\AdLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class DeviceAdController extends Controller
{

    public function impression(Request $request)
    {
        return $this->recordLog($request, 'impression');
    }

    public function click(Request $request)
    {
        return $this->recordLog($request, 'click');
    }

    public function track(Request $request)
    {
        $event = $request->input('event') ?: $request->input('event_type', 'impression');
        return $this->recordLog($request, $event);
    }

    private function recordLog(Request $request, $eventType)
    {
        try {
            // ✅ minimal validation supporting both mobile device client and web player ad log payloads
            if (!$request->campaign_id && !$request->ad_id) {
                return response()->json(['status'=>false], 400);
            }

            $campaignId = $request->campaign_id ?: $request->ad_id;
            $creativeId = $request->ad_id ?: $request->creative_id ?: $request->campaign_id;

            // Check timestamps sent by frontend offline queue
            $playedAt = in_array($eventType, ['impression', 'start', 'first_quartile', 'midpoint', 'third_quartile', 'complete'])
                ? ($request->played_at ?? now()) 
                : ($request->clicked_at ?? now());

            // 🚌 Strict Bus Local Server vs Web Online classification
            $host = strtolower($request->header('Host') ?? '');
            $isLocalHost = str_contains($host, '192.168.') 
                || str_contains($host, 'nioxplay.local') 
                || str_contains($host, '10.42.') 
                || str_contains($host, '172.') 
                || str_contains($host, ':3000') 
                || str_contains($host, ':8000') 
                || str_contains($host, ':8080');

            $isLocalClient = ($request->boolean('is_local_bus') === true && $request->input('network_type') === 'bus_local');
            $isBusHardware = config('app.is_bus_edge', true) || env('IS_BUS_SERVER', true) || $isLocalHost;

            $isBusTransit = ($isLocalClient || $isBusHardware) && ($request->filled('bus_id') || config('app.bus_id'));
            $busId = $isBusTransit ? ($request->bus_id ?? $request->input('payload.bus_id') ?? config('app.bus_id') ?? null) : null;
            $seatNumber = $isBusTransit ? ($request->seat_number ?? $request->header('X-Seat-Number') ?? $request->input('payload.seat_number') ?? null) : null;

            AdLog::create([
                'campaign_id' => $campaignId,
                'creative_id' => $creativeId,
                'content_id' => $request->content_id ?? $request->input('payload.content_id') ?? null,
                'content_type' => $request->content_type ?? $request->input('payload.content_type') ?? null,
                'content_title' => $request->content_title ?? $request->input('payload.content_title') ?? null,

                'placement_type' => $request->placement_type ?? $request->placement ?? $request->input('payload.placement_type') ?? 'video_player',
                'pod_index' => (int)($request->pod_index ?? $request->ad_index ?? $request->input('payload.pod_index') ?? 1),
                'total_pod_ads' => (int)($request->total_pod_ads ?? $request->total_ads ?? $request->input('payload.total_pod_ads') ?? 1),

                'device_id' => $request->device_id ?? config('app.device_id', $isBusTransit ? 'BUS_001' : 'WEB_CLOUD'),
                'device_model' => $request->device_model ?? substr($request->header('User-Agent', $isBusTransit ? 'Mobile Client' : 'Web Client'), 0, 100),
                'bus_id' => $busId,
                'seat_number' => $seatNumber,

                // Passenger Identity & Telemetry
                'session_id' => $request->header('X-Session-Id') ?? $request->session_id ?? $request->ip(),
                'ip_address' => $request->ip(),
                'mobile' => $request->boolean('is_mobile', true),
                'user_id' => $request->user_id ?? $request->input('payload.user_id') ?? null,
                'user_phone' => $request->user_phone ?? $request->mobile ?? $request->input('payload.mobile') ?? $request->input('payload.phone') ?? null,

                'event' => $eventType,
                'watch_duration' => (int) ($request->watch_duration ?? $request->duration ?? 0),
                'completed' => (bool) ($request->completed ?? in_array($eventType, ['complete', 'third_quartile']) ?? $request->input('payload.completed') ?? false),

                'played_at' => $playedAt,
                'is_synced' => false
            ]);

            return response()->json(['status'=>true]);

        } catch (\Exception $e) {
            // ❌ NEVER BREAK PLAYER
            return response()->json(['status'=>false]);
        }
    }

    public function play($id, Request $request)
    {
        $creative = Creative::findOrFail($id);
        
        $filePath = null;
        if ($creative->local_path && Storage::disk('local')->exists($creative->local_path)) {
            $filePath = Storage::disk('local')->path($creative->local_path);
        } elseif ($creative->local_path && file_exists('/opt/nioxon/media/' . ltrim($creative->local_path, '/'))) {
            $filePath = '/opt/nioxon/media/' . ltrim($creative->local_path, '/');
        } elseif (file_exists('/opt/nioxon/media/hls/ads/' . basename($creative->local_path ?: ('ad_' . $creative->id . '.mp4')))) {
            $filePath = '/opt/nioxon/media/hls/ads/' . basename($creative->local_path ?: ('ad_' . $creative->id . '.mp4'));
        }

        if ($filePath && file_exists($filePath)) {
            $mime = (function_exists('mime_content_type') ? @mime_content_type($filePath) : null) ?: 'video/mp4';
            return response()->file($filePath, [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Methods' => 'GET, HEAD, OPTIONS',
                'Access-Control-Allow-Headers' => 'Range, Origin, Content-Type, Accept',
                'Access-Control-Expose-Headers' => 'Content-Length, Content-Range, Accept-Ranges',
                'Accept-Ranges' => 'bytes',
                'Content-Type' => $mime,
            ]);
        }
        
        // Failsafe: If file is not yet cached on bus SSD, redirect to Cloud CDN to avoid breaking playback
        if (!empty($creative->file_url)) {
            return redirect()->away($creative->file_url);
        }

        abort(404);
    }
}
