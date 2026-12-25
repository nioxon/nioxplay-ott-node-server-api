<?php


use App\Models\Episodes;
use App\Models\Movies;
use App\Models\Series;
use App\Models\User;
use App\Models\Watchlist;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

if (!function_exists(function: 'remove_from_string')) {
    function remove_from_string($str, $item)
    {
        // 💡 Refactored using robust Laravel Collections
        return collect(explode(',', $str))
            ->reject(fn($val) => trim($val) == $item)
            ->implode(',');
    }

}

if (!function_exists('removeFile')) {
    function removeFile($path)
    {
        if (\Illuminate\Support\Facades\File::exists($path)) {
            \Illuminate\Support\Facades\File::delete($path);
        }
        return true;
    }
}

if (!function_exists('getImageSizeFromURL')) {
    function getImageSizeFromURL($url)
    {
        // 💡 Converted raw cURL to Laravel's fault-tolerant HTTP client and cached metadata natively
        return \Illuminate\Support\Facades\Cache::remember("img_size_" . md5($url), 86400, function () use ($url) {
            try {
                $response = \Illuminate\Support\Facades\Http::timeout(5)->head($url);
                
                if (!str_contains($response->header('Content-Type') ?? '', 'image/')) {
                    return false;
                }
                
                $imageData = \Illuminate\Support\Facades\Http::timeout(10)->get($url)->body();
                $imageSizeInfo = @getimagesizefromstring($imageData);
                
                if ($imageSizeInfo === false) {
                    return false;
                }
                
                return ['width' => $imageSizeInfo[0], 'height' => $imageSizeInfo[1]];
            } catch (\Exception $e) {
                return false;
            }
        });
    }
}

if (!function_exists('set_tmdb_language')) {

    function set_tmdb_language()
    {
        if (getcong('tmdb_api_language')) {
            $default_language = getcong('tmdb_api_language');
        } else {
            $default_language = 'en-US';
        }

        return $default_language;
    }
}




if (!function_exists('check_watchlist')) {

    function check_watchlist($user_id, $post_id, $post_type)
    {
        $watch_info = Watchlist::where('user_id', '=', $user_id)->where('post_id', '=', $post_id)->where('post_type', '=', $post_type)->first();


        if ($watch_info) {
            return true;
        } else {

            return false;
        }

    }

}

if (!function_exists('get_episodes_pre_url')) {

    function get_episodes_pre_url($series_id, $id)
    {
        $episode_info = Episodes::where('episode_series_id', '=', $series_id)->where('id', '<', $id)->orderBy('id', 'desc')->first();

        if ($episode_info) {
            $series_slug = Series::getSeriesInfo($series_id, 'series_slug');
            $pre_url = \URL::to('shows/' . $series_slug . '/' . $episode_info->video_slug . '/' . $episode_info->id);
        } else {

            $pre_url = "";
        }


        return $pre_url;
    }
}

if (!function_exists('get_episodes_next_url')) {

    function get_episodes_next_url($series_id, $id)
    {

        $episode_info = Episodes::where('episode_series_id', '=', $series_id)->where('id', '>', $id)->orderBy('id', 'asc')->first();

        if ($episode_info) {
            $series_slug = Series::getSeriesInfo($series_id, 'series_slug');
            $pre_url = \URL::to('shows/' . $series_slug . '/' . $episode_info->video_slug . '/' . $episode_info->id);
        } else {

            $pre_url = "";
        }


        return $pre_url;
    }
}

if (!function_exists('number_format_short')) {
    function number_format_short($n, $precision = 1)
    {
        if ($n < 900) {
            // 0 - 900
            $n_format = number_format($n, $precision);
            $suffix = '';
        } else if ($n < 900000) {
            // 0.9k-850k
            $n_format = number_format($n / 1000, $precision);
            $suffix = 'K';
        } else if ($n < 900000000) {
            // 0.9m-850m
            $n_format = number_format($n / 1000000, $precision);
            $suffix = 'M';
        } else if ($n < 900000000000) {
            // 0.9b-850b
            $n_format = number_format($n / 1000000000, $precision);
            $suffix = 'B';
        } else {
            // 0.9t+
            $n_format = number_format($n / 1000000000000, $precision);
            $suffix = 'T';
        }

        // Remove unecessary zeroes after decimal. "1.0" -> "1"; "1.00" -> "1"
        // Intentionally does not affect partials, eg "1.50" -> "1.50"
        if ($precision > 0) {
            $dotzero = '.' . str_repeat('0', $precision);
            $n_format = str_replace($dotzero, '', $n_format);
        }

        return $n_format . $suffix;
    }
}

if (!function_exists('share_url_get')) {

    function share_url_get($type, $slug, $id)
    {
        if ($type == "movies") {
            $share_url = \URL::to('movies/details/' . $slug . '/' . $id);
        } else if ($type == "masala") {
            $share_url = \URL::to('masala/details/' . $slug . '/' . $id);
        } else {
            $share_url = \URL::to('shows/details/' . $slug . '/' . $id);
        }


        return $share_url;
    }
}

if (!function_exists('recently_watched_info')) {

    function recently_watched_info($video_type, $video_id)
    {
        if ($video_type == "Movies") {
            $recently_info = Movies::where('id', $video_id)->first();
        }  else {
            $recently_info = Episodes::where('id', $video_id)->first();
        }


        return $recently_info;
    }
}



if (!function_exists('generate_timezone_list')) {
    function generate_timezone_list()
    {
        static $regions = array(
            \DateTimeZone::INDIAN,
        );

        $timezones = array();
        foreach ($regions as $region) {
            $timezones = array_merge($timezones, \DateTimeZone::listIdentifiers($region));
        }

        $timezone_offsets = array();
        foreach ($timezones as $timezone) {
            $tz = new \DateTimeZone($timezone);
            $timezone_offsets[$timezone] = $tz->getOffset(new \DateTime);
        }

        // sort timezone by offset
        ksort($timezone_offsets);

        $timezone_list = array();
        foreach ($timezone_offsets as $timezone => $offset) {
            $offset_prefix = $offset < 0 ? '-' : '+';
            $offset_formatted = gmdate('H:i', abs($offset));

            $pretty_offset = "UTC{$offset_prefix}{$offset_formatted}";

            $timezone_list[$timezone] = "({$pretty_offset}) $timezone";
        }

        return $timezone_list;
    }

}


if (!function_exists('grab_image')) {
    function grab_image($file_url, $save_to)
    {
        try {
            // 💡 Modernized: Replaced legacy blocking cURL with Laravel's resilient Http Client
            $response = \Illuminate\Support\Facades\Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows; U; Windows NT 6.1; en-US; rv:1.9.2.16) Gecko/20110319 Firefox/3.6.16'
            ])
            ->timeout(140)
            ->get($file_url);
            
            if ($response->successful()) {
                \Illuminate\Support\Facades\File::put($save_to, $response->body());
                return true;
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Image Grab Error ({$file_url}): " . $e->getMessage());
        }
        
        return false;
    }
}




if (!function_exists('get_ads')) {

    function get_ads($key)
    {

        $ad_obj = \App\Models\Ads::where('ad_key', $key)->first();

        return $ad_obj;
    }
}



if (!function_exists('getStatisticsColors')) {
    function getStatisticsColors($colorId)
    {

        switch ($colorId) {
            case "1":
                return "#ff8acc";
                break;
            case "2":
                return "#5b69bc";
                break;
            case "3":
                return "#35b8e0";
                break;
            case "4":
                return "#10c469";
                break;
            case "5":
                return "#71b6f9";
                break;
            case "6":
                return "#f9c851";
                break;
            default:
                return "#ff8acc";
        }

    }

}

if (!function_exists('getCurrencySymbols')) {
    function getCurrencySymbols($code)
    {
        $currency_symbols = array(
            'INR' => '&#8377;',
        );

        $currency_html_code = $currency_symbols[$code];

        return $currency_html_code;
    }

}

if (!function_exists('getCurrencyList')) {
    function getCurrencyList()
    {
        // count 164
        $currency_list = array(
            "INR" => "Indian Rupee",
        );


        return $currency_list;
    }

}




if (!function_exists('get_season_trailer')) {

    function get_season_trailer($series_id, $season_number)
    {
        try {
            $series = Series::find($series_id);
            $tmdb_id = $series ? $series->imdb_id : null;
            $api_key = DB::table('settings')->where('id', 1)->value('tmdb_api_key');

            if (!$tmdb_id || !$api_key) {
                return '';
            }

            $response = Http::get("https://api.themoviedb.org/3/tv/{$tmdb_id}/season/{$season_number}/videos", [
                'api_key' => $api_key
            ]);

            if ($response->successful() && isset($response['results'])) {
                foreach ($response['results'] as $video) {
                    if (isset($video['type']) && $video['type'] === 'Trailer') {
                        return $video['key'];
                    }
                }
            }
        } catch (\Exception $e) {
            return '';
        }

        return '';
    }
}




if (!function_exists('setting')) {

    function setting($key, $default = null)
    {
        return Cache::remember("setting_$key", 3600, function () use ($key, $default) {

            $value = DB::table('ad_settings')
                ->where('key', $key)
                ->value('value');

            return $value ?? $default;
        });
    }
}

if (!function_exists('set_setting')) {

    function set_setting($key, $value)
    {
        DB::table('ad_settings')->updateOrInsert(
            ['key' => $key],
            [
                'value' => $value,
                'updated_at' => now()
            ]
        );

        // 🔥 CLEAR CACHE
        Cache::forget("setting_$key");
    }
}

if (!function_exists('duration_to_seconds')) {

    function duration_to_seconds($duration)
    {
        if (!$duration) return 0;

        $hours = 0;
        $minutes = 0;
        $seconds = 0;

        if (preg_match('/(\d+)h/', $duration, $h)) {
            $hours = (int) $h[1];
        }

        if (preg_match('/(\d+)m/', $duration, $m)) {
            $minutes = (int) $m[1];
        }

        if (preg_match('/(\d+)s/', $duration, $s)) {
            $seconds = (int) $s[1];
        }

        return ($hours * 3600) + ($minutes * 60) + $seconds;
    }
}

if (!function_exists('get_ad_strategy')) {

    function get_ad_strategy($durationSeconds)
    {
        if ($durationSeconds < 300) {
            return ['interval' => 0, 'max_ads' => 1];
        }

        if ($durationSeconds < 900) {
            return ['interval' => 120, 'max_ads' => 2];
        }

        if ($durationSeconds < 1800) {
            return ['interval' => 18, 'max_ads' => 4];
        }

        if ($durationSeconds < 3600) {
            return ['interval' => 30, 'max_ads' => 6];
        }

        if ($durationSeconds < 7200) {
            return ['interval' => 60, 'max_ads' => 8];
        }

        return ['interval' => 60, 'max_ads' => 10];
    }
}

if (!function_exists('clear_api_cache')) {
    function clear_api_cache()
    {
        $static_keys = [
            'web_settings',
            'api_web_settings',
            'api_home_slider',
            'api_home_upcoming_movies',
            'api_home_upcoming_series',
            'api_home_sections_content',
            'api_languages',
            'api_genres'
        ];

        foreach ($static_keys as $key) {
            \Illuminate\Support\Facades\Cache::forget($key);
        }

        try {
            $section_ids = \App\Models\HomeSections::pluck('id');
            foreach ($section_ids as $id) {
                \Illuminate\Support\Facades\Cache::forget("api_home_collections_{$id}");
            }
        } catch (\Exception $e) {}

        return true;
    }
}

if (!function_exists('getcong')) {
    function getcong($key)
    {
        $settings = \Illuminate\Support\Facades\Cache::remember('web_settings', 86400, function () {
            $obj = \App\Models\Settings::first();
            return $obj ? $obj->toArray() : null;
        });
        if ($settings) {
            $settingsObj = (object) $settings;
            return $settingsObj->$key ?? null;
        }
        return null;
    }
}

if (!function_exists('niox_media_url')) {
    function niox_media_url(?string $path): string
    {
        $raw = trim((string) $path);
        if ($raw === '') {
            return '';
        }

        // Unwrap any accidentally double-prefixed URL like http://192.168.1.2/https://cdn.nioxplay.com/...
        if (preg_match('#^https?://[^/]+/(https?://.*)$#i', $raw, $m)) {
            $raw = $m[1];
        }

        $publicDisk = \Illuminate\Support\Facades\Storage::disk('public');

        if (preg_match('#^https?://#i', $raw)) {
            $parsed = parse_url($raw);
            $host = strtolower((string) ($parsed['host'] ?? ''));
            $urlPath = ltrim((string) ($parsed['path'] ?? ''), '/');
            $rel = null;

            if (str_contains($host, 'backblazeb2.com')) {
                $bucket = (string) env('AWS_BUCKET', 'niox-main-bucket');
                if ($bucket !== '' && str_contains($urlPath, $bucket . '/')) {
                    $rel = explode($bucket . '/', $urlPath, 2)[1] ?? null;
                }
            } elseif (str_starts_with($urlPath, 'storage/')) {
                $rel = substr($urlPath, strlen('storage/'));
            } elseif ($host === 'cdn.nioxplay.com' || str_ends_with($host, '.nioxplay.com') || str_ends_with($host, '.nioxon.cloud')) {
                $rel = $urlPath;
            }

            if ($rel && $publicDisk->exists($rel)) {
                return \URL::to('/storage/' . ltrim($rel, '/'));
            }
            return $raw;
        }

        $clean = ltrim($raw, '/');
        $rel = str_starts_with($clean, 'storage/') ? substr($clean, strlen('storage/')) : $clean;
        if ($rel !== '' && $publicDisk->exists($rel)) {
            return \URL::to('/storage/' . ltrim($rel, '/'));
        }

        return \URL::to('/' . $clean);
    }
}
