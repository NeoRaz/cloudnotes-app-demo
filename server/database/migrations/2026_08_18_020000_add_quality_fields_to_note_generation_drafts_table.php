<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('note_generation_drafts', function (Blueprint $table) {
            $table->string('title_source', 32)->default('fallback')->after('title');
            $table->string('quality_status', 32)->default('needs_review')->after('confidence');
            $table->json('quality_notes')->nullable()->after('quality_status');
        });
    }

    public function down(): void
    {
        Schema::table('note_generation_drafts', function (Blueprint $table) {
            $table->dropColumn(['title_source', 'quality_status', 'quality_notes']);
        });
    }
};
