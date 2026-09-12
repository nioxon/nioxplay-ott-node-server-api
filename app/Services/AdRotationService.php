<?php

namespace App\Services;

use App\Models\Creative;
use App\Models\AdLog;

class AdRotationService
{
    public function getAds($limit = 2)
    {
        // =========================
        // 1. ACTIVE CAMPAIGNS
        // =========================
        $creatives = Creative::with('campaign')
            ->whereHas('campaign', function ($q) {
                $q->where('status', 'active')
                    ->whereDate('start_date', '<=', now())
                    ->whereDate('end_date', '>=', now());
            })
            ->get();

        if ($creatives->isEmpty()) {
            return [];
        }

        // =========================
        // 2. APPLY FREQUENCY CAP
        // =========================
        $filtered = $creatives->filter(function ($creative) {

            $campaign = $creative->campaign;

            $todayCount = AdLog::where('campaign_id', $campaign->id)
                ->whereDate('played_at', now())
                ->count();

            return $todayCount < $campaign->frequency_cap;
        });

        if ($filtered->isEmpty()) {
            return [];
        }

        // =========================
        // 3. SORT BY PRIORITY
        // =========================
        $sorted = $filtered->sortByDesc(function ($creative) {
            return $creative->campaign->priority;
        });

        // =========================
        // 4. AVOID REPETITION
        // =========================
        $sorted = $sorted->sortBy(function ($creative) {
            return $creative->last_played_at ?? now()->subDays(1);
        });

        // =========================
        // 5. PICK FINAL ADS
        // =========================
        return $sorted->take($limit)->values();
    }
}
