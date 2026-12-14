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
    Route::get('plans/sync', [PlanController::class, 'sync']);
    Route::get('plans/{plan:code}', [PlanController::class, 'show']);

    // Dealer portal (docs/api-v1.md, Dec 8 2026): checks, orders, lines.
    Route::post('checks/sim', [\App\Http\Controllers\Api\V1\CheckController::class, 'sim']);
    Route::post('checks/device', [\App\Http\Controllers\Api\V1\CheckController::class, 'device']);
    Route::post('checks/port', [\App\Http\Controllers\Api\V1\CheckController::class, 'port']);
    Route::post('orders', [\App\Http\Controllers\Api\V1\OrderController::class, 'store']);
    Route::get('orders', [\App\Http\Controllers\Api\V1\OrderController::class, 'index']);
    Route::get('orders/{order}', [\App\Http\Controllers\Api\V1\OrderController::class, 'show'])->whereNumber('order');
    Route::get('accounts/{account}', [\App\Http\Controllers\Api\V1\AccountController::class, 'show'])->where('account', '([Ee][Mm])?[0-9]{4,12}');
    Route::get('lines/by-enrollment/{id}', [\App\Http\Controllers\Api\V1\LineController::class, 'byEnrollment'])->where('id', '[A-Za-z0-9]{3,20}');
    Route::get('lines/by-sim/{iccid}', [\App\Http\Controllers\Api\V1\LineController::class, 'bySim'])->where('iccid', '[0-9]{18,22}[Ff]?');
    Route::get('lines/{number}', [\App\Http\Controllers\Api\V1\LineController::class, 'show'])->where('number', '[0-9() +-]{10,20}');
    Route::get('lines/{number}/esim', [\App\Http\Controllers\Api\V1\LineController::class, 'esim'])->where('number', '[0-9() +-]{10,20}');
    Route::post('lines/{number}/port/fix', [\App\Http\Controllers\Api\V1\LineController::class, 'portFix'])->where('number', '[0-9() +-]{10,20}');
    Route::post('lines/{number}/port/cancel', [\App\Http\Controllers\Api\V1\LineController::class, 'portCancel'])->where('number', '[0-9() +-]{10,20}');
    Route::post('lines/{number}/top-ups', [\App\Http\Controllers\Api\V1\LineController::class, 'addTopup'])->where('number', '[0-9() +-]{10,20}');
    Route::post('lines/{number}/top-up', [\App\Http\Controllers\Api\V1\LineController::class, 'topUp'])->where('number', '[0-9() +-]{10,20}');
});
