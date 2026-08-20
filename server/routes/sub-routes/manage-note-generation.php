<?php

use App\Http\Controllers\NoteGeneration\NoteGenerationController;

Route::prefix('note-generation')->group(function () {
    Route::get('/latest', [NoteGenerationController::class, 'latest'])->name('note-generation.latest');
    Route::get('/{id}', [NoteGenerationController::class, 'show'])->name('note-generation.show');
    Route::post('/', [NoteGenerationController::class, 'store'])->name('note-generation.store');
    Route::patch('/drafts/{id}', [NoteGenerationController::class, 'updateDraft'])->name('note-generation.drafts.update');
    Route::post('/drafts/{id}/approve', [NoteGenerationController::class, 'approveDraft'])->name('note-generation.drafts.approve');
    Route::post('/drafts/{id}/reject', [NoteGenerationController::class, 'rejectDraft'])->name('note-generation.drafts.reject');
    Route::post('/{id}/approve-selected', [NoteGenerationController::class, 'approveSelected'])->name('note-generation.approve-selected');
    Route::post('/{id}/reject-selected', [NoteGenerationController::class, 'rejectSelected'])->name('note-generation.reject-selected');
});
