<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiService
{
    protected string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('services.ai.base_url', 'http://ai:8000'), '/');
    }

    private function assertEnabled(): void
    {
        if (!config('services.ai.enabled')) {
            throw new \RuntimeException('AI features are disabled.');
        }
    }

    /**
     * Embed one or more text strings.
     * Returns an array of float arrays.
     */
    public function embed(array $inputs): array
    {
        $this->assertEnabled();

        $response = Http::timeout(120)->post("{$this->baseUrl}/embed", [
            'input' => $inputs,
        ]);

        if ($response->failed()) {
            Log::error('AI embed failed', ['status' => $response->status(), 'body' => $response->body()]);
            throw new \RuntimeException("AI embed request failed: " . $response->body());
        }

        return $response->json('embeddings', []);
    }

    /**
     * Generate summary/tags/topics/keywords for a note.
     */
    public function enrichNote(string $title, string $content, bool $suggestTitle = false): array
    {
        $this->assertEnabled();

        $response = Http::timeout(300)->post("{$this->baseUrl}/note-enrichment", [
            'title' => $title,
            'content' => $content,
            'suggest_title' => $suggestTitle,
        ]);

        if ($response->failed()) {
            Log::error('AI note enrichment failed', ['status' => $response->status(), 'body' => $response->body()]);
            throw new \RuntimeException("AI note enrichment request failed: " . $response->body());
        }

        return $response->json();
    }

    public function planSemanticSections(array $units, int $maxSections = 8): array
    {
        $this->assertEnabled();
        $response = Http::timeout(300)->post("{$this->baseUrl}/semantic-plan", [
            'units' => $units,
            'max_sections' => $maxSections,
        ]);
        if ($response->failed()) {
            throw new \RuntimeException('AI semantic planning request failed: ' . $response->body());
        }
        return $response->json('sections', []);
    }

    /**
     * Generate a structured text response from a prompt.
     */
    public function generate(string $prompt, int $maxTokens = 2048, float $temperature = 0.2, ?string $model = null): string
    {
        $this->assertEnabled();

        $payload = [
            'prompt' => $prompt,
            'max_tokens' => $maxTokens,
            'temperature' => $temperature,
        ];

        if ($model !== null) {
            $payload['model'] = $model;
        }

        $response = Http::timeout(300)->post("{$this->baseUrl}/generate", $payload);

        if ($response->failed()) {
            Log::error('AI generate failed', ['status' => $response->status(), 'body' => $response->body()]);
            throw new \RuntimeException("AI generate request failed: " . $response->body());
        }

        return (string) $response->json('text', '');
    }

    /**
     * Full RAG pipeline: embed question → retrieve chunks → generate answer.
     */
    public function ask(string $question, int $limit = 5, ?int $userId = null, array $meta = [], array $history = []): array
    {
        $this->assertEnabled();

        $payload = [
            'question' => $question,
            'limit'    => $limit,
            'history'  => $history,
        ];

        if ($userId !== null) {
            $payload['user_id'] = $userId;
        }

        if (!empty($meta)) {
            $payload['meta'] = $meta;
        }

        $response = Http::timeout(300)->post("{$this->baseUrl}/ask", $payload);

        if ($response->failed()) {
            Log::error('AI ask failed', ['status' => $response->status(), 'body' => $response->body()]);
            throw new \RuntimeException("AI ask request failed: " . $response->body());
        }

        return $response->json();
    }
}
