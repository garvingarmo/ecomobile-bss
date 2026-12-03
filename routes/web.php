<?php

use App\Http\Controllers\Staff\AuthController;
use App\Http\Controllers\Staff\CallController;
use App\Http\Controllers\Staff\HomeController;
use App\Http\Controllers\Staff\InventoryController;
use App\Http\Controllers\Staff\SimController;
use Illuminate\Support\Facades\Route;

/*
| The BSS staff site (EcoMobile staff only). Sign-in: password + two-factor code. The API is in routes/api.php;
| the health check is /up.
*/

Route::get('/login', [AuthController::class, 'showLogin'])->name('staff.login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:20,1')->name('staff.login.post');
Route::get('/login/code', [AuthController::class, 'showTwoFactor'])->name('staff.2fa');
Route::post('/login/code', [AuthController::class, 'twoFactor'])->middleware('throttle:20,1')->name('staff.2fa.post');
Route::get('/login/setup', [AuthController::class, 'showSetup'])->name('staff.2fa.setup');
Route::post('/login/setup', [AuthController::class, 'setup'])->middleware('throttle:20,1')->name('staff.2fa.setup.post');

Route::middleware(['auth', 'staff'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('staff.logout');
    Route::get('/password', [AuthController::class, 'showPassword'])->name('staff.password');
    Route::post('/password', [AuthController::class, 'savePassword'])->name('staff.password.save');

    Route::get('/', [HomeController::class, 'home'])->name('staff.home');
    Route::get('/health', [HomeController::class, 'health'])->name('staff.health');

    Route::get('/sims/lookup', [SimController::class, 'lookupForm'])->name('staff.sims.lookup');
    Route::post('/sims/lookup', [SimController::class, 'lookup'])->middleware('throttle:30,1')->name('staff.sims.lookup.post');

    Route::middleware('staff.role:csr')->group(function () {
        Route::get('/sims/codes', [SimController::class, 'codesForm'])->name('staff.sims.codes');
        Route::post('/sims/codes', [SimController::class, 'codes'])->middleware('throttle:20,1')->name('staff.sims.codes.post');
    });

    Route::middleware('staff.role:csr,inventory')->group(function () {
        Route::get('/inventory', [InventoryController::class, 'index'])->name('staff.inventory');
    });
    Route::middleware('staff.role:inventory')->group(function () {
        Route::get('/inventory/import', [InventoryController::class, 'importForm'])->name('staff.inventory.import');
        Route::post('/inventory/import', [InventoryController::class, 'check'])->name('staff.inventory.check');
        Route::post('/inventory/import/apply', [InventoryController::class, 'apply'])->name('staff.inventory.apply');
        Route::post('/inventory/import/cancel', [InventoryController::class, 'cancel'])->name('staff.inventory.cancel');
    });

    Route::middleware('staff.role:csr')->group(function () {
        Route::get('/calls', [CallController::class, 'index'])->name('staff.calls');
        Route::get('/calls/{call}', [CallController::class, 'show'])->whereNumber('call')->name('staff.calls.show');
    });
    Route::middleware('staff.role:admin')->group(function () {
        Route::post('/calls/{call}/full', [CallController::class, 'full'])->whereNumber('call')->name('staff.calls.full');
    });
});
