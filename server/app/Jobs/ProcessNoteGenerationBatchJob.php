<?php

namespace App\Jobs;

use App\Models\NoteGenerationBatch;
use App\Models\ProcessingTask;
use App\Services\NoteGeneration\NoteGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessNoteGenerationBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 1800;

    public function __construct(
        public int $batchId,
        public int $userId,
        public int $processingTaskId,
    ) {
    }

    public function handle(NoteGenerationService $service): void
    {
        if (!config('services.ai.enabled')) {
            Log::info('ProcessNoteGenerationBatchJob: AI features disabled, skipping batch processing');
            return;
        }

        try {
            $service->processBatch($this->batchId, $this->userId, $this->processingTaskId);
        } catch (\Throwable $e) {
            Log::error('ProcessNoteGenerationBatchJob: batch processing failed', [
                'batch_id' => $this->batchId,
                'user_id' => $this->userId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        NoteGenerationBatch::query()
            ->whereKey($this->batchId)
            ->update(['status' => 'failed']);

        ProcessingTask::query()
            ->find($this->processingTaskId)
            ?->markFailed('Note generation failed. Please try uploading the document again.', [
                'error' => $exception->getMessage(),
            ]);
    }
}
