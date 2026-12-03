<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Lets a channel check that its key and signing work. */
class PingController
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'channel' => $request->attributes->get('channel')->code,
            'time' => now()->toIso8601String(),
        ]);
    }
}
