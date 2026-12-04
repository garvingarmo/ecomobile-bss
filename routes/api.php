<?php

use App\Http\Controllers\Api\V1\PingController;
use App\Http\Controllers\Api\V1\PlanController;
use App\Http\Controllers\Api\V1\SimController;
use App\Http\Middleware\VerifyChannelSignature;
use Illuminate\Support\Facades\Route;

/*
| BSS API, called by the dealer portal, My Account and self-activation. Every route is signed (see
| App\Channels\Signature). Answers are plain JSON with neutral words: never an aggregator's name or field names.
*/

Route::prefix('v1')->middleware([VerifyChannelSignature::class, 'throttle:api'])->group(function () {
    Route::get('ping', PingController::class);
    Route::get('sims/{iccid}', [SimController::class, 'show'])->where('iccid', '[0-9 -]{18,30}');
    Route::get('plans', [PlanController::class, 'index']);
    Route::get('plans/{plan:code}', [PlanController::class, 'show']);
});
