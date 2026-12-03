<?php

use App\Http\Controllers\Staff\InventoryController;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

// Uploaded SIM files (they hold SIM codes) left behind by an import that was never finished: delete after a day.
Schedule::call(function () {
    $disk = Storage::disk('local');
    foreach ($disk->files(InventoryController::UPLOAD_DIR) as $file) {
        if ($disk->lastModified($file) < now()->subDay()->getTimestamp()) {
            $disk->delete($file);
        }
    }
})->hourly()->name('delete-old-sim-uploads')->withoutOverlapping();
