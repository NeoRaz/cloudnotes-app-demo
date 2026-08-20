<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('note_generation_drafts', function (Blueprint $table) {
            $table->boolean('is_rejected')->default(false);
            $table->timestamp('rejected_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('note_generation_drafts', function (Blueprint $table) {
            $table->dropColumn(['is_rejected', 'rejected_at']);
        });
    }
};
