<?php

use App\Http\Controllers\Api\AdminApiController;
use App\Http\Middleware\AdminMiddleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('api')
    ->prefix('admin/api/v1')
    ->controller(AdminApiController::class)
    ->group(function () {
        // Public Admin Routes
        Route::post('login', 'login');

        // Protected Admin Routes
        Route::middleware(['auth:sanctum', AdminMiddleware::class])->group(function () {
            Route::post('logout', 'logout');
            Route::post('clear-cache', 'clear_cache');

            // Dashboard & Settings
            Route::get('dashboard', 'summary');
            Route::get('reports/stats', 'overallStats');
            Route::get('settings', 'settingsShow');
            Route::put('settings', 'settingsUpdate');
            Route::post('storage/presigned-url', 'generatePresignedUploadUrl');

            // Movies
            Route::get('movies', 'movies');
            Route::post('movies', 'storeMovies');
            Route::get('movies/{id}', 'showMovieDetails');
            Route::put('movies/{id}', 'updateMovieDetails');
            Route::delete('movies/{id}', 'destroy');

            // Series
            Route::get('series', 'seriesIndex');
            Route::post('series', 'seriesStore');
            Route::get('series/{id}', 'seriesShow');
            Route::put('series/{id}', 'seriesUpdate');
            Route::delete('series/{id}', 'seriesDestroy');

            // Masalas (Shorts)
            Route::get('masalas', 'masalasIndex');
            Route::post('masalas', 'masalaStore');
            Route::get('masalas/{id}', 'masalaShow');
            Route::put('masalas/{id}', 'masalaUpdate');
            Route::delete('masalas/{id}', 'masalaDestroy');

            // Seasons
            Route::get('seasons', 'seasonsIndex');
            Route::post('seasons', 'seasonsStore');
            Route::get('seasons/{id}', 'seasonsShow');
            Route::put('seasons/{id}', 'seasonsUpdate');
            Route::delete('seasons/{id}', 'seasonsDestroy');

            // Episodes
            Route::get('episodes', 'episodesIndex');
            Route::post('episodes', 'episodesStore');
            Route::get('episodes/{id}', 'episodesShow');
            Route::put('episodes/{id}', 'episodesUpdate');
            Route::delete('episodes/{id}', 'episodesDestroy');

            // Cast & Crew
            Route::get('cast-crew', 'actorDirectorIndex');
            Route::post('cast-crew', 'actorDirectorStore');
            Route::get('cast-crew/{id}', 'actorDirectorShow');
            Route::put('cast-crew/{id}', 'actorDirectorUpdate');
            Route::delete('cast-crew/{id}', 'actorDirectorDestroy');

            // Users
            Route::get('users', 'usersIndex');
            Route::get('users/{id}', 'usersShow');
            Route::post('users/{id}/toggle-status', 'usersToggleStatus');

            // Metadata (Genres & Languages)
            Route::get('genres', 'genresIndex');
            Route::post('genres', 'genresStore');
            Route::put('genres/{id}', 'genresUpdate');
            Route::delete('genres/{id}', 'genresDestroy');
            
            Route::get('languages', 'languagesIndex');
            Route::post('languages', 'languagesStore');
            Route::put('languages/{id}', 'languagesUpdate');
            Route::delete('languages/{id}', 'languagesDestroy');

            // Campaigns & Ads
            Route::get('campaigns', 'campaignsIndex');
            Route::post('campaigns', 'campaignsStore');
            Route::put('campaigns/{id}', 'campaignsUpdate');
            Route::delete('campaigns/{id}', 'campaignsDestroy');
            Route::get('ad-logs', 'adLogs');

            // Sliders
            Route::get('sliders', 'slidersIndex');
            Route::post('sliders', 'slidersStore');
            Route::get('sliders/{id}', 'slidersShow');
            Route::put('sliders/{id}', 'slidersUpdate');
            Route::delete('sliders/{id}', 'slidersDestroy');

            // Home Sections
            Route::get('home-sections', 'homeSectionsIndex');
            Route::post('home-sections', 'homeSectionsStore');
            Route::get('home-sections/{id}', 'homeSectionsShow');
            Route::put('home-sections/{id}', 'homeSectionsUpdate');
            Route::delete('home-sections/{id}', 'homeSectionsDestroy');
        });
    });