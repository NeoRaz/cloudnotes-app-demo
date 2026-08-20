<?php

namespace App\Repositories\Note;

use App\Models\Note;
use App\Models\NoteRelationship;
use Illuminate\Support\Facades\DB;

class NoteRepository
{
    public function allUserNotes(int $userId)
    {
        return Note::query()->where('user_id', $userId)->with(['status', 'insight'])->get();
    }

    public function find(int $id)
    {
        return Note::with(['status', 'insight'])->findOrFail($id);
    }

    public function create(array $data)
    {
        $note = Note::create($data);
        return $note->load(['status']);
    }

    public function update(Note $note, array $data)
    {
        $note->update($data);
        return $note->load(['status']);
    }

    public function delete(Note $note)
    {
        return $note->delete();
    }

    public function setRelationshipPinStatus(int $sourceId, int $targetId, int $userId, bool $pinned): void
    {
        $sourceNote = Note::query()
            ->where('user_id', $userId)
            ->findOrFail($sourceId);

        $targetNote = Note::query()
            ->where('user_id', $userId)
            ->findOrFail($targetId);

        $orderedSource = min((int) $sourceNote->id, (int) $targetNote->id);
        $orderedTarget = max((int) $sourceNote->id, (int) $targetNote->id);

        if (!$pinned) {
            DB::connection('pgvector')->table('note_relationships')
                ->where('user_id', $userId)
                ->where('source_note_id', $orderedSource)
                ->where('target_note_id', $orderedTarget)
                ->delete();

            return;
        }

        $existing = DB::connection('pgvector')->table('note_relationships')
            ->where('user_id', $userId)
            ->where('source_note_id', $orderedSource)
            ->where('target_note_id', $orderedTarget)
            ->first();

        $score = $existing->score ?? 1.0;
        $explanation = $pinned
            ? 'Manually pinned related note.'
            : ($existing->explanation ?? 'Manually curated related note.');

        NoteRelationship::upsertRelationship([
            'user_id' => $userId,
            'source_note_id' => $orderedSource,
            'target_note_id' => $orderedTarget,
            'relationship_type' => $pinned ? 'manual_related' : ($existing->relationship_type ?? 'semantic_related'),
            'score' => $pinned ? 1.0 : $score,
            'explanation' => $explanation,
            'signals' => $existing ? $this->normalizeJsonField($existing->signals ?? []) : [],
            'shared_topics' => $existing ? $this->normalizeJsonField($existing->shared_topics ?? []) : [],
            'shared_keywords' => $existing ? $this->normalizeJsonField($existing->shared_keywords ?? []) : [],
            'shared_tags' => $existing ? $this->normalizeJsonField($existing->shared_tags ?? []) : [],
            'is_pinned' => $pinned,
            'is_manual' => true,
            'hop_count' => 1,
        ]);
    }

    public function graphForUser(int $noteId, int $userId, int $limit = 8): array
    {
        $center = Note::with(['status', 'insight'])
            ->where('user_id', $userId)
            ->findOrFail($noteId);

        $relationshipRows = DB::connection('pgvector')->select("
            SELECT source_note_id, target_note_id, relationship_type, score, explanation, signals,
                   shared_topics, shared_keywords, shared_tags, is_pinned, is_manual, hop_count
            FROM note_relationships
            WHERE user_id = ?
            ORDER BY is_pinned DESC, score DESC, updated_at DESC
        ", [$userId]);

        $adjacency = [];

        foreach ($relationshipRows as $row) {
            $sourceId = (int) $row->source_note_id;
            $targetId = (int) $row->target_note_id;
            $relation = [
                'source' => $sourceId,
                'target' => $targetId,
                'relationship_type' => $row->relationship_type,
                'score' => isset($row->score) ? round((float) $row->score, 6) : 0,
                'explanation' => $row->explanation ?? null,
                'signals' => $this->normalizeJsonField($row->signals ?? []),
                'shared_topics' => $this->normalizeJsonField($row->shared_topics ?? []),
                'shared_keywords' => $this->normalizeJsonField($row->shared_keywords ?? []),
                'shared_tags' => $this->normalizeJsonField($row->shared_tags ?? []),
                'is_pinned' => (bool) ($row->is_pinned ?? false),
                'is_manual' => (bool) ($row->is_manual ?? false),
                'hop_count' => (int) ($row->hop_count ?? 1),
            ];

            $adjacency[$sourceId][] = $relation;
            $adjacency[$targetId][] = $relation;
        }

        $centerCandidates = $this->buildCenterCandidates($noteId, $adjacency, $userId);
        $directCandidates = $this->limitCandidates($centerCandidates, $limit);
        $directIds = array_keys($directCandidates);
        $bridgeCandidates = $this->buildBridgeCandidates($noteId, $adjacency, $directCandidates, $directIds, $limit);

        $recommendationMap = $directCandidates + $bridgeCandidates;
        $recommendations = $this->limitCandidates($recommendationMap, $limit * 2);

        $nodeIds = array_values(array_unique(array_merge([$noteId], array_keys($directCandidates), array_keys($bridgeCandidates))));

        $notes = Note::query()
            ->where('user_id', $userId)
            ->whereIn('id', $nodeIds)
            ->with(['status', 'insight'])
            ->get()
            ->keyBy('id');

        $nodes = [];
        $centerInsight = $center->insight;
        $nodes[] = [
            'id' => (int) $center->id,
            'title' => $center->title,
            'summary' => $centerInsight->summary ?? $center->description ?? '',
            'kind' => 'center',
            'score' => 1,
            'control_family' => $centerInsight->control_family ?? null,
            'control_code' => $centerInsight->control_code ?? null,
            'hop_count' => 0,
        ];

        foreach ($directCandidates as $neighborId => $meta) {
            $neighbor = $notes->get($neighborId);
            if (!$neighbor) {
                continue;
            }

            $neighborInsight = $neighbor->insight;
            $nodes[] = [
                'id' => (int) $neighbor->id,
                'title' => $neighbor->title,
                'summary' => $neighborInsight->summary ?? $neighbor->description ?? '',
                'kind' => 'related',
                'score' => $meta['score'],
                'relationship_type' => $meta['relationship_type'],
                'explanation' => $meta['explanation'],
                'control_family' => $neighborInsight->control_family ?? null,
                'control_code' => $neighborInsight->control_code ?? null,
                'hop_count' => 1,
                'is_pinned' => $meta['is_pinned'] ?? false,
                'is_manual' => $meta['is_manual'] ?? false,
            ];
        }

        foreach ($bridgeCandidates as $bridgeId => $meta) {
            $bridge = $notes->get($bridgeId);
            if (!$bridge) {
                continue;
            }

            $bridgeInsight = $bridge->insight;
            $nodes[] = [
                'id' => (int) $bridge->id,
                'title' => $bridge->title,
                'summary' => $bridgeInsight->summary ?? $bridge->description ?? '',
                'kind' => 'bridge',
                'score' => $meta['score'],
                'relationship_type' => $meta['relationship_type'],
                'explanation' => $meta['explanation'],
                'control_family' => $bridgeInsight->control_family ?? null,
                'control_code' => $bridgeInsight->control_code ?? null,
                'hop_count' => 2,
                'via_note_id' => $meta['via_note_id'] ?? null,
                'via_note_title' => $meta['via_note_title'] ?? null,
                'is_pinned' => $meta['is_pinned'] ?? false,
                'is_manual' => $meta['is_manual'] ?? false,
            ];
        }

        $edges = [];
        foreach ($relationshipRows as $row) {
            $sourceId = (int) $row->source_note_id;
            $targetId = (int) $row->target_note_id;

            if (!in_array($sourceId, $nodeIds, true) || !in_array($targetId, $nodeIds, true)) {
                continue;
            }

            $edges[] = [
                'source' => $sourceId,
                'target' => $targetId,
                'relationship_type' => $row->relationship_type,
                'score' => isset($row->score) ? round((float) $row->score, 6) : 0,
                'explanation' => $row->explanation ?? null,
                'signals' => $this->normalizeJsonField($row->signals ?? []),
                'shared_topics' => $this->normalizeJsonField($row->shared_topics ?? []),
                'shared_keywords' => $this->normalizeJsonField($row->shared_keywords ?? []),
                'shared_tags' => $this->normalizeJsonField($row->shared_tags ?? []),
                'is_pinned' => (bool) ($row->is_pinned ?? false),
                'is_manual' => (bool) ($row->is_manual ?? false),
                'hop_count' => (int) ($row->hop_count ?? 1),
            ];
        }

        $recommendationPayload = [];
        foreach ($recommendations as $relatedId => $meta) {
            $related = $notes->get($relatedId);
            if (!$related) {
                continue;
            }

            $relatedInsight = $related->insight;
            $recommendationPayload[] = [
                'note_id' => (int) $related->id,
                'title' => $related->title,
                'summary' => $relatedInsight->summary ?? $related->description ?? '',
                'score' => $meta['score'],
                'relationship_type' => $meta['relationship_type'],
                'explanation' => $meta['explanation'],
                'shared_topics' => $meta['shared_topics'] ?? [],
                'shared_keywords' => $meta['shared_keywords'] ?? [],
                'shared_tags' => $meta['shared_tags'] ?? [],
                'is_pinned' => $meta['is_pinned'] ?? false,
                'is_manual' => $meta['is_manual'] ?? false,
                'hop_count' => $meta['hop_count'] ?? 1,
                'via_note_id' => $meta['via_note_id'] ?? null,
                'via_note_title' => $meta['via_note_title'] ?? null,
            ];
        }

        return [
            'center_note' => $center,
            'nodes' => $nodes,
            'edges' => $edges,
            'recommendations' => $recommendationPayload,
        ];
    }

    private function buildCenterCandidates(int $noteId, array $adjacency, int $userId): array
    {
        $candidates = [];

        foreach ($adjacency[$noteId] ?? [] as $relation) {
            $otherId = $relation['source'] === $noteId ? $relation['target'] : $relation['source'];
            $other = Note::with(['insight'])
                ->where('user_id', $userId)
                ->find($otherId);

            if (!$other) {
                continue;
            }

            $otherInsight = $other->insight;
            $meta = $this->candidateMetaFromRelation($relation, $otherInsight->control_family ?? null, $otherInsight->control_code ?? null, 1);
            $meta['score'] = $relation['is_pinned'] ? 1.0 : $meta['score'];
            $meta['title'] = $other->title;
            $meta['hop_count'] = 1;
            $meta['relationship_type'] = $relation['relationship_type'];
            $meta['via_note_id'] = null;
            $meta['via_note_title'] = null;

            $candidates[$otherId] = $this->mergeCandidate($candidates[$otherId] ?? null, $meta);
        }

        uasort($candidates, function (array $left, array $right): int {
            if (($left['is_pinned'] ?? false) !== ($right['is_pinned'] ?? false)) {
                return ($right['is_pinned'] ?? false) <=> ($left['is_pinned'] ?? false);
            }

            if (($left['score'] ?? 0) !== ($right['score'] ?? 0)) {
                return ($right['score'] ?? 0) <=> ($left['score'] ?? 0);
            }

            return ($left['hop_count'] ?? 1) <=> ($right['hop_count'] ?? 1);
        });

        return $candidates;
    }

    private function buildBridgeCandidates(int $noteId, array $adjacency, array $directCandidates, array $directIds, int $limit): array
    {
        $candidates = [];
        $directLookup = array_fill_keys($directIds, true);

        foreach ($directCandidates as $directId => $directMeta) {
            foreach ($adjacency[$directId] ?? [] as $relation) {
                $otherId = $relation['source'] === $directId ? $relation['target'] : $relation['source'];
                if ($otherId === $noteId || isset($directLookup[$otherId])) {
                    continue;
                }

                $pathScore = round(((float) ($directMeta['score'] ?? 0)) * ((float) ($relation['score'] ?? 0)) * 0.9, 6);
                if ($pathScore < 0.12) {
                    continue;
                }

                $meta = $this->candidateMetaFromRelation($relation, null, null, 2);
                $meta['score'] = $pathScore;
                $meta['relationship_type'] = 'bridge_related';
                $meta['hop_count'] = 2;
                $meta['via_note_id'] = $directId;
                $meta['via_note_title'] = $directMeta['title'] ?? null;
                $meta['explanation'] = 'Connected through ' . ($directMeta['title'] ?? 'a related note') . '. ' . ($relation['explanation'] ?? 'Second-hop relationship.');

                $candidates[$otherId] = $this->mergeCandidate($candidates[$otherId] ?? null, $meta);
            }
        }

        uasort($candidates, function (array $left, array $right): int {
            if (($left['is_pinned'] ?? false) !== ($right['is_pinned'] ?? false)) {
                return ($right['is_pinned'] ?? false) <=> ($left['is_pinned'] ?? false);
            }

            if (($left['score'] ?? 0) !== ($right['score'] ?? 0)) {
                return ($right['score'] ?? 0) <=> ($left['score'] ?? 0);
            }

            return ($left['hop_count'] ?? 1) <=> ($right['hop_count'] ?? 1);
        });

        return array_slice($candidates, 0, $limit, true);
    }

    private function candidateMetaFromRelation(array $relation, ?string $family, ?string $code, int $hopCount): array
    {
        return [
            'score' => (float) ($relation['score'] ?? 0),
            'relationship_type' => $relation['relationship_type'] ?? 'semantic_related',
            'explanation' => $relation['explanation'] ?? null,
            'shared_topics' => $relation['shared_topics'] ?? [],
            'shared_keywords' => $relation['shared_keywords'] ?? [],
            'shared_tags' => $relation['shared_tags'] ?? [],
            'is_pinned' => (bool) ($relation['is_pinned'] ?? false),
            'is_manual' => (bool) ($relation['is_manual'] ?? false),
            'hop_count' => $hopCount,
            'control_family' => $family,
            'control_code' => $code,
            'title' => null,
            'via_note_id' => null,
            'via_note_title' => null,
        ];
    }

    private function mergeCandidate(?array $existing, array $incoming): array
    {
        if ($existing === null) {
            return $incoming;
        }

        if (($incoming['is_pinned'] ?? false) && !($existing['is_pinned'] ?? false)) {
            return $incoming;
        }

        if (($incoming['score'] ?? 0) > ($existing['score'] ?? 0)) {
            return array_merge($existing, $incoming);
        }

        if (($incoming['explanation'] ?? null) && empty($existing['explanation'])) {
            $existing['explanation'] = $incoming['explanation'];
        }

        return $existing;
    }

    private function limitCandidates(array $candidates, int $limit): array
    {
        uasort($candidates, function (array $left, array $right): int {
            if (($left['is_pinned'] ?? false) !== ($right['is_pinned'] ?? false)) {
                return ($right['is_pinned'] ?? false) <=> ($left['is_pinned'] ?? false);
            }

            if (($left['score'] ?? 0) !== ($right['score'] ?? 0)) {
                return ($right['score'] ?? 0) <=> ($left['score'] ?? 0);
            }

            return ($left['hop_count'] ?? 1) <=> ($right['hop_count'] ?? 1);
        });

        return array_slice($candidates, 0, $limit, true);
    }

    private function normalizeJsonField(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return array_values($decoded);
            }
        }

        if (!is_array($value)) {
            return [];
        }

        return array_values($value);
    }
}
