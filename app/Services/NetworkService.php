<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class NetworkService
{
    public function isOnline(): bool
    {
        try {
            $response = Http::timeout(3)->get('https://www.google.com');

            return $response->successful();

        } catch (\Exception $e) {
            return false;
        }
    }
}
