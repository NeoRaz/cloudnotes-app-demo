<?php

namespace App\Http\Controllers\Note;

use App\Jobs\RefreshRelatedNoteSuggestionsJob;
use App\Services\Note\NoteService;
use App\Services\Storage\FileStorageService;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;

class NoteController extends Controller
{
    protected $service;
    protected $storage;

    public function __construct(NoteService $service, FileStorageService $storage)
    {
        $this->service = $service;
        $this->storage = $storage;
    }

    public function allUserNotes(Request $request)
    {
        $userId = $request->user()->id;
        $result = $this->service->allUserNotes($userId);
        return response(successResponse($result));
    }

    public function show(Request $request, int $id)
    {
        $userId = $request->user()->id;
        $note = $this->service->findForUser($id, $userId);

        if (!$note) {
            return response()->json(['error' => 'Note not found'], 404);
        }

        return response(successResponse($note));
    }

    public function graph(Request $request, int $id)
    {
        $userId = $request->user()->id;

        if (!config('services.ai.enabled')) {
            return response()->json(['error' => 'AI features are disabled'], 403);
        }

        $graph = $this->service->graphForUser($id, $userId);
        return response(successResponse($graph));
    }

    public function pinRelationship(Request $request, int $sourceId, int $targetId)
    {
        return $this->setRelationshipPinState($request, $sourceId, $targetId, true);
    }

    public function unpinRelationship(Request $request, int $sourceId, int $targetId)
    {
        return $this->setRelationshipPinState($request, $sourceId, $targetId, false);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status_id' => 'nullable|exists:statuses,id',
            'is_pinned' => 'boolean',
            'due_date' => 'nullable|date',
            'attachment' => 'nullable|file|mimes:pdf|max:10240', // Max 10MB
        ]);

        $userId = $request->user()->id;
        $result = $this->service->create($data, $userId, $request->file('attachment'));
        return response(successResponse($result));
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status_id' => 'nullable|exists:statuses,id',
            'is_pinned' => 'boolean',
            'due_date' => 'nullable|date',
            'attachment' => 'nullable|file|mimes:pdf|max:10240',
            'delete_attachment' => 'nullable|boolean',
        ]);

        $result = $this->service->update($id, $data, $request->file('attachment'));
        return response(successResponse($result));
    }

    public function destroy(int $id)
    {
        $result = $this->service->delete($id);
        return response(successResponse($result));
    }

    private function setRelationshipPinState(Request $request, int $sourceId, int $targetId, bool $pinned)
    {
        $userId = $request->user()->id;

        if (!config('services.ai.enabled')) {
            return response()->json(['error' => 'AI features are disabled'], 403);
        }

        $this->service->setRelationshipPinStatus($sourceId, $targetId, $userId, $pinned);

        if ($userId) {
            RefreshRelatedNoteSuggestionsJob::dispatch($userId);
        }

        return response(successResponse([
            'source_note_id' => $sourceId,
            'target_note_id' => $targetId,
            'is_pinned' => $pinned,
        ]));
    }

    public function download(Request $request, int $id)
    {
        $userId = $request->user()->id;
        $note = $this->service->findForUser($id, $userId);

        if (!$note || !$note->attachment_path) {
            return response()->json(['error' => 'File not found'], 404);
        }

        if (!$this->storage->exists($note->attachment_path)) {
            return response()->json(['error' => 'File missing from storage'], 404);
        }

        return $this->storage->download(
            $note->attachment_path,
            $note->attachment_name ?? 'document.pdf'
        );
    }
}
