<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class NoteInsight extends Model
{
    protected $connection = 'pgvector';

    protected $table = 'note_insights';

    protected $fillable = [
        'note_id',
        'user_id',
        'note_title',
        'control_family',
        'control_code',
        'summary',
        'topics',
        'keywords',
        'tags',
        'suggested_related_notes',
        'note_embedding',
        'source_hash',
        'chunk_count',
    ];

    protected $casts = [
        'topics' => 'array',
        'keywords' => 'array',
        'tags' => 'array',
        'suggested_related_notes' => 'array',
    ];

    public static function upsertInsight(
        int $noteId,
        int $userId,
        string $noteTitle,
        ?string $controlFamily,
        ?string $controlCode,
        ?array $noteEmbedding,
        string $summary,
        array $topics,
        array $keywords,
        array $tags,
        int $chunkCount,
        string $sourceHash
    ): void {
        $embeddingSql = 'NULL';
        if (!empty($noteEmbedding)) {
            $embeddingSql = 'ARRAY[' . implode(',', array_map(
                static fn ($value) => is_numeric($value) ? (string) $value : '0',
                $noteEmbedding
            )) . ']::vector';
        }

        DB::connection('pgvector')->statement("
            INSERT INTO note_insights (
                note_id, user_id, note_title, control_family, control_code, summary, topics, keywords, tags,
                suggested_related_notes, note_embedding, source_hash, chunk_count,
                created_at, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?,
                '[]'::jsonb, {$embeddingSql}, ?, ?, now(), now()
            )
            ON CONFLICT (note_id)
            DO UPDATE SET
                user_id = EXCLUDED.user_id,
                note_title = EXCLUDED.note_title,
                control_family = EXCLUDED.control_family,
                control_code = EXCLUDED.control_code,
                summary = EXCLUDED.summary,
                topics = EXCLUDED.topics,
                keywords = EXCLUDED.keywords,
                tags = EXCLUDED.tags,
                note_embedding = EXCLUDED.note_embedding,
                source_hash = EXCLUDED.source_hash,
                chunk_count = EXCLUDED.chunk_count,
                updated_at = now()
        ", [
            $noteId,
            $userId,
            $noteTitle,
            $controlFamily,
            $controlCode,
            $summary,
            json_encode(array_values($topics)),
            json_encode(array_values($keywords)),
            json_encode(array_values($tags)),
            $sourceHash,
            $chunkCount,
        ]);
    }

    public static function updateSuggestions(int $noteId, array $suggestions): void
    {
        DB::connection('pgvector')->table('note_insights')
            ->where('note_id', $noteId)
            ->update([
                'suggested_related_notes' => json_encode(array_values($suggestions)),
                'updated_at' => now(),
            ]);
    }

    public static function deleteForNote(int $noteId): void
    {
        DB::connection('pgvector')->table('note_insights')
            ->where('note_id', $noteId)
            ->delete();
    }

    public static function deleteForUser(int $userId): void
    {
        DB::connection('pgvector')->table('note_insights')
            ->where('user_id', $userId)
            ->delete();
    }
}
