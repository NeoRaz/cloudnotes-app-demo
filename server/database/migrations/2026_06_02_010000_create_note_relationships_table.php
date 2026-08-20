<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS note_relationships (
                id SERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL,
                source_note_id BIGINT NOT NULL,
                target_note_id BIGINT NOT NULL,
                relationship_type VARCHAR(64) NOT NULL,
                score NUMERIC(8,6) NOT NULL DEFAULT 0,
                explanation TEXT,
                signals jsonb NOT NULL DEFAULT '{}'::jsonb,
                shared_topics jsonb NOT NULL DEFAULT '[]'::jsonb,
                shared_keywords jsonb NOT NULL DEFAULT '[]'::jsonb,
                shared_tags jsonb NOT NULL DEFAULT '[]'::jsonb,
                created_at timestamptz DEFAULT now(),
                updated_at timestamptz DEFAULT now(),
                CONSTRAINT note_relationships_user_pair_unique UNIQUE (user_id, source_note_id, target_note_id)
            );
        ";

        DB::connection('pgvector')->statement($sql);

        DB::connection('pgvector')->statement("
            CREATE INDEX IF NOT EXISTS note_relationships_user_score_idx
            ON note_relationships (user_id, score DESC);
        ");

        DB::connection('pgvector')->statement("
            CREATE INDEX IF NOT EXISTS note_relationships_source_idx
            ON note_relationships (source_note_id);
        ");

        DB::connection('pgvector')->statement("
            CREATE INDEX IF NOT EXISTS note_relationships_target_idx
            ON note_relationships (target_note_id);
        ");
    }

    public function down(): void
    {
        DB::connection('pgvector')->statement('DROP TABLE IF EXISTS note_relationships;');
    }
};
