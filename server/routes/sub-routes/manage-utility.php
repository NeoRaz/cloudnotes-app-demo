<?php

use App\Http\Controllers\Utility\StatusController;

Route::prefix('utility')->group(function () {
    Route::get('/all-statuses', [StatusController::class, 'allStatuses'])->name('utility.all-statuses');
});
