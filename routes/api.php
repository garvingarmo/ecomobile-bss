<?php

use App\Http\Controllers\Api\V1\PingController;
use App\Http\Middleware\VerifyChannelSignature;
use Illuminate\Support\Facades\Route;

/*
| BSS API, called by the dealer portal, My Account and self-activation. Every route is signed (see
| App\Channels\Signature). Answers are plain JSON with neutral words: never an aggregator's name or field names.
*/

Route::prefix('v1')->middleware([VerifyChannelSignature::class, 'throttle:api'])->group(function () {
    Route::get('ping', PingController::class);
});
