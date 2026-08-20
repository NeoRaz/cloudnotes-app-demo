<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class NoteRelationship extends Model
{
    protected $connection = 'pgvector';

    protected $table = 'note_relationships';

    protected $fillable = [
        'user_id',
        'source_note_id',
        'target_note_id',
        'relationship_type',
        'score',
        'explanation',
        'signals',
        'shared_topics',
        'shared_keywords',
        'shared_tags',
        'is_pinned',
        'is_manual',
        'hop_count',
    ];

    protected $casts = [
        'score' => 'float',
        'signals' => 'array',
        'shared_topics' => 'array',
        'shared_keywords' => 'array',
        'shared_tags' => 'array',
        'is_pinned' => 'boolean',
        'is_manual' => 'boolean',
        'hop_count' => 'integer',
    ];

    public static function upsertRelationship(array $data): void
    {
        DB::connection('pgvector')->statement("
            INSERT INTO note_relationships (
                user_id, source_note_id, target_note_id, relationship_type, score,
                explanation, signals, shared_topics, shared_keywords, shared_tags,
                is_pinned, is_manual, hop_count,
                created_at, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, now(), now()
            )
            ON CONFLICT (user_id, source_note_id, target_note_id)
            DO UPDATE SET
                relationship_type = EXCLUDED.relationship_type,
                score = EXCLUDED.score,
                explanation = EXCLUDED.explanation,
                signals = EXCLUDED.signals,
                shared_topics = EXCLUDED.shared_topics,
                shared_keywords = EXCLUDED.shared_keywords,
                shared_tags = EXCLUDED.shared_tags,
                is_pinned = EXCLUDED.is_pinned,
                is_manual = EXCLUDED.is_manual,
                hop_count = EXCLUDED.hop_count,
                updated_at = now()
            WHERE note_relationships.is_pinned = false OR EXCLUDED.is_manual = true
        ", [
            $data['user_id'],
            $data['source_note_id'],
            $data['target_note_id'],
            $data['relationship_type'],
            $data['score'],
            $data['explanation'] ?? null,
            json_encode($data['signals'] ?? []),
            json_encode($data['shared_topics'] ?? []),
            json_encode($data['shared_keywords'] ?? []),
            json_encode($data['shared_tags'] ?? []),
            (bool) ($data['is_pinned'] ?? false),
            (bool) ($data['is_manual'] ?? false),
            (int) ($data['hop_count'] ?? 1),
        ]);
    }

    public static function deleteComputedForUser(int $userId): void
    {
        DB::connection('pgvector')->table('note_relationships')
            ->where('user_id', $userId)
            ->where('is_pinned', false)
            ->delete();
    }

    public static function deleteForNote(int $noteId): void
    {
        DB::connection('pgvector')->table('note_relationships')
            ->where('source_note_id', $noteId)
            ->orWhere('target_note_id', $noteId)
            ->delete();
    }
}
