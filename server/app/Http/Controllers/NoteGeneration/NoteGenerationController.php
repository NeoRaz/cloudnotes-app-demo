<?php

namespace App\Http\Controllers\NoteGeneration;

use App\Http\Controllers\Controller;
use App\Services\NoteGeneration\NoteGenerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NoteGenerationController extends Controller
{
    public function __construct(protected NoteGenerationService $service)
    {
    }

    public function latest(Request $request): JsonResponse
    {
        if (!config('services.ai.enabled')) {
            return response()->json(['error' => 'AI features are disabled'], 403);
        }

        $batch = $this->service->latestBatchForUser($request->user()->id);
        return response()->json(successResponse($batch));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (!config('services.ai.enabled')) {
            return response()->json(['error' => 'AI features are disabled'], 403);
        }

        $batch = $this->service->findBatchForUser($id, $request->user()->id);
        if (!$batch) {
            return response()->json(['error' => 'Batch not found'], 404);
        }

        return response()->json(successResponse($batch));
    }

    public function store(Request $request): JsonResponse
    {
        if (!config('services.ai.enabled')) {
            return response()->json(['error' => 'AI features are disabled'], 403);
        }

        $data = $request->validate([
            'documents' => 'required|array|min:1',
            'documents.*' => 'required|file|mimes:pdf|max:20480',
        ]);

        $batch = $this->service->generateBatch($request->user()->id, $data['documents']);
        return response()->json(successResponse($batch));
    }

    public function updateDraft(Request $request, int $id): JsonResponse
    {
        if (!config('services.ai.enabled')) {
            return response()->json(['error' => 'AI features are disabled'], 403);
        }

        $data = $request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|string',
            'summary' => 'sometimes|string',
            'topics' => 'sometimes|array',
            'keywords' => 'sometimes|array',
            'tags' => 'sometimes|array',
            'source_excerpt' => 'sometimes|nullable|string',
            'control_family' => 'sometimes|nullable|string|max:32',
            'control_code' => 'sometimes|nullable|string|max:64',
            'confidence' => 'sometimes|nullable|numeric|min:0|max:1',
            'is_selected' => 'sometimes|boolean',
        ]);

        $draft = $this->service->updateDraft($id, $request->user()->id, $data);
        return response()->json(successResponse($draft));
    }

    public function approveDraft(Request $request, int $id): JsonResponse
    {
        if (!config('services.ai.enabled')) {
            return response()->json(['error' => 'AI features are disabled'], 403);
        }

        $note = $this->service->approveDraft($id, $request->user()->id);
        return response()->json(successResponse($note));
    }

    public function rejectDraft(Request $request, int $id): JsonResponse
    {
        if (!config('services.ai.enabled')) {
            return response()->json(['error' => 'AI features are disabled'], 403);
        }

        $draft = $this->service->rejectDraft($id, $request->user()->id);

        return response()->json(successResponse($draft));
    }

    public function approveSelected(Request $request, int $id): JsonResponse
    {
        if (!config('services.ai.enabled')) {
            return response()->json(['error' => 'AI features are disabled'], 403);
        }

        $data = $request->validate([
            'draft_ids' => 'required|array|min:1',
            'draft_ids.*' => 'integer',
        ]);

        $notes = $this->service->approveSelected($id, $request->user()->id, $data['draft_ids']);
        return response()->json(successResponse($notes));
    }

    public function rejectSelected(Request $request, int $id): JsonResponse
    {
        if (!config('services.ai.enabled')) {
            return response()->json(['error' => 'AI features are disabled'], 403);
        }

        $data = $request->validate([
            'draft_ids' => 'required|array|min:1',
            'draft_ids.*' => 'integer',
        ]);

        $drafts = $this->service->rejectSelected($id, $request->user()->id, $data['draft_ids']);
        return response()->json(successResponse($drafts));
    }
}
