<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Http\Requests\Admin\StoreMovieRequest;
use App\Http\Requests\Admin\UpdateMovieRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Http\Requests\Admin\LoginRequest;
use App\Models\Admin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Traits\ApiResponseTrait;
use App\Jobs\ClearApiCacheJob;

class AdminApiController extends Controller
{
    use ApiResponseTrait;

    /**
     * Admin Login
     */
    public function login(LoginRequest $request)
    {
        try {
            $admin = Admin::where('email', $request->email)->first();
    
            if (!$admin || !Hash::check($request->password, $admin->password)) {
                return $this->sendError('Invalid credentials', 401);
            }
    
            $token = $admin->createToken('admin-panel-token')->plainTextToken;
    
            return $this->sendSuccess('Login successful', [
                'token' => $token,
                'admin' => $admin
            ]);
        } catch (\Exception $e) {
            Log::error('Admin Login Error: ' . $e->getMessage());
            return $this->sendError('Failed to login', 500);
        }
    }

    /**
     * Admin Logout
     */
    public function logout(Request $request)
    {
        try {
            $request->user()->currentAccessToken()->delete();
            return $this->sendSuccess('Logged out successfully');
        } catch (\Exception $e) {
            Log::error('Admin Logout Error: ' . $e->getMessage());
            return $this->sendError('Failed to logout', 500);
        }
    }

    /**
     * =========================================================================
     * ENTERPRISE DATATABLE BUILDER
     * =========================================================================
     */
    protected function buildDatatableQuery($query, Request $request, array $searchableColumns = [])
    {
        if ($request->filled('search') && !empty($searchableColumns)) {
            $query->where(function ($q) use ($request, $searchableColumns) {
                foreach ($searchableColumns as $col) {
                    $q->orWhere($col, 'like', "%{$request->search}%");
                }
            });
        }
        if ($request->filled('status')) $query->where('status', $request->status);
        
        return $query->orderBy($request->input('sort_by', 'id'), $request->input('sort_dir', 'desc'))
                     ->paginate($request->input('per_page', 15));
    }

    /**
     * =========================================================================
     * DASHBOARD & ANALYTICS
     * =========================================================================
     */
    public function summary()
    {
        try {
            // 💡 Caching heavy counts drastically scales Dashboard load times
            $data = Cache::remember('admin_dashboard_summary', 300, function () {
                return [
                    'total_users'      => DB::table('users')->count(),
                    'active_users'     => DB::table('users')->where('status', 1)->count(),
                    'total_movies'     => DB::table('movie_videos')->count(),
                    'total_series'     => DB::table('series')->where('series_type', 'series')->count(),
                    'total_masala'     => DB::table('series')->where('series_type', 'masala')->count(),
                    'total_episodes'   => DB::table('episodes')->count(),
                    'total_campaigns'  => DB::table('campaigns')->where('is_deleted', false)->count(),
                    'active_campaigns' => DB::table('campaigns')->where('status', 'active')->where('is_deleted', false)->count(),
                    'recent_signups'   => DB::table('users')
                        ->select('id', 'name', 'email', 'created_at', 'status')
                        ->orderBy('id', 'desc')
                        ->limit(5)
                        ->get(),
                    'recent_content'   => DB::table('movie_videos')
                        ->select('id', 'video_title as title', 'created_at', DB::raw("'Movie' as type"))
                        ->union(
                            DB::table('series')->select('id', 'series_name as title', 'created_at', 'series_type as type')
                        )
                        ->orderBy('created_at', 'desc')
                        ->limit(5)
                        ->get(),
                ];
            });
    
            return $this->sendSuccess('Dashboard summary retrieved successfully', $data);
        } catch (\Exception $e) {
            Log::error('Dashboard Summary Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve summary', 500);
        }
    }

    public function overallStats()
    {
        try {
            $data = Cache::remember('admin_overall_stats', 300, function () {
                $movieViews = DB::table('movie_videos')->sum('views');
                $episodeViews = DB::table('episodes')->sum('views');
                
                $adImpressions = DB::table('campaigns')->sum('impressions');
                $adSpent = DB::table('campaigns')->sum('spent');
        
                return [
                    'total_content_views'    => $movieViews + $episodeViews,
                    'movie_views'            => $movieViews,
                    'episode_views'          => $episodeViews,
                    'total_ad_impressions'   => $adImpressions,
                    'total_ad_spent'         => $adSpent,
                    'total_watchlisted'      => DB::table('watchlist')->count(),
                    'total_recently_watched' => DB::table('recently_watched')->count()
                ];
            });
    
            return $this->sendSuccess('Overall stats retrieved successfully', $data);
        } catch (\Exception $e) {
            Log::error('Overall Stats Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve overall stats', 500);
        }
    }

    /**
     * =========================================================================
     * MOVIES MANAGEMENT
     * =========================================================================
     */
    public function movies(Request $request)
    {
        try {
            // 💡 Modern Eloquent/Builder syntax specifically optimized for Vue/React datatables
            $query = DB::table('movie_videos');
            $movies = $this->buildDatatableQuery($query, $request, ['video_title', 'video_slug', 'video_description']);

            return $this->sendSuccess('Movies retrieved successfully', $movies);
        } catch (\Exception $e) {
            Log::error('Movies Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve movies', 500);
        }
    }

    public function storeMovies(StoreMovieRequest $request)
    {
        try {
            set_time_limit(0);
            // 💡 Atomicity: Transaction ensures zero data loss if inserts fail mid-way
            $id = DB::transaction(function () use ($request) {
                $validated = $request->validated();

                if (isset($validated['release_date']) && $validated['release_date'] !== null) {
                    if (!is_numeric($validated['release_date'])) {
                        $validated['release_date'] = strtotime($validated['release_date']);
                    } else {
                        $validated['release_date'] = (int) $validated['release_date'];
                    }
                }

                // Incorporate all other detailed fields available in the movie_videos table
                $extraFields = [
                    'actor_id', 'director_id', 'video_image_thumb', 'video_image', 
                    'trailer_url', 'video_quality', 'video_url_480', 'video_url_720', 
                    'video_url_1080', 'download_enable', 'download_url', 'subtitle_on_off', 
                    'subtitle_language1', 'subtitle_url1', 'subtitle_language2', 'subtitle_url2', 
                    'subtitle_language3', 'subtitle_url3', 'imdb_id', 'imdb_votes', 
                    'seo_title', 'seo_description', 'seo_keyword', 'content_rating', 'views'
                ];

                $disk = config('filesystems.default', 's3');

                if ($request->hasFile('video_url')) {
                    $folder = $this->getUploadFolder('movies', 'video_url');
                    $path = $request->file('video_url')->store($folder, $disk);
                    if ($path) {
                        $validated['video_url'] = Storage::disk($disk)->url($path);
                    }
                }

                foreach ($extraFields as $field) {
                    if ($request->hasFile($field)) {
                        $folder = $this->getUploadFolder('movies', $field);
                        $path = $request->file($field)->store($folder, $disk);
                        if ($path) {
                            $validated[$field] = Storage::disk($disk)->url($path);
                        }
                    } elseif ($request->has($field)) {
                        $validated[$field] = $request->input($field);
                    }
                }

                $validated['created_at'] = now();
                $validated['updated_at'] = now();
                return DB::table('movie_videos')->insertGetId($validated);
            });
            
            // 💡 Asynchronous Job: Flush API catalog cache instantly without blocking the Admin interface
            ClearApiCacheJob::dispatch();

            return $this->sendSuccess('Movie created successfully', ['id' => $id], 201);
        } catch (\Exception $e) {
            Log::error('Movie Store Error: ' . $e->getMessage());
            return $this->sendError('Failed to create movie', 500);
        }
    }

    public function showMovieDetails($id)
    {
        try {
            $movie = DB::table('movie_videos')->find($id);
            if (!$movie) {
                return $this->sendError('Movie not found', 404);
            }
            return $this->sendSuccess('Movie retrieved successfully', $movie);
        } catch (\Exception $e) {
            Log::error('Movie Show Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve movie', 500);
        }
    }

    public function updateMovieDetails(UpdateMovieRequest $request, $id)
    {
        try {
            set_time_limit(0);
            if (!DB::table('movie_videos')->where('id', $id)->exists()) {
                return $this->sendError('Movie not found', 404);
            }

            DB::transaction(function () use ($request, $id) {
                $data = $request->validated();

                if (isset($data['release_date']) && $data['release_date'] !== null) {
                    if (!is_numeric($data['release_date'])) {
                        $data['release_date'] = strtotime($data['release_date']);
                    } else {
                        $data['release_date'] = (int) $data['release_date'];
                    }
                }

                // Incorporate all other detailed fields available in the movie_videos table
                $extraFields = [
                    'actor_id', 'director_id', 'video_image_thumb', 'video_image', 
                    'trailer_url', 'video_quality', 'video_url_480', 'video_url_720', 
                    'video_url_1080', 'download_enable', 'download_url', 'subtitle_on_off', 
                    'subtitle_language1', 'subtitle_url1', 'subtitle_language2', 'subtitle_url2', 
                    'subtitle_language3', 'subtitle_url3', 'imdb_id', 'imdb_votes', 
                    'seo_title', 'seo_description', 'seo_keyword', 'content_rating', 'views'
                ];

                $disk = config('filesystems.default', 's3');

                if ($request->hasFile('video_url')) {
                    $folder = $this->getUploadFolder('movies', 'video_url');
                    $path = $request->file('video_url')->store($folder, $disk);
                    if ($path) {
                        $data['video_url'] = Storage::disk($disk)->url($path);
                    }
                }

                foreach ($extraFields as $field) {
                    if ($request->hasFile($field)) {
                        $folder = $this->getUploadFolder('movies', $field);
                        $path = $request->file($field)->store($folder, $disk);
                        if ($path) {
                            $data[$field] = Storage::disk($disk)->url($path);
                        }
                    } elseif ($request->has($field)) {
                        $data[$field] = $request->input($field);
                    }
                }

                $data['updated_at'] = now();
                DB::table('movie_videos')->where('id', $id)->update($data);
            });
            
            ClearApiCacheJob::dispatch();

            return $this->sendSuccess('Movie updated successfully');
        } catch (\Exception $e) {
            Log::error('Movie Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update movie', 500);
        }
    }

    public function destroy($id)
    {
        try {
            $deleted = DB::transaction(fn() => DB::table('movie_videos')->where('id', $id)->delete());

            if (!$deleted) {
                return $this->sendError('Movie not found', 404);
            }

            ClearApiCacheJob::dispatch();

            return $this->sendSuccess('Movie deleted successfully');
        } catch (\Exception $e) {
            Log::error('Movie Destroy Error: ' . $e->getMessage());
            return $this->sendError('Failed to delete movie', 500);
        }
    }

    /**
     * =========================================================================
     * SERIES MANAGEMENT
     * =========================================================================
     */
    public function seriesIndex(Request $request)
    {
        try {
            $query = DB::table('series')->where('series_type', 'series');
            
            $series = $this->buildDatatableQuery($query, $request, ['series_name', 'series_info', 'series_genres']);
            
            return $this->sendSuccess('Series retrieved successfully', $series);
        } catch (\Exception $e) {
            Log::error('Series Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve series', 500);
        }
    }

    public function seriesStore(Request $request)
    {
        try {
            $id = DB::transaction(function () use ($request) {
                $validated = $request->validate([
                    'series_name'    => 'required|string|max:255',
                    'series_info'    => 'nullable|string',
                    'series_genres'  => 'required|string',
                    'series_lang_id' => 'required|integer',
                    'series_access'  => 'required|string|in:Free,Premium,Rent',
                    'series_poster'  => 'nullable',
                    'status'         => 'nullable|boolean',
                ]);

                if ($request->hasFile('series_poster')) {
                    $disk = config('filesystems.default', 's3');
                    $folder = $this->getUploadFolder('series', 'series_poster');
                    $path = $request->file('series_poster')->store($folder, $disk);
                    if ($path) {
                        $validated['series_poster'] = Storage::disk($disk)->url($path);
                    }
                }

                $validated['series_type'] = 'series';
                return DB::table('series')->insertGetId($validated);
            });
            
            ClearApiCacheJob::dispatch();

            return $this->sendSuccess('Series created successfully', ['id' => $id], 201);
        } catch (\Exception $e) {
            Log::error('Series Store Error: ' . $e->getMessage());
            return $this->sendError('Failed to create series', 500);
        }
    }

    public function seriesShow($id)
    {
        try {
            $series = DB::table('series')->where('series_type', 'series')->where('id', $id)->first();
            if (!$series) return $this->sendError('Series not found', 404);
            
            $series->seasons_count = DB::table('season')->where('series_id', $id)->count();
            $series->episodes_count = DB::table('episodes')->where('episode_series_id', $id)->count();
    
            return $this->sendSuccess('Series retrieved successfully', $series);
        } catch (\Exception $e) {
            Log::error('Series Show Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve series', 500);
        }
    }

    public function seriesUpdate(Request $request, $id)
    {
        try {
            if (!DB::table('series')->where('series_type', 'series')->where('id', $id)->exists()) {
                return $this->sendError('Series not found', 404);
            }
    
            DB::transaction(function () use ($request, $id) {
                $validated = $request->validate([
                    'series_name'    => 'sometimes|required|string|max:255',
                    'series_info'    => 'nullable|string',
                    'series_genres'  => 'sometimes|required|string',
                    'series_lang_id' => 'sometimes|required|integer',
                    'series_access'  => 'sometimes|required|string|in:Free,Premium,Rent',
                    'series_poster'  => 'nullable',
                    'status'         => 'nullable|boolean',
                ]);

                if ($request->hasFile('series_poster')) {
                    $disk = config('filesystems.default', 's3');
                    $folder = $this->getUploadFolder('series', 'series_poster');
                    $path = $request->file('series_poster')->store($folder, $disk);
                    if ($path) {
                        $validated['series_poster'] = Storage::disk($disk)->url($path);
                    }
                }

                DB::table('series')->where('id', $id)->update($validated);
            });

            ClearApiCacheJob::dispatch();

            return $this->sendSuccess('Series updated successfully');
        } catch (\Exception $e) {
            Log::error('Series Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update series', 500);
        }
    }

    public function seriesDestroy($id)
    {
        try {
            $deleted = DB::transaction(fn() => DB::table('series')->where('series_type', 'series')->where('id', $id)->delete());
            if (!$deleted) return $this->sendError('Series not found', 404);
            
            ClearApiCacheJob::dispatch();
            
            return $this->sendSuccess('Series deleted successfully');
        } catch (\Exception $e) {
            Log::error('Series Destroy Error: ' . $e->getMessage());
            return $this->sendError('Failed to delete series', 500);
        }
    }

    /**
     * =========================================================================
     * MASALA (SHORTS) MANAGEMENT
     * =========================================================================
     */
    public function masalasIndex(Request $request)
    {
        try {
            $query = DB::table('series')->where('series_type', 'masala');
            
            $masalas = $this->buildDatatableQuery($query, $request, ['series_name', 'series_info', 'series_genres']);
            
            return $this->sendSuccess('Masalas retrieved successfully', $masalas);
        } catch (\Exception $e) {
            Log::error('Masalas Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve masalas', 500);
        }
    }

    public function masalaStore(Request $request)
    {
        try {
            $validated = $request->validate([
                'series_name'    => 'required|string|max:255',
                'series_info'    => 'nullable|string',
                'series_genres'  => 'required|string',
                'series_lang_id' => 'required|integer',
                'series_access'  => 'required|string|in:Free,Premium,Rent',
                'series_poster'  => 'nullable',
                'status'         => 'nullable|boolean',
            ]);

            if ($request->hasFile('series_poster')) {
                $disk = config('filesystems.default', 's3');
                $folder = $this->getUploadFolder('masala', 'series_poster');
                $path = $request->file('series_poster')->store($folder, $disk);
                if ($path) {
                    $validated['series_poster'] = Storage::disk($disk)->url($path);
                }
            }
    
            $validated['series_type'] = 'masala';
    
            $id = DB::table('series')->insertGetId($validated);
            return $this->sendSuccess('Masala created successfully', ['id' => $id], 201);
        } catch (\Exception $e) {
            Log::error('Masala Store Error: ' . $e->getMessage());
            return $this->sendError('Failed to create masala', 500);
        }
    }

    public function masalaShow($id)
    {
        try {
            $masala = DB::table('series')->where('series_type', 'masala')->where('id', $id)->first();
            if (!$masala) return $this->sendError('Masala not found', 404);
            
            $masala->seasons_count = DB::table('season')->where('series_id', $id)->count();
            $masala->episodes_count = DB::table('episodes')->where('episode_series_id', $id)->count();
    
            return $this->sendSuccess('Masala retrieved successfully', $masala);
        } catch (\Exception $e) {
            Log::error('Masala Show Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve masala', 500);
        }
    }

    public function masalaUpdate(Request $request, $id)
    {
        try {
            if (!DB::table('series')->where('series_type', 'masala')->where('id', $id)->exists()) {
                return $this->sendError('Masala not found', 404);
            }
    
            $validated = $request->validate([
                'series_name'    => 'sometimes|required|string|max:255',
                'series_info'    => 'nullable|string',
                'series_genres'  => 'sometimes|required|string',
                'series_lang_id' => 'sometimes|required|integer',
                'series_access'  => 'sometimes|required|string|in:Free,Premium,Rent',
                'series_poster'  => 'nullable',
                'status'         => 'nullable|boolean',
            ]);

            if ($request->hasFile('series_poster')) {
                $disk = config('filesystems.default', 's3');
                $folder = $this->getUploadFolder('masala', 'series_poster');
                $path = $request->file('series_poster')->store($folder, $disk);
                if ($path) {
                    $validated['series_poster'] = Storage::disk($disk)->url($path);
                }
            }
    
            DB::table('series')->where('id', $id)->update($validated);
            return $this->sendSuccess('Masala updated successfully');
        } catch (\Exception $e) {
            Log::error('Masala Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update masala', 500);
        }
    }

    public function masalaDestroy($id)
    {
        try {
            $deleted = DB::table('series')->where('series_type', 'masala')->where('id', $id)->delete();
            if (!$deleted) return $this->sendError('Masala not found', 404);
            return $this->sendSuccess('Masala deleted successfully');
        } catch (\Exception $e) {
            Log::error('Masala Destroy Error: ' . $e->getMessage());
            return $this->sendError('Failed to delete masala', 500);
        }
    }

    /**
     * =========================================================================
     * SEASONS MANAGEMENT
     * =========================================================================
     */
    public function seasonsIndex(Request $request)
    {
        try {
            $query = DB::table('season')
                ->join('series', 'season.series_id', '=', 'series.id')
                ->select('season.*', 'series.series_name', 'series.series_type');
    
            if ($request->has('series_id') && !empty($request->series_id)) {
                $query->where('season.series_id', $request->series_id);
            }
            
            $seasons = $query->orderBy('season.id', 'desc')->paginate($request->input('per_page', 15));
            return $this->sendSuccess('Seasons retrieved successfully', $seasons);
        } catch (\Exception $e) {
            Log::error('Seasons Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve seasons', 500);
        }
    }

    public function seasonsStore(Request $request)
    {
        try {
            set_time_limit(0);
            $validated = $request->validate([
                'series_id'     => 'required|integer|exists:series,id',
                'season_name'   => 'required|string|max:255',
                'season_poster' => 'nullable',
                'trailer_url'   => 'nullable',
                'status'        => 'nullable|integer',
            ]);

            $disk = config('filesystems.default', 's3');
            $seriesId = $request->input('series_id');
            $seriesType = DB::table('series')->where('id', $seriesId)->value('series_type') ?? 'series';

            if ($request->hasFile('season_poster')) {
                $folder = $this->getUploadFolder($seriesType, 'season_poster');
                $path = $request->file('season_poster')->store($folder, $disk);
                if ($path) {
                    $validated['season_poster'] = Storage::disk($disk)->url($path);
                }
            }

            if ($request->hasFile('trailer_url')) {
                $folder = $this->getUploadFolder($seriesType, 'trailer_url');
                $path = $request->file('trailer_url')->store($folder, $disk);
                if ($path) {
                    $validated['trailer_url'] = Storage::disk($disk)->url($path);
                }
            }
    
            $id = DB::table('season')->insertGetId($validated);
            return $this->sendSuccess('Season created successfully', ['id' => $id], 201);
        } catch (\Exception $e) {
            Log::error('Seasons Store Error: ' . $e->getMessage());
            return $this->sendError('Failed to create season', 500);
        }
    }

    public function seasonsShow($id)
    {
        try {
            $season = DB::table('season')->find($id);
            if (!$season) return $this->sendError('Season not found', 404);
            
            $season->episodes_count = DB::table('episodes')->where('episode_season_id', $id)->count();
    
            return $this->sendSuccess('Season retrieved successfully', $season);
        } catch (\Exception $e) {
            Log::error('Seasons Show Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve season', 500);
        }
    }

    public function seasonsUpdate(Request $request, $id)
    {
        try {
            set_time_limit(0);
            if (!DB::table('season')->where('id', $id)->exists()) {
                return $this->sendError('Season not found', 404);
            }
    
            $validated = $request->validate([
                'series_id'     => 'sometimes|required|integer|exists:series,id',
                'season_name'   => 'sometimes|required|string|max:255',
                'season_poster' => 'nullable',
                'trailer_url'   => 'nullable',
                'status'        => 'nullable|integer',
            ]);

            $disk = config('filesystems.default', 's3');
            $seriesId = $request->input('series_id') ?? DB::table('season')->where('id', $id)->value('series_id');
            $seriesType = DB::table('series')->where('id', $seriesId)->value('series_type') ?? 'series';

            if ($request->hasFile('season_poster')) {
                $folder = $this->getUploadFolder($seriesType, 'season_poster');
                $path = $request->file('season_poster')->store($folder, $disk);
                if ($path) {
                    $validated['season_poster'] = Storage::disk($disk)->url($path);
                }
            }

            if ($request->hasFile('trailer_url')) {
                $folder = $this->getUploadFolder($seriesType, 'trailer_url');
                $path = $request->file('trailer_url')->store($folder, $disk);
                if ($path) {
                    $validated['trailer_url'] = Storage::disk($disk)->url($path);
                }
            }
    
            DB::table('season')->where('id', $id)->update($validated);
            return $this->sendSuccess('Season updated successfully');
        } catch (\Exception $e) {
            Log::error('Seasons Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update season', 500);
        }
    }

    public function seasonsDestroy($id)
    {
        try {
            $deleted = DB::table('season')->where('id', $id)->delete();
            if (!$deleted) return $this->sendError('Season not found', 404);
            return $this->sendSuccess('Season deleted successfully');
        } catch (\Exception $e) {
            Log::error('Seasons Destroy Error: ' . $e->getMessage());
            return $this->sendError('Failed to delete season', 500);
        }
    }

    /**
     * =========================================================================
     * EPISODES MANAGEMENT
     * =========================================================================
     */
    public function episodesIndex(Request $request)
    {
        try {
            $query = DB::table('episodes')
                ->join('series', 'episodes.episode_series_id', '=', 'series.id')
                ->select('episodes.*', 'series.series_name');
    
            if ($request->has('series_id') && !empty($request->series_id)) {
                $query->where('episode_series_id', $request->series_id);
            }
            
            $episodes = $query->orderBy('episodes.id', 'desc')->paginate($request->input('per_page', 15));
            return $this->sendSuccess('Episodes retrieved successfully', $episodes);
        } catch (\Exception $e) {
            Log::error('Episodes Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve episodes', 500);
        }
    }

    public function episodesStore(Request $request)
    {
        try {
            set_time_limit(0);
            $validated = $request->validate([
                'episode_series_id' => 'required|integer|exists:series,id',
                'episode_season_id' => 'required|integer',
                'video_title'       => 'required|string|max:255',
                'video_slug'        => 'required|string|max:255|unique:episodes,video_slug',
                'video_access'      => 'required|string|in:Free,Premium,Rent',
                'video_type'        => 'required|string',
                'video_url'         => 'nullable',
                'status'            => 'nullable|boolean',
            ]);
    
            $id = DB::transaction(function () use ($request, $validated) {
                $extraFields = [
                    'video_image', 'video_description', 'duration', 'release_date',
                    'video_url_480', 'video_url_720', 'video_url_1080',
                    'subtitle_language1', 'subtitle_url1', 'subtitle_language2', 'subtitle_url2',
                    'subtitle_language3', 'subtitle_url3', 'download_enable', 'download_url'
                ];

                $disk = config('filesystems.default', 's3');
                $seriesId = $request->input('episode_series_id');
                $seriesType = DB::table('series')->where('id', $seriesId)->value('series_type') ?? 'series';

                if ($request->hasFile('video_url')) {
                    $folder = $this->getUploadFolder($seriesType, 'video_url');
                    $path = $request->file('video_url')->store($folder, $disk);
                    if ($path) {
                        $validated['video_url'] = Storage::disk($disk)->url($path);
                    }
                }

                foreach ($extraFields as $field) {
                    if ($request->hasFile($field)) {
                        $folder = $this->getUploadFolder($seriesType, $field);
                        $path = $request->file($field)->store($folder, $disk);
                        if ($path) {
                            $validated[$field] = Storage::disk($disk)->url($path);
                        }
                    } elseif ($request->has($field)) {
                        $validated[$field] = $request->input($field);
                    }
                }

                return DB::table('episodes')->insertGetId($validated);
            });
            return $this->sendSuccess('Episode created successfully', ['id' => $id], 201);
        } catch (\Exception $e) {
            Log::error('Episodes Store Error: ' . $e->getMessage());
            return $this->sendError('Failed to create episode', 500);
        }
    }

    public function episodesShow($id)
    {
        try {
            $episode = DB::table('episodes')
                ->join('series', 'episodes.episode_series_id', '=', 'series.id')
                ->select('episodes.*', 'series.series_name', 'series.series_type')
                ->where('episodes.id', $id)
                ->first();
                
            if (!$episode) return $this->sendError('Episode not found', 404);
            return $this->sendSuccess('Episode retrieved successfully', $episode);
        } catch (\Exception $e) {
            Log::error('Episodes Show Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve episode', 500);
        }
    }

    public function episodesUpdate(Request $request, $id)
    {
        try {
            set_time_limit(0);
            if (!DB::table('episodes')->where('id', $id)->exists()) {
                return $this->sendError('Episode not found', 404);
            }
    
            $validated = $request->validate([
                'episode_series_id' => 'sometimes|required|integer|exists:series,id',
                'episode_season_id' => 'sometimes|required|integer',
                'video_title'       => 'sometimes|required|string|max:255',
                'video_slug'        => 'sometimes|required|string|max:255|unique:episodes,video_slug,' . $id,
                'video_access'      => 'sometimes|required|string|in:Free,Premium,Rent',
                'video_type'        => 'sometimes|required|string',
                'video_url'         => 'nullable',
                'status'            => 'nullable|boolean',
            ]);
    
            DB::transaction(function () use ($request, $id, &$validated) {
                $extraFields = [
                    'video_image', 'video_description', 'duration', 'release_date',
                    'video_url_480', 'video_url_720', 'video_url_1080',
                    'subtitle_language1', 'subtitle_url1', 'subtitle_language2', 'subtitle_url2',
                    'subtitle_language3', 'subtitle_url3', 'download_enable', 'download_url'
                ];

                $disk = config('filesystems.default', 's3');
                $seriesId = $request->input('episode_series_id') ?? DB::table('episodes')->where('id', $id)->value('episode_series_id');
                $seriesType = DB::table('series')->where('id', $seriesId)->value('series_type') ?? 'series';

                if ($request->hasFile('video_url')) {
                    $folder = $this->getUploadFolder($seriesType, 'video_url');
                    $path = $request->file('video_url')->store($folder, $disk);
                    if ($path) {
                        $validated['video_url'] = Storage::disk($disk)->url($path);
                    }
                }

                foreach ($extraFields as $field) {
                    if ($request->hasFile($field)) {
                        $folder = $this->getUploadFolder($seriesType, $field);
                        $path = $request->file($field)->store($folder, $disk);
                        if ($path) {
                            $validated[$field] = Storage::disk($disk)->url($path);
                        }
                    } elseif ($request->has($field)) {
                        $validated[$field] = $request->input($field);
                    }
                }

                DB::table('episodes')->where('id', $id)->update($validated);
            });
            return $this->sendSuccess('Episode updated successfully');
        } catch (\Exception $e) {
            Log::error('Episodes Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update episode', 500);
        }
    }

    public function episodesDestroy($id)
    {
        try {
            $deleted = DB::table('episodes')->where('id', $id)->delete();
            if (!$deleted) return $this->sendError('Episode not found', 404);
            return $this->sendSuccess('Episode deleted successfully');
        } catch (\Exception $e) {
            Log::error('Episodes Destroy Error: ' . $e->getMessage());
            return $this->sendError('Failed to delete episode', 500);
        }
    }

    /**
     * =========================================================================
     * ACTORS & DIRECTORS (CAST & CREW) MANAGEMENT
     * =========================================================================
     */
    public function actorDirectorIndex(Request $request)
    {
        try {
            $query = DB::table('actor_director');
            if ($request->has('search') && !empty($request->search)) {
                $query->where('ad_name', 'like', '%' . $request->search . '%');
            }
            $castCrew = $query->orderBy('id', 'desc')->paginate($request->input('per_page', 15));
            return $this->sendSuccess('Cast & Crew retrieved successfully', $castCrew);
        } catch (\Exception $e) {
            Log::error('ActorDirector Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve Cast & Crew', 500);
        }
    }

    public function actorDirectorStore(Request $request)
    {
        try {
            $validated = $request->validate([
                'ad_name'           => 'required|string|max:255',
                'ad_image'          => $request->hasFile('ad_image') ? 'image|mimes:jpeg,png,jpg,gif,webp|max:5120' : 'nullable|string',
                'ad_type'           => 'nullable|string|max:255',
                'ad_place_of_birth' => 'nullable|string|max:255',
                'ad_birthdate'      => 'nullable|date',
                'ad_bio'            => 'nullable|string'
            ]);
            
            if (!empty($validated['ad_birthdate'])) {
                $validated['ad_birthdate'] = strtotime($validated['ad_birthdate']); 
            }

            $validated['ad_slug'] = \Illuminate\Support\Str::slug($validated['ad_name']);

            if ($request->hasFile('ad_image')) {
                $disk = config('filesystems.default', 's3');
                $folder = $this->getUploadFolder('cast-crew', 'ad_image');
                $path = $request->file('ad_image')->store($folder, $disk);
                if ($path) {
                    $validated['ad_image'] = Storage::disk($disk)->url($path);
                }
            }

            $validated['created_at'] = now();
            $validated['updated_at'] = now();

            $id = DB::table('actor_director')->insertGetId($validated);
            return $this->sendSuccess('Cast & Crew created successfully', ['id' => $id], 201);
        } catch (\Exception $e) {
            Log::error('ActorDirector Store Error: ' . $e->getMessage());
            return $this->sendError('Failed to create Cast & Crew', 500);
        }
    }

    public function actorDirectorShow($id)
    {
        try {
            $castCrew = DB::table('actor_director')->find($id);
            if (!$castCrew) return $this->sendError('Record not found', 404);
            
            if ($castCrew->ad_birthdate) {
                $castCrew->ad_birthdate_formatted = date('Y-m-d', $castCrew->ad_birthdate);
            }
            
            return $this->sendSuccess('Record retrieved successfully', $castCrew);
        } catch (\Exception $e) {
            Log::error('ActorDirector Show Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve record', 500);
        }
    }

    public function actorDirectorUpdate(Request $request, $id)
    {
        try {
            if (!DB::table('actor_director')->where('id', $id)->exists()) {
                return $this->sendError('Record not found', 404);
            }

            $validated = $request->validate([
                'ad_name'           => 'sometimes|required|string|max:255',
                'ad_image'          => $request->hasFile('ad_image') ? 'image|mimes:jpeg,png,jpg,gif,webp|max:5120' : 'nullable|string',
                'ad_type'           => 'nullable|string|max:255',
                'ad_place_of_birth' => 'nullable|string|max:255',
                'ad_birthdate'      => 'nullable|date',
                'ad_bio'            => 'nullable|string'
            ]);

            if (isset($validated['ad_birthdate'])) {
                $validated['ad_birthdate'] = strtotime($validated['ad_birthdate']);
            }

            if (isset($validated['ad_name'])) {
                $validated['ad_slug'] = \Illuminate\Support\Str::slug($validated['ad_name']);
            }

            if ($request->hasFile('ad_image')) {
                $disk = config('filesystems.default', 's3');
                $folder = $this->getUploadFolder('cast-crew', 'ad_image');
                $path = $request->file('ad_image')->store($folder, $disk);
                if ($path) {
                    $validated['ad_image'] = Storage::disk($disk)->url($path);
                }
            }

            $validated['updated_at'] = now();

            DB::table('actor_director')->where('id', $id)->update($validated);
            return $this->sendSuccess('Cast & Crew updated successfully');
        } catch (\Exception $e) {
            Log::error('ActorDirector Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update Cast & Crew', 500);
        }
    }

    public function actorDirectorDestroy($id)
    {
        try {
            $deleted = DB::table('actor_director')->where('id', $id)->delete();
            if (!$deleted) return $this->sendError('Record not found', 404);
            return $this->sendSuccess('Record deleted successfully');
        } catch (\Exception $e) {
            Log::error('ActorDirector Destroy Error: ' . $e->getMessage());
            return $this->sendError('Failed to delete record', 500);
        }
    }

    /**
     * =========================================================================
     * USERS MANAGEMENT
     * =========================================================================
     */
    public function usersIndex(Request $request)
    {
        try {
            $query = DB::table('users')->select('id', 'name', 'email', 'phone', 'status', 'created_at');
            
            $users = $this->buildDatatableQuery($query, $request, ['name', 'email', 'phone']);
            
            return $this->sendSuccess('Users retrieved successfully', $users);
        } catch (\Exception $e) {
            Log::error('Users Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve users', 500);
        }
    }

    public function usersShow($id)
    {
        try {
            $user = DB::table('users')->select('id', 'name', 'email', 'phone', 'status', 'created_at')->where('id', $id)->first();
            if (!$user) return $this->sendError('User not found', 404);
            
            $user->watchlist_count = DB::table('watchlist')->where('user_id', $id)->count();
            $user->recent_watched_count = DB::table('recently_watched')->where('user_id', $id)->count();

            return $this->sendSuccess('User retrieved successfully', $user);
        } catch (\Exception $e) {
            Log::error('Users Show Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve user', 500);
        }
    }

    public function usersToggleStatus($id)
    {
        try {
            $user = DB::table('users')->find($id);
            if (!$user) return $this->sendError('User not found', 404);
            
            $newStatus = $user->status == 1 ? 0 : 1;
            DB::table('users')->where('id', $id)->update(['status' => $newStatus]);
            
            return $this->sendSuccess("User account has been " . ($newStatus ? 'Unbanned' : 'Banned'));
        } catch (\Exception $e) {
            Log::error('Users Toggle Status Error: ' . $e->getMessage());
            return $this->sendError('Failed to update user status', 500);
        }
    }

    /**
     * =========================================================================
     * METADATA (GENRES & LANGUAGES)
     * =========================================================================
     */
    public function genresIndex()
    {
        try {
            $genres = DB::table('genres')->orderBy('genre_name', 'asc')->get();
            return $this->sendSuccess('Genres retrieved successfully', $genres);
        } catch (\Exception $e) {
            Log::error('Genres Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve genres', 500);
        }
    }

    public function genresStore(Request $request)
    {
        $validated = $request->validate([
            'genre_name' => 'required|string|max:255',
            'genre_slug' => 'required|string|max:255|unique:genres,genre_slug',
            'status'     => 'nullable|integer',
        ]);

        try {
    
            $id = DB::table('genres')->insertGetId($validated);
            return $this->sendSuccess('Genre created successfully', ['id' => $id], 201);
        } catch (\Exception $e) {
            Log::error('Genres Store Error: ' . $e->getMessage());
            return $this->sendError('Failed to create genre', 500);
        }
    }

    public function genresUpdate(Request $request, $id)
    {
        $validated = $request->validate([
            'genre_name' => 'sometimes|required|string|max:255',
            'genre_slug' => 'sometimes|required|string|max:255|unique:genres,genre_slug,' . $id,
            'status'     => 'nullable|integer',
        ]);

        try {
            if (!DB::table('genres')->where('id', $id)->exists()) {
                return $this->sendError('Genre not found', 404);
            }
    
            DB::table('genres')->where('id', $id)->update($validated);
            return $this->sendSuccess('Genre updated successfully');
        } catch (\Exception $e) {
            Log::error('Genres Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update genre', 500);
        }
    }

    public function genresDestroy($id)
    {
        try {
            $deleted = DB::table('genres')->where('id', $id)->delete();
            if (!$deleted) return $this->sendError('Genre not found', 404);
            return $this->sendSuccess('Genre deleted successfully');
        } catch (\Exception $e) {
            Log::error('Genres Destroy Error: ' . $e->getMessage());
            return $this->sendError('Failed to delete genre', 500);
        }
    }

    public function languagesIndex()
    {
        try {
            $languages = DB::table('language')->orderBy('language_name', 'asc')->get();
            return $this->sendSuccess('Languages retrieved successfully', $languages);
        } catch (\Exception $e) {
            Log::error('Languages Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve languages', 500);
        }
    }

    public function languagesStore(Request $request)
    {
        try {
            $validated = $request->validate([
                'language_name'  => 'required|string|max:60',
                'language_slug'  => 'required|string|max:255|unique:language,language_slug',
                'language_image' => $request->hasFile('language_image') ? 'image|mimes:jpeg,png,jpg,gif,webp|max:5120' : 'nullable|string',
                'status'         => 'nullable|integer',
            ]);
    
            if ($request->hasFile('language_image')) {
                $disk = config('filesystems.default', 's3');
                $folder = $this->getUploadFolder('language', 'language_image');
                $path = $request->file('language_image')->store($folder, $disk);
                if ($path) {
                    $validated['language_image'] = Storage::disk($disk)->url($path);
                }
            }

            $id = DB::table('language')->insertGetId($validated);
            return $this->sendSuccess('Language created successfully', ['id' => $id], 201);
        } catch (\Exception $e) {
            Log::error('Languages Store Error: ' . $e->getMessage());
            return $this->sendError('Failed to create language', 500);
        }
    }

    public function languagesUpdate(Request $request, $id)
    {
        try {
            if (!DB::table('language')->where('id', $id)->exists()) {
                return $this->sendError('Language not found', 404);
            }
    
            $validated = $request->validate([
                'language_name'  => 'sometimes|required|string|max:60',
                'language_slug'  => 'sometimes|required|string|max:255|unique:language,language_slug,' . $id,
                'language_image' => $request->hasFile('language_image') ? 'image|mimes:jpeg,png,jpg,gif,webp|max:5120' : 'nullable|string',
                'status'         => 'nullable|integer',
            ]);
    
            if ($request->hasFile('language_image')) {
                $disk = config('filesystems.default', 's3');
                $folder = $this->getUploadFolder('language', 'language_image');
                $path = $request->file('language_image')->store($folder, $disk);
                if ($path) {
                    $validated['language_image'] = Storage::disk($disk)->url($path);
                }
            }

            DB::table('language')->where('id', $id)->update($validated);
            return $this->sendSuccess('Language updated successfully');
        } catch (\Exception $e) {
            Log::error('Languages Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update language', 500);
        }
    }

    public function languagesDestroy($id)
    {
        try {
            $deleted = DB::table('language')->where('id', $id)->delete();
            if (!$deleted) return $this->sendError('Language not found', 404);
            return $this->sendSuccess('Language deleted successfully');
        } catch (\Exception $e) {
            Log::error('Languages Destroy Error: ' . $e->getMessage());
            return $this->sendError('Failed to delete language', 500);
        }
    }

    /**
     * =========================================================================
     * CAMPAIGNS & AD LOGS
     * =========================================================================
     */
    public function campaignsIndex(Request $request)
    {
        try {
            $query = DB::table('campaigns')
                ->leftJoin('creatives', 'campaigns.id', '=', 'creatives.campaign_id')
                ->select('campaigns.*', 'creatives.file_url as creative_url')
                ->where('campaigns.is_deleted', 0);
            
            $campaigns = $this->buildDatatableQuery($query, $request, ['name', 'category', 'status']);
            
            return $this->sendSuccess('Campaigns retrieved successfully', $campaigns);
        } catch (\Exception $e) {
            Log::error('Campaigns Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve campaigns', 500);
        }
    }

    public function campaignsStore(Request $request)
    {
        try {
            $validated = $request->validate([
                'name'           => 'required|string|max:255',
                'description'    => 'nullable|string',
                'ad_type'        => 'nullable|string|in:digital,print',
                'format'         => 'nullable|string|in:video,banner',
                'category'       => 'nullable|string|max:255',
                'budget'         => 'nullable|numeric',
                'spent'          => 'nullable|numeric',
                'cpm'            => 'nullable|numeric',
                'impressions'    => 'nullable|integer',
                'clicks'         => 'nullable|integer',
                'priority'       => 'nullable|integer',
                'daily_budget'   => 'nullable|numeric',
                'frequency_cap'  => 'nullable|integer',
                'start_date'     => 'nullable|date',
                'end_date'       => 'nullable|date',
                'skippable'      => 'nullable|boolean',
                'skip_duration'  => 'nullable|integer',
                'status'         => 'required|string|in:active,inactive',
                'creative_url'   => 'nullable|url'
            ]);

            $campaignData = array_intersect_key($validated, array_flip([
                'name', 'description', 'ad_type', 'format', 'category', 'budget', 'spent',
                'cpm', 'impressions', 'clicks', 'priority', 'daily_budget', 'frequency_cap',
                'start_date', 'end_date', 'skippable', 'skip_duration', 'status'
            ]));

            $campaignData['ad_type'] = $campaignData['ad_type'] ?? 'digital';
            $campaignData['format'] = $campaignData['format'] ?? 'video';
            $campaignData['category'] = $campaignData['category'] ?? 'General';
            $campaignData['created_at'] = now();
            $campaignData['updated_at'] = now();
            
            $id = DB::table('campaigns')->insertGetId($campaignData);

            if (!empty($validated['creative_url'])) {
                DB::table('creatives')->insert([
                    'campaign_id'   => $id,
                    'file_url'      => $validated['creative_url'],
                    'type'          => 'video',
                    'duration'      => 15,
                    'is_downloaded' => false,
                    'created_at'    => now(),
                    'updated_at'    => now()
                ]);
            }

            return $this->sendSuccess('Campaign created successfully', ['id' => $id], 201);
        } catch (\Exception $e) {
            Log::error('Campaigns Store Error: ' . $e->getMessage());
            return $this->sendError('Failed to create campaign: ' . $e->getMessage(), 500);
        }
    }

    public function campaignsUpdate(Request $request, $id)
    {
        try {
            if (!DB::table('campaigns')->where('id', $id)->exists()) {
                return $this->sendError('Campaign not found', 404);
            }

            $validated = $request->validate([
                'name'           => 'sometimes|required|string|max:255',
                'description'    => 'nullable|string',
                'ad_type'        => 'sometimes|required|string|in:digital,print',
                'format'         => 'sometimes|required|string|in:video,banner',
                'category'       => 'nullable|string|max:255',
                'budget'         => 'nullable|numeric',
                'spent'          => 'nullable|numeric',
                'cpm'            => 'nullable|numeric',
                'impressions'    => 'nullable|integer',
                'clicks'         => 'nullable|integer',
                'priority'       => 'nullable|integer',
                'daily_budget'   => 'nullable|numeric',
                'frequency_cap'  => 'nullable|integer',
                'start_date'     => 'nullable|date',
                'end_date'       => 'nullable|date',
                'skippable'      => 'nullable|boolean',
                'skip_duration'  => 'nullable|integer',
                'status'         => 'sometimes|required|string|in:active,inactive',
                'creative_url'   => 'nullable|url'
            ]);

            $campaignData = array_intersect_key($validated, array_flip([
                'name', 'description', 'ad_type', 'format', 'category', 'budget', 'spent',
                'cpm', 'impressions', 'clicks', 'priority', 'daily_budget', 'frequency_cap',
                'start_date', 'end_date', 'skippable', 'skip_duration', 'status'
            ]));
            $campaignData['updated_at'] = now();

            DB::table('campaigns')->where('id', $id)->update($campaignData);

            if (isset($validated['creative_url'])) {
                if (empty($validated['creative_url'])) {
                    DB::table('creatives')->where('campaign_id', $id)->delete();
                } else {
                    DB::table('creatives')->updateOrInsert(
                        ['campaign_id' => $id],
                        [
                            'file_url'      => $validated['creative_url'],
                            'type'          => 'video',
                            'duration'      => 15,
                            'is_downloaded' => false,
                            'updated_at'    => now()
                        ]
                    );
                }
            }

            return $this->sendSuccess('Campaign updated successfully');
        } catch (\Exception $e) {
            Log::error('Campaigns Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update campaign: ' . $e->getMessage(), 500);
        }
    }

    public function campaignsDestroy($id)
    {
        try {
            // Using soft delete for campaigns as defined by "is_deleted" schema.
            $deleted = DB::table('campaigns')->where('id', $id)->update(['is_deleted' => true, 'updated_at' => now()]);
            if (!$deleted) return $this->sendError('Campaign not found', 404);
            return $this->sendSuccess('Campaign deleted successfully');
        } catch (\Exception $e) {
            Log::error('Campaigns Destroy Error: ' . $e->getMessage());
            return $this->sendError('Failed to delete campaign', 500);
        }
    }

    public function adLogs(Request $request)
    {
        try {
            $logs = DB::table('ad_logs')
                ->join('campaigns', 'ad_logs.campaign_id', '=', 'campaigns.id')
                ->select('ad_logs.*', 'campaigns.name as campaign_name')
                ->orderBy('ad_logs.played_at', 'desc')
                ->paginate($request->input('per_page', 20));
                
            return $this->sendSuccess('Ad logs retrieved successfully', $logs);
        } catch (\Exception $e) {
            Log::error('Ad Logs Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve ad logs', 500);
        }
    }

    /**
     * =========================================================================
     * APP SETTINGS (CONFIGURATION)
     * =========================================================================
     */
    public function settingsShow()
    {
        try {
            $settings = DB::table('settings')->first();
            if ($settings) {
                // Map database columns to the fields the frontend expects
                $settings->app_name = $settings->site_name ?? '';
                $settings->app_logo = $settings->site_logo ?? '';
                $settings->app_email = $settings->site_email ?? '';
                $settings->favicon_url = $settings->site_favicon ?? '';
                $settings->facebook_url = $settings->footer_fb_link ?? '';
                $settings->twitter_url = $settings->footer_twitter_link ?? '';
                $settings->app_version = '1.0.0'; // Default fallback
            }
            return $this->sendSuccess('Settings retrieved successfully', $settings);
        } catch (\Exception $e) {
            Log::error('Settings Show Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve settings', 500);
        }
    }

    public function settingsUpdate(Request $request)
    {
        try {
            // Validate incoming settings fields from Vue frontend
            $validated = $request->validate([
                'app_name'                    => 'nullable|string|max:255',
                'app_logo'                    => 'nullable|string',
                'app_email'                   => 'nullable|email',
                'favicon_url'                 => 'nullable|string',
                'menu_shows'                  => 'nullable|boolean',
                'menu_movies'                 => 'nullable|boolean',
                'menu_sports'                 => 'nullable|boolean',
                'menu_livetv'                 => 'nullable|boolean',
                'omdb_api_key'                => 'nullable|string|max:255',
                'tmdb_api_key'                => 'nullable|string|max:255',
                'facebook_url'                => 'nullable|string|max:500',
                'twitter_url'                 => 'nullable|string|max:500',
                // Storage settings validation rules
                'storage_disk'                => 'nullable|string|in:local,s3',
                'aws_access_key_id'           => 'nullable|string|max:255',
                'aws_secret_access_key'       => 'nullable|string|max:255',
                'aws_default_region'          => 'nullable|string|max:100',
                'aws_bucket'                  => 'nullable|string|max:255',
                'aws_endpoint'                => 'nullable|string|url|max:255',
                'aws_url'                     => 'nullable|string|url|max:255',
                'aws_use_path_style_endpoint' => 'nullable|boolean',
            ]);

            // Map frontend fields to the actual database columns in the settings table
            $dbData = [];
            if (!empty($validated['app_name'])) $dbData['site_name'] = $validated['app_name'];
            if (!empty($validated['app_logo'])) $dbData['site_logo'] = $validated['app_logo'];
            if (!empty($validated['app_email'])) $dbData['site_email'] = $validated['app_email'];
            if (!empty($validated['favicon_url'])) $dbData['site_favicon'] = $validated['favicon_url'];
            
            if ($request->has('menu_shows')) $dbData['menu_shows'] = $validated['menu_shows'] ? 1 : 0;
            if ($request->has('menu_movies')) $dbData['menu_movies'] = $validated['menu_movies'] ? 1 : 0;
            if ($request->has('menu_sports')) $dbData['menu_sports'] = $validated['menu_sports'] ? 1 : 0;
            if ($request->has('menu_livetv')) $dbData['menu_livetv'] = $validated['menu_livetv'] ? 1 : 0;

            if ($request->has('omdb_api_key')) $dbData['omdb_api_key'] = $validated['omdb_api_key'];
            if ($request->has('tmdb_api_key')) $dbData['tmdb_api_key'] = $validated['tmdb_api_key'];

            if ($request->has('facebook_url')) $dbData['footer_fb_link'] = $validated['facebook_url'];
            if ($request->has('twitter_url')) $dbData['footer_twitter_link'] = $validated['twitter_url'];

            if ($request->has('storage_disk')) $dbData['storage_disk'] = $validated['storage_disk'];
            if ($request->has('aws_access_key_id')) $dbData['aws_access_key_id'] = $validated['aws_access_key_id'];
            if ($request->has('aws_secret_access_key')) $dbData['aws_secret_access_key'] = $validated['aws_secret_access_key'];
            if ($request->has('aws_default_region')) $dbData['aws_default_region'] = $validated['aws_default_region'];
            if ($request->has('aws_bucket')) $dbData['aws_bucket'] = $validated['aws_bucket'];
            if ($request->has('aws_endpoint')) $dbData['aws_endpoint'] = $validated['aws_endpoint'];
            if ($request->has('aws_url')) $dbData['aws_url'] = $validated['aws_url'];
            if ($request->has('aws_use_path_style_endpoint')) $dbData['aws_use_path_style_endpoint'] = $validated['aws_use_path_style_endpoint'] ? 1 : 0;

            if (!empty($dbData)) {
                DB::table('settings')->updateOrInsert(['id' => 1], $dbData);
            }

            // Flush settings cache keys to ensure immediate reload
            Cache::forget('web_settings');
            Cache::forget('web_settings_storage');

            return $this->sendSuccess('Settings updated successfully');
        } catch (\Exception $e) {
            Log::error('Settings Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update settings', 500);
        }
    }

    /**
     * =========================================================================
     * SLIDER MANAGEMENT
     * =========================================================================
     */
    public function slidersIndex(Request $request)
    {
        try {
            $query = DB::table('slider');
            
            $sliders = $this->buildDatatableQuery($query, $request, ['slider_title', 'slider_type', 'slider_display_on']);
            
            return $this->sendSuccess('Sliders retrieved successfully', $sliders);
        } catch (\Exception $e) {
            Log::error('Sliders Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve sliders', 500);
        }
    }

    public function slidersStore(Request $request)
    {
        try {
            $validated = $request->validate([
                'slider_title'      => 'required|string|max:255',
                'slider_type'       => 'required|string',
                'slider_post_id'    => 'nullable|integer',
                'slider_image'      => $request->hasFile('slider_image') ? 'image|mimes:jpeg,png,jpg,gif,webp|max:5120' : 'nullable|string',
                'slider_display_on' => 'nullable|string',
                'status'            => 'nullable|integer',
            ]);

            if ($request->hasFile('slider_image')) {
                $disk = config('filesystems.default', 's3');
                $path = $request->file('slider_image')->store('niox-sliders', $disk);
                $validated['slider_image'] = Storage::disk($disk)->url($path);
            }

            $id = DB::table('slider')->insertGetId($validated);
            
            ClearApiCacheJob::dispatch();

            return $this->sendSuccess('Slider created successfully', ['id' => $id], 201);
        } catch (\Exception $e) {
            Log::error('Sliders Store Error: ' . $e->getMessage());
            return $this->sendError('Failed to create slider', 500);
        }
    }

    public function slidersShow($id)
    {
        try {
            $slider = DB::table('slider')->find($id);
            if (!$slider) return $this->sendError('Slider not found', 404);
            
            return $this->sendSuccess('Slider retrieved successfully', $slider);
        } catch (\Exception $e) {
            Log::error('Sliders Show Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve slider', 500);
        }
    }

    public function slidersUpdate(Request $request, $id)
    {
        try {
            if (!DB::table('slider')->where('id', $id)->exists()) {
                return $this->sendError('Slider not found', 404);
            }

            $validated = $request->validate([
                'slider_title'      => 'sometimes|required|string|max:255',
                'slider_type'       => 'sometimes|required|string',
                'slider_post_id'    => 'nullable|integer',
                'slider_image'      => $request->hasFile('slider_image') ? 'image|mimes:jpeg,png,jpg,gif,webp|max:5120' : 'nullable|string',
                'slider_display_on' => 'nullable|string',
                'status'            => 'nullable|integer',
            ]);

            if ($request->hasFile('slider_image')) {
                $disk = config('filesystems.default', 's3');
                $path = $request->file('slider_image')->store('niox-sliders', $disk);
                $validated['slider_image'] = Storage::disk($disk)->url($path);
            }

            DB::table('slider')->where('id', $id)->update($validated);
            
            ClearApiCacheJob::dispatch();

            return $this->sendSuccess('Slider updated successfully');
        } catch (\Exception $e) {
            Log::error('Sliders Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update slider', 500);
        }
    }

    public function slidersDestroy($id)
    {
        try {
            $deleted = DB::table('slider')->where('id', $id)->delete();
            if (!$deleted) return $this->sendError('Slider not found', 404);
            
            ClearApiCacheJob::dispatch();
            
            return $this->sendSuccess('Slider deleted successfully');
        } catch (\Exception $e) {
            Log::error('Sliders Destroy Error: ' . $e->getMessage());
            return $this->sendError('Failed to delete slider', 500);
        }
    }

    /**
     * =========================================================================
     * HOME SECTIONS MANAGEMENT
     * =========================================================================
     */
    public function homeSectionsIndex(Request $request)
    {
        try {
            $query = DB::table('home_sections');
            
            $sections = $this->buildDatatableQuery($query, $request, ['section_name', 'post_type']);
            
            return $this->sendSuccess('Home Sections retrieved successfully', $sections);
        } catch (\Exception $e) {
            Log::error('HomeSections Index Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve Home Sections', 500);
        }
    }

    public function homeSectionsStore(Request $request)
    {
        try {
            $validated = $request->validate([
                'section_name' => 'required|string|max:255',
                'post_type'    => 'required|string',
                'movie_ids'    => 'nullable|string',
                'show_ids'     => 'nullable|string',
                'status'       => 'nullable|integer',
            ]);

            $id = DB::table('home_sections')->insertGetId($validated);
            
            ClearApiCacheJob::dispatch();

            return $this->sendSuccess('Home Section created successfully', ['id' => $id], 201);
        } catch (\Exception $e) {
            Log::error('HomeSections Store Error: ' . $e->getMessage());
            return $this->sendError('Failed to create Home Section', 500);
        }
    }

    public function homeSectionsShow($id)
    {
        try {
            $section = DB::table('home_sections')->find($id);
            if (!$section) return $this->sendError('Home Section not found', 404);
            
            return $this->sendSuccess('Home Section retrieved successfully', $section);
        } catch (\Exception $e) {
            Log::error('HomeSections Show Error: ' . $e->getMessage());
            return $this->sendError('Failed to retrieve Home Section', 500);
        }
    }

    public function homeSectionsUpdate(Request $request, $id)
    {
        try {
            if (!DB::table('home_sections')->where('id', $id)->exists()) {
                return $this->sendError('Home Section not found', 404);
            }

            $validated = $request->validate([
                'section_name' => 'sometimes|required|string|max:255',
                'post_type'    => 'sometimes|required|string',
                'movie_ids'    => 'nullable|string',
                'show_ids'     => 'nullable|string',
                'status'       => 'nullable|integer',
            ]);

            DB::table('home_sections')->where('id', $id)->update($validated);
            
            ClearApiCacheJob::dispatch();

            return $this->sendSuccess('Home Section updated successfully');
        } catch (\Exception $e) {
            Log::error('HomeSections Update Error: ' . $e->getMessage());
            return $this->sendError('Failed to update Home Section', 500);
        }
    }

    public function homeSectionsDestroy($id)
    {
        try {
            $deleted = DB::table('home_sections')->where('id', $id)->delete();
            if (!$deleted) return $this->sendError('Home Section not found', 404);
            
            ClearApiCacheJob::dispatch();
            
            return $this->sendSuccess('Home Section deleted successfully');
        } catch (\Exception $e) {
            Log::error('HomeSections Destroy Error: ' . $e->getMessage());
            return $this->sendError('Failed to delete Home Section', 500);
        }
    }

    /**
     * =========================================================================
     * CACHE MANAGEMENT
     * =========================================================================
     */
    public function clear_cache()
    {
        try {
            // 💡 Non-blocking Job Dispatch for massive cache environments
            ClearApiCacheJob::dispatch();

            return $this->sendSuccess('API catalog cache cleared successfully');
        } catch (\Exception $e) {
            Log::error('Cache Clear Error: ' . $e->getMessage());
            return $this->sendError('Failed to clear cache', 500);
        }
    }

    private function getUploadFolder($contentType, $fieldName)
    {
        $imagesFields = ['video_image', 'video_image_thumb', 'series_poster', 'season_poster', 'slider_image', 'ad_image', 'language_image'];
        $subtitlesFields = ['subtitle_url1', 'subtitle_url2', 'subtitle_url3'];
        $downloadsFields = ['download_url'];
        
        $prefix = 'niox-';
        if (in_array($fieldName, $imagesFields)) {
            return "{$prefix}{$contentType}/images";
        } elseif (in_array($fieldName, $subtitlesFields)) {
            return "{$prefix}{$contentType}/subtitles";
        } elseif (in_array($fieldName, $downloadsFields)) {
            return "{$prefix}{$contentType}/downloads";
        } else {
            return "{$prefix}{$contentType}/videos";
        }
    }

    public function generatePresignedUploadUrl(Request $request)
    {
        try {
            $disk = config('filesystems.default', 'local');
            
            // Fallback to standard Laravel upload if s3 is not configured or local storage is forced
            if ($disk !== 's3' || env('FORCE_LOCAL_STORAGE') === true || env('FORCE_LOCAL_STORAGE') === 'true') {
                return response()->json([
                    'use_direct_upload' => false
                ]);
            }

            $validated = $request->validate([
                'content_type'     => 'required|string|alpha_dash',
                'field_name'       => 'required|string|alpha_dash',
                'client_file_name' => 'required|string',
                'mime_type'        => 'required|string',
            ]);

            $contentType = $validated['content_type'];
            $fieldName = $validated['field_name'];
            $clientFileName = $validated['client_file_name'];
            $mimeType = $validated['mime_type'];

            // Determine correct upload folder matching the Laravel schema
            if ($contentType === 'sliders' || $contentType === 'slider') {
                $folder = 'niox-sliders';
            } else {
                $folder = $this->getUploadFolder($contentType, $fieldName);
            }

            // Extract file extension and generate a secure UUID filename
            $extension = pathinfo($clientFileName, PATHINFO_EXTENSION);
            if (empty($extension)) {
                $extension = match ($mimeType) {
                    'video/mp4' => 'mp4',
                    'video/webm' => 'webm',
                    'video/x-matroska' => 'mkv',
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'image/gif' => 'gif',
                    'image/webp' => 'webp',
                    'text/vtt' => 'vtt',
                    'application/x-subrip' => 'srt',
                    default => 'bin',
                };
            }
            
            $fileName = \Illuminate\Support\Str::uuid() . '.' . $extension;
            $key = $folder . '/' . $fileName;

            $s3Disk = Storage::disk('s3');
            $client = $s3Disk->getClient();
            $bucket = config('filesystems.disks.s3.bucket');

            $command = $client->getCommand('PutObject', [
                'Bucket' => $bucket,
                'Key' => $key,
                'ContentType' => $mimeType,
            ]);

            // Create a PUT presigned request valid for 60 minutes
            $presignedRequest = $client->createPresignedRequest($command, '+60 minutes');
            $uploadUrl = (string) $presignedRequest->getUri();
            $publicUrl = $s3Disk->url($key);

            return response()->json([
                'use_direct_upload' => true,
                'upload_url'        => $uploadUrl,
                'public_url'        => $publicUrl,
                'key'               => $key,
            ]);
        } catch (\Exception $e) {
            Log::error('[PresignedURL] Generation failed: ' . $e->getMessage());
            return response()->json([
                'use_direct_upload' => false,
                'error'             => 'Failed to generate upload URL: ' . $e->getMessage()
            ], 500);
        }
    }
}
