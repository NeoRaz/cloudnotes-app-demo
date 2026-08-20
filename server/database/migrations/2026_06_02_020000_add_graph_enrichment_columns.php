<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection('pgvector')->statement("
            ALTER TABLE note_insights
                ADD COLUMN IF NOT EXISTS control_family VARCHAR(32),
                ADD COLUMN IF NOT EXISTS control_code VARCHAR(64);
        ");

        DB::connection('pgvector')->statement("
            CREATE INDEX IF NOT EXISTS note_insights_control_family_idx
            ON note_insights (control_family);
        ");

        DB::connection('pgvector')->statement("
            ALTER TABLE note_relationships
                ADD COLUMN IF NOT EXISTS is_pinned BOOLEAN NOT NULL DEFAULT FALSE,
                ADD COLUMN IF NOT EXISTS is_manual BOOLEAN NOT NULL DEFAULT FALSE,
                ADD COLUMN IF NOT EXISTS hop_count SMALLINT NOT NULL DEFAULT 1;
        ");

        DB::connection('pgvector')->statement("
            CREATE INDEX IF NOT EXISTS note_relationships_user_pinned_idx
            ON note_relationships (user_id, is_pinned, score DESC);
        ");

        DB::connection('pgvector')->statement("
            CREATE INDEX IF NOT EXISTS note_relationships_user_hop_idx
            ON note_relationships (user_id, hop_count, score DESC);
        ");
    }

    public function down(): void
    {
        DB::connection('pgvector')->statement("
            ALTER TABLE note_insights
                DROP COLUMN IF EXISTS control_family,
                DROP COLUMN IF EXISTS control_code;
        ");

        DB::connection('pgvector')->statement("
            ALTER TABLE note_relationships
                DROP COLUMN IF EXISTS is_pinned,
                DROP COLUMN IF EXISTS is_manual,
                DROP COLUMN IF EXISTS hop_count;
        ");
    }
};
