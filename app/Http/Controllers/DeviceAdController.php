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

    private function recordLog(Request $request, $eventType)
    {
        try {
            // ✅ minimal validation supporting both mobile device client and web player ad log payloads
            if (!$request->campaign_id && !$request->ad_id) {
                return response()->json(['status'=>false], 400);
            }

            $campaignId = $request->campaign_id ?: $request->ad_id;
            $creativeId = $request->ad_id ?: $request->campaign_id;

            // Check timestamps sent by frontend offline queue
            $playedAt = $eventType === 'impression' 
                ? ($request->played_at ?? now()) 
                : ($request->clicked_at ?? now());

            AdLog::create([
                'campaign_id' => $campaignId,
                'creative_id' => $creativeId,
                'content_id' => $request->content_id ?? $request->input('payload.content_id') ?? null,
                'content_type' => $request->content_type ?? $request->input('payload.content_type') ?? null,

                'device_id' => $request->device_id ?? config('app.device_id', 'BUS_001'),

                // 🔥 IMPORTANT
                'session_id' => $request->header('X-Session-Id') ?? $request->ip(),
                'ip_address' => $request->ip(),
                'mobile' => $request->mobile ?? null,

                'event' => $eventType,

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
        
        if ($creative->local_path && Storage::disk('local')->exists($creative->local_path)) {
            return response()->file(Storage::disk('local')->path($creative->local_path));
        }
        
        abort(404);
    }
}
