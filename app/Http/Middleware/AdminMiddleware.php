<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Models\Admin;

class AdminMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Ensure the authenticated user is an instance of the Admin model
        if (!$request->user() instanceof Admin) {
            return response()->json(['message' => 'Unauthorized access'], 403);
        }

        return $next($request);
    }
}