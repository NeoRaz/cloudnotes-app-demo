<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS note_insights (
                id SERIAL PRIMARY KEY,
                note_id BIGINT NOT NULL UNIQUE,
                user_id BIGINT NOT NULL,
                note_title TEXT NOT NULL,
                summary TEXT,
                topics jsonb NOT NULL DEFAULT '[]'::jsonb,
                keywords jsonb NOT NULL DEFAULT '[]'::jsonb,
                tags jsonb NOT NULL DEFAULT '[]'::jsonb,
                suggested_related_notes jsonb NOT NULL DEFAULT '[]'::jsonb,
                note_embedding vector(768),
                source_hash VARCHAR(64),
                chunk_count INT NOT NULL DEFAULT 0,
                created_at timestamptz DEFAULT now(),
                updated_at timestamptz DEFAULT now()
            );
        ";

        DB::connection('pgvector')->statement('CREATE EXTENSION IF NOT EXISTS vector;');
        DB::connection('pgvector')->statement($sql);

        DB::connection('pgvector')->statement("
            CREATE INDEX IF NOT EXISTS note_insights_user_id_idx
            ON note_insights (user_id);
        ");

        DB::connection('pgvector')->statement("
            CREATE INDEX IF NOT EXISTS note_insights_embedding_ivfflat_idx
            ON note_insights USING ivfflat (note_embedding vector_l2_ops)
            WITH (lists = 100);
        ");
    }

    public function down(): void
    {
        DB::connection('pgvector')->statement('DROP TABLE IF EXISTS note_insights;');
    }
};
