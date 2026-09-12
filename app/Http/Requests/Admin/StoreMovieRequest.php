<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StoreMovieRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * Authorization is already handled via AdminMiddleware.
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
        return [
            'video_title'       => 'required|string|max:255',
            'video_slug'        => 'required|string|max:255|unique:movie_videos,video_slug',
            'video_description' => 'nullable|string',
            'video_access'      => 'required|string|in:Free,Premium,Rent',
            'movie_lang_id'     => 'required|integer',
            'movie_genre_id'    => 'required|string',
            'duration'          => 'nullable|string',
            'release_date'      => 'nullable', // Stored as timestamp
            'imdb_rating'       => 'nullable|numeric',
            'video_type'        => 'required|string', // e.g. Local, URL, Youtube
            'video_url'         => 'nullable',
            'status'            => 'nullable|boolean',
            'upcoming'          => 'nullable|boolean',
        ];
    }
}