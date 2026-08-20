<?php

namespace App\Jobs;

use App\Models\Note;
use App\Models\NoteInsight;
use App\Models\ProcessingTask;
use App\Models\NoteVector;
use App\Services\AI\AiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;

class EmbedNoteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 900;

    public function __construct(public int $noteId, public ?int $processingTaskId = null)
    {
    }

    public function handle(AiService $ai): void
    {
        if (!config('services.ai.enabled')) {
            Log::info('EmbedNoteJob: AI features disabled, skipping note enrichment');
            return;
        }

        $task = $this->processingTaskId ? ProcessingTask::query()->find($this->processingTaskId) : null;
        if ($task) {
            $task->markRunning("Preparing note #{$this->noteId} for AI enrichment", 10);
        }

        $note = Note::query()->find($this->noteId);

        if (!$note) {
            if ($task) {
                $task->markFailed("Note #{$this->noteId} no longer exists");
            }
            Log::info("EmbedNoteJob: note #{$this->noteId} no longer exists");
            return;
        }

        $sourceText = $this->buildSourceText($note);
        $sourceText = trim($sourceText);
        $sourceHash = hash('sha256', $sourceText);
        [$controlFamily, $controlCode] = $this->extractControlMetadata($note->title ?? '', $sourceText);

        if ($sourceText === '') {
            Log::info("EmbedNoteJob: note #{$note->id} has no processable content");
            if ($task) {
                $task->updateProgress(35, "No extractable content found for note #{$note->id}");
            }
            NoteVector::deleteForNote($note->id);
            NoteInsight::upsertInsight(
                noteId: $note->id,
                userId: $note->user_id,
                noteTitle: $note->title ?? 'Untitled note',
                controlFamily: $controlFamily,
                controlCode: $controlCode,
                noteEmbedding: null,
                summary: '',
                topics: [],
                keywords: [],
                tags: [],
                chunkCount: 0,
                sourceHash: $sourceHash,
            );

            $relatedTask = $this->dispatchRelatedNotesTask($note->user_id, $note->id);
            RefreshRelatedNoteSuggestionsJob::dispatch($note->user_id, $relatedTask?->id);
            if ($task) {
                $task->markCompleted("AI enrichment finished for note #{$note->id}");
            }
            return;
        }

        $chunks = $this->semanticChunks($sourceText, $note->title ?? 'Untitled note');
        $embeddingInputs = array_map(
            static fn (array $chunk) => $chunk['section_title'] . "\n\n" . $chunk['text'],
            $chunks
        );
        if ($task) {
            $task->updateProgress(25, "Extracted source text for note #{$note->id}", [
                'chunk_count' => count($chunks),
            ]);
        }

        try {
            $embeddings = $ai->embed($embeddingInputs);
        } catch (\Throwable $e) {
            Log::error("EmbedNoteJob: embedding failed for note #{$note->id}", ['error' => $e->getMessage()]);
            if ($task) {
                $task->markFailed("Embedding failed for note #{$note->id}", ['error' => $e->getMessage()]);
            }
            $this->fail($e);
            return;
        }

        if (count($embeddings) !== count($chunks)) {
            $exception = new \RuntimeException("EmbedNoteJob: embedding count mismatch for note #{$note->id}");
            Log::error($exception->getMessage(), ['chunks' => count($chunks), 'embeddings' => count($embeddings)]);
            if ($task) {
                $task->markFailed($exception->getMessage());
            }
            $this->fail($exception);
            return;
        }

        try {
            $enrichment = $ai->enrichNote($note->title ?? 'Untitled note', $sourceText);
        } catch (\Throwable $e) {
            Log::error("EmbedNoteJob: note enrichment failed for note #{$note->id}", ['error' => $e->getMessage()]);
            if ($task) {
                $task->markFailed("Note enrichment failed for note #{$note->id}", ['error' => $e->getMessage()]);
            }
            $this->fail($e);
            return;
        }

        $noteEmbedding = $this->averageEmbedding($embeddings);
        $summary = trim((string)($enrichment['summary'] ?? ''));
        $topics = $this->normalizeList($enrichment['topics'] ?? []);
        $keywords = $this->normalizeList($enrichment['keywords'] ?? []);
        $tags = $this->normalizeList($enrichment['tags'] ?? []);

        NoteVector::deleteForNote($note->id);
        foreach ($chunks as $index => $chunk) {
            NoteVector::createVector(
                noteId: $note->id,
                chunkIndex: $index,
                chunkText: $chunk['text'],
                embedding: $embeddings[$index],
                metadata: [
                    'title' => $note->title,
                    'section_title' => $chunk['section_title'],
                    'section_index' => $chunk['section_index'],
                    'user_id' => $note->user_id,
                ],
            );
        }

        NoteInsight::upsertInsight(
            noteId: $note->id,
            userId: $note->user_id,
            noteTitle: $note->title ?? 'Untitled note',
            controlFamily: $controlFamily,
            controlCode: $controlCode,
            noteEmbedding: $noteEmbedding,
            summary: $summary,
            topics: $topics,
            keywords: $keywords,
            tags: $tags,
            chunkCount: count($chunks),
            sourceHash: $sourceHash,
        );

        if ($task) {
            $task->updateProgress(85, "Generating related note suggestions for note #{$note->id}");
        }

        $relatedTask = $this->dispatchRelatedNotesTask($note->user_id, $note->id);
        RefreshRelatedNoteSuggestionsJob::dispatch($note->user_id, $relatedTask?->id);

        if ($task) {
            $task->markCompleted("AI enrichment finished for note #{$note->id}");
        }

        Log::info("EmbedNoteJob: enriched note #{$note->id} with " . count($chunks) . " chunk(s)");
    }

    private function dispatchRelatedNotesTask(?int $userId, int $noteId): ?ProcessingTask
    {
        if (!$userId) {
            return null;
        }

        return ProcessingTask::createTask([
            'user_id' => $userId,
            'type' => 'related_notes_refresh',
            'status' => 'queued',
            'progress' => 0,
            'message' => 'Queued related note refresh',
            'related_type' => 'note',
            'related_id' => $noteId,
            'note_id' => $noteId,
            'metadata' => [
                'source' => 'note_enrichment',
            ],
        ]);
    }

    private function buildSourceText(Note $note): string
    {
        $parts = [];

        if (!empty($note->title)) {
            $parts[] = $note->title;
        }

        $description = html_entity_decode(strip_tags($note->description ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!empty(trim($description))) {
            $parts[] = $description;
        }

        if ($note->attachment_path && str_ends_with(strtolower($note->attachment_path), '.pdf')) {
            try {
                $disk = config('filesystems.default');
                if (Storage::disk($disk)->exists($note->attachment_path)) {
                    $aiUrl = config('services.ai.url');
                    $content = Storage::disk($disk)->get($note->attachment_path);

                    $response = Http::attach(
                        'file',
                        $content,
                        $note->attachment_name ?? 'note.pdf'
                    )->post("{$aiUrl}/v1/extract-pdf");

                    if ($response->successful()) {
                        $pdfText = trim((string) $response->json('text', ''));
                        if ($pdfText !== '') {
                            $parts[] = $pdfText;
                            Log::info("EmbedNoteJob: extracted PDF text for note #{$note->id}");
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("EmbedNoteJob: failed to extract PDF text for note #{$note->id}", ['error' => $e->getMessage()]);
            }
        }

        return implode("\n\n---\n\n", array_filter($parts, static fn ($part) => trim((string) $part) !== ''));
    }

    private function extractControlMetadata(string $title, string $content): array
    {
        $candidate = trim($title . ' ' . $content);
        $controlCode = null;

        if (preg_match('/\b([A-Z]{2,})-(\d{1,3}(?:\([^)]+\))*)\b/', $candidate, $matches)) {
            $controlCode = strtoupper($matches[1] . '-' . $matches[2]);
        }

        $controlFamily = null;
        if ($controlCode !== null && preg_match('/^([A-Z]{2,})-/', $controlCode, $familyMatches)) {
            $controlFamily = $familyMatches[1];
        }

        return [$controlFamily, $controlCode];
    }

    /** Split source text into parent sections and paragraph-aware child chunks. */
    private function semanticChunks(string $text, string $defaultTitle, int $targetLength = 1600): array
    {
        $sections = [];
        $currentTitle = $defaultTitle;
        $currentLines = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($this->isSectionHeading($line) && !empty($currentLines)) {
                $sections[] = ['title' => $currentTitle, 'text' => trim(implode("\n", $currentLines))];
                $currentTitle = $line;
                $currentLines = [];
                continue;
            }
            $currentLines[] = $line;
        }
        if (!empty($currentLines)) {
            $sections[] = ['title' => $currentTitle, 'text' => trim(implode("\n", $currentLines))];
        }

        $chunks = [];
        foreach ($sections as $sectionIndex => $section) {
            $paragraphs = array_values(array_filter(
                preg_split('/\n{2,}/u', $section['text']) ?: [],
                static fn (string $paragraph) => trim($paragraph) !== ''
            ));
            $current = '';
            foreach ($paragraphs ?: [$section['text']] as $paragraph) {
                foreach ($this->splitLongParagraph(trim($paragraph), $targetLength) as $part) {
                    $candidate = $current === '' ? $part : $current . "\n\n" . $part;
                    if ($current !== '' && mb_strlen($candidate) > $targetLength) {
                        $chunks[] = ['text' => $current, 'section_title' => $section['title'], 'section_index' => $sectionIndex];
                        $current = $part;
                    } else {
                        $current = $candidate;
                    }
                }
            }
            if ($current !== '') {
                $chunks[] = ['text' => $current, 'section_title' => $section['title'], 'section_index' => $sectionIndex];
            }
        }

        return $chunks ?: [['text' => $text, 'section_title' => $defaultTitle, 'section_index' => 0]];
    }

    private function splitLongParagraph(string $text, int $targetLength): array
    {
        if (mb_strlen($text) <= $targetLength) return [$text];
        $parts = []; $current = '';
        foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [$text] as $sentence) {
            $candidate = $current === '' ? $sentence : $current . ' ' . $sentence;
            if ($current !== '' && mb_strlen($candidate) > $targetLength) { $parts[] = $current; $current = $sentence; } else { $current = $candidate; }
        }
        if ($current !== '') $parts[] = $current;
        return $parts;
    }

    private function isSectionHeading(string $line): bool
    {
        if ($line === '' || mb_strlen($line) > 120 || str_ends_with($line, '.')) return false;
        if (preg_match('/^(?:\d+(?:\.\d+)*|[IVXLC]{1,6}|chapter|section)\b/i', $line)) return true;
        $letters = preg_replace('/[^\p{L}]/u', '', $line) ?? '';
        return mb_strlen($line) <= 80 && mb_strlen($letters) >= 4 && $line === mb_strtoupper($line);
    }

    /**
     * Average a list of embeddings into a single note embedding.
     */
    private function averageEmbedding(array $embeddings): array
    {
        $count = count($embeddings);
        if ($count === 0) {
            return [];
        }

        $dimension = count($embeddings[0]);
        $sum = array_fill(0, $dimension, 0.0);

        foreach ($embeddings as $vector) {
            foreach ($vector as $i => $value) {
                $sum[$i] += (float) $value;
            }
        }

        return array_map(static fn ($value) => $value / $count, $sum);
    }

    private function normalizeList(mixed $value): array
    {
        if (is_string($value)) {
            $value = array_filter(array_map('trim', explode(',', $value)));
        }

        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            $item = trim((string) $item);
            if ($item !== '' && !in_array($item, $result, true)) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
