<?php

namespace App\Traits;

trait ApiResponseTrait
{
    /**
     * Standardize successful responses.
     */
    protected function sendSuccess($message, $data = [], $code = 200)
    {
        return response()->json([
            'status'  => true,
            'message' => $message,
            'data'    => $data
        ], $code);
    }

    /**
     * Standardize error responses.
     */
    protected function sendError($message, $code = 404, $errors = [])
    {
        $response = [
            'status'  => false,
            'message' => $message,
        ];

        if (!empty($errors)) {
            $response['errors'] = $errors;
        }

        return response()->json($response, $code);
    }
}
