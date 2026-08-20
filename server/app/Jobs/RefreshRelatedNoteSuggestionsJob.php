<?php

namespace App\Jobs;

use App\Models\NoteInsight;
use App\Models\NoteRelationship;
use App\Models\ProcessingTask;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RefreshRelatedNoteSuggestionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const MIN_RELATIONSHIP_SCORE = 0.24;
    public int $tries = 3;
    public int $timeout = 600;

    public function __construct(public int $userId, public int $processingTaskId = 0, public int $limit = 5)
    {
    }

    public function handle(): void
    {
        if (!config('services.ai.enabled')) {
            Log::info('RefreshRelatedNoteSuggestionsJob: AI features disabled, skipping graph rebuild');
            return;
        }

        $task = $this->processingTaskId > 0 ? ProcessingTask::query()->find($this->processingTaskId) : null;
        if ($task) {
            $task->markRunning('Rebuilding related notes graph', 10);
        }

        $rows = DB::connection('pgvector')->select("
            SELECT note_id, note_title, control_family, control_code, summary, topics, keywords, tags, note_embedding::text AS note_embedding_text
            FROM note_insights
            WHERE user_id = ?
            ORDER BY note_id ASC
        ", [$this->userId]);

        if (empty($rows)) {
            NoteRelationship::deleteComputedForUser($this->userId);
            if ($task) {
                $task->markCompleted('Related notes graph rebuilt');
            }
            return;
        }

        $notes = [];
        foreach ($rows as $row) {
            $embedding = $this->parseVector($row->note_embedding_text ?? '');
            $notes[] = [
                'note_id' => (int) $row->note_id,
                'title' => $row->note_title ?? 'Untitled note',
                'control_family' => strtoupper(trim((string) ($row->control_family ?? ''))),
                'control_code' => strtoupper(trim((string) ($row->control_code ?? ''))),
                'summary' => $row->summary ?? '',
                'topics' => $this->normalizeList($row->topics ?? []),
                'keywords' => $this->normalizeList($row->keywords ?? []),
                'tags' => $this->normalizeList($row->tags ?? []),
                'embedding' => $embedding,
            ];
        }

        NoteRelationship::deleteComputedForUser($this->userId);

        $suggestionsByNote = [];
        foreach ($notes as $note) {
            $suggestionsByNote[$note['note_id']] = [];
        }

        $count = count($notes);
        $processedPairs = 0;
        $totalPairs = max(1, (int) (($count * ($count - 1)) / 2));
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $processedPairs++;
                $pair = $this->scorePair($notes[$i], $notes[$j]);

                if ($pair['score'] < self::MIN_RELATIONSHIP_SCORE) {
                    continue;
                }

                NoteRelationship::upsertRelationship([
                    'user_id' => $this->userId,
                    'source_note_id' => $notes[$i]['note_id'],
                    'target_note_id' => $notes[$j]['note_id'],
                    'relationship_type' => $pair['relationship_type'],
                    'score' => $pair['score'],
                    'explanation' => $pair['explanation'],
                    'signals' => $pair['signals'],
                    'shared_topics' => $pair['shared_topics'],
                    'shared_keywords' => $pair['shared_keywords'],
                    'shared_tags' => $pair['shared_tags'],
                    'is_pinned' => false,
                    'is_manual' => false,
                    'hop_count' => 1,
                ]);

                $suggestionsByNote[$notes[$i]['note_id']][] = $this->buildSuggestionPayload($notes[$j], $pair);
                $suggestionsByNote[$notes[$j]['note_id']][] = $this->buildSuggestionPayload($notes[$i], $pair);
            }

            if ($task) {
                $progress = 10 + (int) min(75, round(($processedPairs / $totalPairs) * 75));
                $task->updateProgress($progress, 'Rebuilding related note connections');
            }
        }

        foreach ($suggestionsByNote as $noteId => $suggestions) {
            usort($suggestions, static fn ($left, $right) => ($right['score'] ?? 0) <=> ($left['score'] ?? 0));
            NoteInsight::updateSuggestions($noteId, array_slice($suggestions, 0, $this->limit));
        }

        if ($task) {
            $task->markCompleted('Related notes graph rebuilt');
        }

        Log::info("RefreshRelatedNoteSuggestionsJob: rebuilt note relationship graph for user #{$this->userId}");
    }

    private function scorePair(array $left, array $right): array
    {
        // Embeddings produced by the current model are comparable directly
        // with cosine similarity. Shifting them into a 0..1 range made broad
        // documents look more related than their raw similarity justified.
        $semantic = max(0.0, $this->cosineSimilarity($left['embedding'], $right['embedding']));
        $topics = $this->jaccard($left['topics'], $right['topics']);
        $keywords = $this->jaccard($left['keywords'], $right['keywords']);
        $tags = $this->jaccard($left['tags'], $right['tags']);
        $familyMatch = $this->sameFamily($left['control_family'] ?? '', $right['control_family'] ?? '');
        $controlMatch = $this->sameControl($left['control_code'] ?? '', $right['control_code'] ?? '');
        $sharedIdentityTerms = $this->sharedValues(
            $this->relationshipIdentityTerms($left),
            $this->relationshipIdentityTerms($right)
        );
        $identity = empty($sharedIdentityTerms) ? 0.0 : 1.0;

        $signals = [
            'semantic' => round($semantic, 6),
            'topics' => round($topics, 6),
            'keywords' => round($keywords, 6),
            'tags' => round($tags, 6),
            'family' => $familyMatch ? 1.0 : 0.0,
            'control' => $controlMatch ? 1.0 : 0.0,
            'identity' => $identity,
        ];

        $score = ($semantic * 0.48) + ($topics * 0.18) + ($keywords * 0.14) + ($tags * 0.10);
        if ($identity > 0) {
            $score += 0.06;
        }
        if ($familyMatch) {
            $score += 0.12;
        }
        if ($controlMatch) {
            $score += 0.18;
        }
        if (!$familyMatch && !$controlMatch && ($topics + $keywords + $tags) > 0.15 && $semantic > 0.3) {
            $score += 0.04;
        }

        $hasCorroboratingSignal = $familyMatch
            || $controlMatch
            || ($topics + $keywords + $tags) > 0
            || $identity > 0;
        if (!$hasCorroboratingSignal) {
            // Cosine similarity is valuable for ranking candidates, but this
            // embedding model also rates generic administrative documents very
            // highly. An automatic edge needs independent evidence.
            $score = 0.0;
        }
        $score = min(1.0, $score);
        $score = round($score, 6);

        $relationshipType = 'semantic_related';
        if ($controlMatch) {
            $relationshipType = 'same_control';
        } elseif ($familyMatch && ($topics + $keywords + $tags) > 0.25) {
            $relationshipType = 'family_semantic_related';
        } elseif ($familyMatch) {
            $relationshipType = 'family_related';
        } else {
            $topSignal = max($signals);
            $dominant = array_keys($signals, $topSignal, true)[0] ?? 'semantic';
            $relationshipType = match ($dominant) {
                'topics' => 'topic_related',
                'keywords' => 'keyword_related',
                'tags' => 'tag_related',
                default => 'semantic_related',
            };
            if (($topics + $keywords + $tags) > 0.35 && $semantic > 0.25) {
                $relationshipType = 'composite_related';
            }
        }

        $sharedTopics = $this->sharedValues($left['topics'], $right['topics']);
        $sharedKeywords = $this->sharedValues($left['keywords'], $right['keywords']);
        $sharedTags = $this->sharedValues($left['tags'], $right['tags']);

        $evidenceParts = [];
        if (!empty($sharedTopics)) {
            $evidenceParts[] = 'shared topics: ' . implode(', ', array_slice($sharedTopics, 0, 4));
        }
        if (!empty($sharedKeywords)) {
            $evidenceParts[] = 'shared keywords: ' . implode(', ', array_slice($sharedKeywords, 0, 4));
        }
        if (!empty($sharedTags)) {
            $evidenceParts[] = 'shared tags: ' . implode(', ', array_slice($sharedTags, 0, 4));
        }
        if (!empty($sharedIdentityTerms)) {
            $evidenceParts[] = 'shared reference: ' . implode(', ', array_slice($sharedIdentityTerms, 0, 4));
        }
        if (empty($evidenceParts)) {
            $evidenceParts[] = 'semantic similarity between the note embeddings';
        }

        return [
            'relationship_type' => $relationshipType,
            'score' => $score,
            'signals' => $signals,
            'shared_topics' => $sharedTopics,
            'shared_keywords' => $sharedKeywords,
            'shared_tags' => $sharedTags,
            'explanation' => 'Connected by ' . implode(' and ', $evidenceParts) . '.',
        ];
    }

    private function sameFamily(string $left, string $right): bool
    {
        $left = strtoupper(trim($left));
        $right = strtoupper(trim($right));

        return $left !== '' && $left === $right;
    }

    private function sameControl(string $left, string $right): bool
    {
        $left = strtoupper(trim($left));
        $right = strtoupper(trim($right));

        return $left !== '' && $left === $right;
    }

    private function buildSuggestionPayload(array $note, array $pair): array
    {
        return [
            'note_id' => $note['note_id'],
            'title' => $note['title'],
            'summary' => $note['summary'],
            'score' => $pair['score'],
            'relationship_type' => $pair['relationship_type'],
            'explanation' => $pair['explanation'],
            'shared_topics' => $pair['shared_topics'],
            'shared_keywords' => $pair['shared_keywords'],
            'shared_tags' => $pair['shared_tags'],
            'control_family' => $note['control_family'] ?? null,
            'control_code' => $note['control_code'] ?? null,
            'is_pinned' => $pair['is_pinned'] ?? false,
            'is_manual' => $pair['is_manual'] ?? false,
            'hop_count' => $pair['hop_count'] ?? 1,
        ];
    }

    private function cosineSimilarity(array $left, array $right): float
    {
        if (empty($left) || empty($right) || count($left) !== count($right)) {
            return 0.0;
        }

        $dot = 0.0;
        $leftNorm = 0.0;
        $rightNorm = 0.0;

        $count = count($left);
        for ($i = 0; $i < $count; $i++) {
            $l = (float) $left[$i];
            $r = (float) $right[$i];
            $dot += $l * $r;
            $leftNorm += $l * $l;
            $rightNorm += $r * $r;
        }

        if ($leftNorm === 0.0 || $rightNorm === 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($leftNorm) * sqrt($rightNorm));
    }

    private function jaccard(array $left, array $right): float
    {
        $left = $this->normalizeList($left);
        $right = $this->normalizeList($right);

        if (empty($left) || empty($right)) {
            return 0.0;
        }

        $intersection = array_intersect($left, $right);
        $union = array_unique(array_merge($left, $right));

        if (empty($union)) {
            return 0.0;
        }

        return count($intersection) / count($union);
    }

    private function sharedValues(array $left, array $right): array
    {
        $left = $this->normalizeList($left);
        $right = $this->normalizeList($right);

        return array_values(array_unique(array_intersect($left, $right)));
    }

    private function relationshipIdentityTerms(array $note): array
    {
        $values = array_merge(
            [(string) ($note['title'] ?? '')],
            $note['topics'] ?? [],
            $note['keywords'] ?? [],
            $note['tags'] ?? []
        );
        $ignored = array_fill_keys([
            'application', 'business', 'document', 'development', 'implementation',
            'information', 'management', 'process', 'project', 'software', 'system',
            'technical', 'workflow',
        ], true);
        $terms = [];

        foreach ($values as $value) {
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $value), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $term) {
                if (mb_strlen($term) >= 4 && !isset($ignored[$term])) {
                    $terms[] = $term;
                }
            }
        }

        return array_values(array_unique($terms));
    }

    private function normalizeList(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            } else {
                $value = array_filter(array_map('trim', explode(',', $value)));
            }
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

    private function parseVector(string $vectorText): array
    {
        $vectorText = trim($vectorText);
        if ($vectorText === '') {
            return [];
        }

        $vectorText = trim($vectorText, '[]');
        if ($vectorText === '') {
            return [];
        }

        $parts = array_map('trim', explode(',', $vectorText));
        $vector = [];
        foreach ($parts as $part) {
            if ($part !== '' && is_numeric($part)) {
                $vector[] = (float) $part;
            }
        }

        return $vector;
    }
}
