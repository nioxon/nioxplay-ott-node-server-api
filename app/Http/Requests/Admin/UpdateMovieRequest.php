<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateMovieRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules()
    {
        // In `Route::apiResource('movies', ...)` the route parameter is named 'movie'
        $movieId = $this->route('id') ?? $this->route('movie');

        return [
            'video_title'       => 'sometimes|required|string|max:255',
            'video_slug'        => 'sometimes|required|string|max:255|unique:movie_videos,video_slug,' . $movieId,
            'video_description' => 'nullable|string',
            'video_access'      => 'sometimes|required|string|in:Free,Premium,Rent',
            'movie_lang_id'     => 'sometimes|required|integer',
            'movie_genre_id'    => 'sometimes|required|string',
            'duration'          => 'nullable|string',
            'release_date'      => 'nullable',
            'imdb_rating'       => 'nullable|numeric',
            'video_type'        => 'sometimes|required|string',
            'video_url'         => 'nullable',
            'status'            => 'nullable|boolean',
            'upcoming'          => 'nullable|boolean',
        ];
    }
}