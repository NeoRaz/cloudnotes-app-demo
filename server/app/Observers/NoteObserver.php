<?php

namespace App\Observers;

use App\Jobs\EmbedNoteJob;
use App\Jobs\RefreshRelatedNoteSuggestionsJob;
use App\Models\Note;
use App\Models\NoteInsight;
use App\Models\NoteRelationship;
use App\Models\ProcessingTask;
use App\Models\NoteVector;

class NoteObserver
{
    /**
     * Dispatch embedding job when a note is created.
     */
    public function created(Note $note): void
    {
        if (config('services.ai.enabled')) {
            $task = ProcessingTask::createTask([
                'user_id' => $note->user_id,
                'type' => 'note_enrichment',
                'status' => 'queued',
                'progress' => 0,
                'message' => 'Queued note enrichment',
                'related_type' => 'note',
                'related_id' => $note->id,
                'note_id' => $note->id,
                'metadata' => [
                    'source' => 'note_observer',
                    'event' => 'created',
                ],
            ]);

            EmbedNoteJob::dispatch($note->id, $task->id);
        }
    }

    /**
     * Dispatch embedding job when a content-bearing note field changes.
     */
    public function updated(Note $note): void
    {
        if (
            config('services.ai.enabled') &&
            $note->wasChanged(['title', 'description', 'attachment_path', 'attachment_name'])
        ) {
            $task = ProcessingTask::createTask([
                'user_id' => $note->user_id,
                'type' => 'note_enrichment',
                'status' => 'queued',
                'progress' => 0,
                'message' => 'Queued note enrichment',
                'related_type' => 'note',
                'related_id' => $note->id,
                'note_id' => $note->id,
                'metadata' => [
                    'source' => 'note_observer',
                    'event' => 'updated',
                ],
            ]);

            EmbedNoteJob::dispatch($note->id, $task->id);
        }
    }

    /**
     * Remove vectors when a note is deleted.
     */
    public function deleted(Note $note): void
    {
        NoteVector::deleteForNote($note->id);
        NoteInsight::deleteForNote($note->id);
        NoteRelationship::deleteForNote($note->id);

        if (config('services.ai.enabled') && $note->user_id) {
            $task = ProcessingTask::createTask([
                'user_id' => $note->user_id,
                'type' => 'related_notes_refresh',
                'status' => 'queued',
                'progress' => 0,
                'message' => 'Queued related notes refresh',
                'related_type' => 'note',
                'related_id' => $note->id,
                'note_id' => $note->id,
                'metadata' => [
                    'source' => 'note_observer',
                    'event' => 'deleted',
                ],
            ]);

            RefreshRelatedNoteSuggestionsJob::dispatch($note->user_id, $task->id);
        }
    }

}
