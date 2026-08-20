<?php

use App\Http\Controllers\ProcessingTask\ProcessingTaskController;

Route::prefix('processing-tasks')->group(function () {
    Route::get('/', [ProcessingTaskController::class, 'index'])->name('processing-tasks.index');
});
