<?php

namespace App\Http\Controllers\ProcessingTask;

use App\Http\Controllers\Controller;
use App\Models\ProcessingTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProcessingTaskController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if (!config('services.ai.enabled')) {
            return response()->json(['error' => 'AI features are disabled'], 403);
        }

        $limit = (int) $request->input('limit', 20);
        $limit = max(1, min(50, $limit));

        $tasks = ProcessingTask::recentForUser($request->user()->id, $limit);

        return response()->json(successResponse($tasks));
    }
}
