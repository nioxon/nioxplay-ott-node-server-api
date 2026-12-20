<?php

use App\Http\Controllers\DeviceAdController;
use App\Http\Controllers\Api\DeviceSyncController;
use App\Http\Controllers\Api\AdminApiController;
use App\Http\Controllers\Api\AppApiController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the bootstrap/app.php file within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

Route::prefix('v1')->group(function () {

    // =========================================================================
    // 📡 HEALTH & EDGE CONNECTIVITY PROBE
    // =========================================================================
    Route::get('/health', function () {
        return response()->json([
            'status' => 'healthy',
            'server_time' => now()->toIso8601String(),
            'platform' => 'nioxplay-local-edge-node',
            'device_id' => config('app.device_id', 'BUS_001')
        ]);
    });
    Route::get('/ping', function () {
        return response()->json([
            'status' => 'ok',
            'time' => now()->toIso8601String(),
            'edge' => true,
            'device_id' => config('app.device_id', 'BUS_001')
        ]);
    });

    // =========================================================================
    // HYBRID CLOUD TO LOCAL SYNC
    // =========================================================================
    Route::get('/sync/cloud-data', [\App\Http\Controllers\Api\CloudSyncController::class, 'export']);

    // =========================================================================
    // NIOX ADS & DEVICE SYNC
    // =========================================================================
    Route::prefix('device')->group(function () {
        Route::post('/sync', [DeviceSyncController::class, 'sync']);
        Route::post('/sync-logs', [DeviceSyncController::class, 'syncLogs']);
        Route::post('/impression', [DeviceAdController::class, 'impression']);
        Route::post('/click', [DeviceAdController::class, 'click']);
        Route::post('/track', [DeviceAdController::class, 'track']);
        Route::get('/play-ad/{id}', [DeviceAdController::class, 'play']);

        // 💡 TIP: SyncService.php & HeartbeatService.php make calls to these missing endpoints:
        Route::post('/pull', [DeviceSyncController::class, 'pull']);
        Route::post('/heartbeat', [DeviceSyncController::class, 'heartbeat']);
    });

    // =========================================================================
    // APP INIT & SETTINGS
    // =========================================================================
    Route::get('/', [AppApiController::class, 'index']);
    Route::post('app_details', [AppApiController::class, 'app_details']);
    Route::get('pages', function () {
        return response()->json(['success' => true, 'data' => []]);
    });

    // =========================================================================
    // AUTHENTICATION
    // =========================================================================
    Route::post('login', [AppApiController::class, 'postSignup']);
    Route::post('forgot_password', [AppApiController::class, 'forgot_password']);
    Route::match(['get', 'post'], 'ads', [AppApiController::class, 'ads']);
    Route::post('ad_impression', [DeviceAdController::class, 'impression']);
    Route::post('ad_click', [DeviceAdController::class, 'click']);
    Route::post('ad_track', [DeviceAdController::class, 'track']);
    Route::post('ads/track', [DeviceAdController::class, 'track']);
   
    // =========================================================================
    // CONTENT CATALOG (MOVIES, SHOWS, MASALA)
    // =========================================================================
    Route::post('home', [AppApiController::class, 'home']);
    Route::post('home_collections', [AppApiController::class, 'home_collections']);
    Route::post('languages', [AppApiController::class, 'languages']);
    Route::post('genres', [AppApiController::class, 'genres']);
    Route::post('search', [AppApiController::class, 'search']);

    Route::post('shows', [AppApiController::class, 'shows']);
    Route::post('shows_by_language', [AppApiController::class, 'shows_by_language']);
    Route::post('shows_by_genre', [AppApiController::class, 'shows_by_genre']);
    Route::post('show_details', [AppApiController::class, 'show_details']);
    Route::post('seasons', [AppApiController::class, 'seasons']);
    Route::post('episodes', [AppApiController::class, 'episodes']);
    Route::post('episodes_recently_watched', [AppApiController::class, 'episodes_recently_watched']);

    Route::post('movies', [AppApiController::class, 'movies']);
    Route::post('movies_by_language', [AppApiController::class, 'movies_by_language']);
    Route::post('movies_by_genre', [AppApiController::class, 'movies_by_genre']);
    Route::post('movies_details', [AppApiController::class, 'movies_details']);

    // =========================================================================
    // MASALA (SHORT CLIPS/VIDEOS)
    // =========================================================================
    Route::post('masala', [AppApiController::class, 'masala']);
    Route::post('masala_by_language', [AppApiController::class, 'masala_by_language']);
    Route::post('masala_by_genre', [AppApiController::class, 'masala_by_genre']);
    Route::post('masala_details', [AppApiController::class, 'masala_details']);
    Route::post('masala_seasons', [AppApiController::class, 'masala_seasons']);
    Route::post('masala_episodes', [AppApiController::class, 'masala_episodes']);
    Route::post('masala_episodes_recently_watched', [AppApiController::class, 'masala_episodes_recently_watched']);

    Route::post('actor_details', [AppApiController::class, 'actor_details']);
    Route::post('director_details', [AppApiController::class, 'director_details']);

    // New Filter
    Route::post('lang_genre_cat_list', [AppApiController::class, 'lang_genre_cat_list']);
    Route::post('movies_filter', [AppApiController::class, 'movies_filter']);
    Route::post('shows_filter', [AppApiController::class, 'shows_filter']);
    Route::post('masala_filter', [AppApiController::class, 'masala_filter']);

    // =========================================================================
    // EXPANDED MEDIA CATALOG (PODCASTS, DOCUMENTARIES, DEVOTIONALS, NEWS, SHORTS)
    // =========================================================================
    Route::post('creator_content', [AppApiController::class, 'creatorContent']);
    Route::post('podcasts', [AppApiController::class, 'podcasts']);
    Route::post('documentaries', [AppApiController::class, 'documentaries']);
    Route::post('devotionals', [AppApiController::class, 'devotionals']);
    Route::post('news', [AppApiController::class, 'newsCatalog']);
    Route::post('short_movies', [AppApiController::class, 'shortMovies']);

    // =========================================================================
    // 🎬 CONTENT STREAM & VIEW TELEMETRY
    // =========================================================================
    Route::match(['get', 'post'], 'content/view', [AppApiController::class, 'contentView']);
    Route::match(['get', 'post'], 'content_view', [AppApiController::class, 'contentView']);

    // =========================================================================
    // PROTECTED ROUTES (Require Authentication)
    // =========================================================================
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AppApiController::class, 'logout']);

        // Profile & Account
        Route::post('profile', [AppApiController::class, 'profile']);
        Route::post('profile_update', [AppApiController::class, 'profile_update']);
        
        // Watchlist
        Route::post('my_watchlist', [AppApiController::class, 'my_watchlist']);
        Route::post('watchlist_add', [AppApiController::class, 'watchlist_add']);
        Route::post('watchlist_remove', [AppApiController::class, 'watchlist_remove']);
    });
});
