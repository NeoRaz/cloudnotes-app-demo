<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('note_generation_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 32)->default('pending');
            $table->unsignedInteger('source_documents_count')->default(0);
            $table->unsignedInteger('draft_count')->default(0);
            $table->unsignedInteger('approved_count')->default(0);
            $table->unsignedInteger('error_count')->default(0);
            $table->timestamps();
        });

        Schema::create('note_generation_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('note_generation_batches')->cascadeOnDelete();
            $table->string('original_name');
            $table->string('stored_path');
            $table->string('mime_type', 128)->nullable();
            $table->string('source_hash', 64)->nullable();
            $table->longText('extracted_text')->nullable();
            $table->text('extraction_error')->nullable();
            $table->unsignedInteger('page_count')->nullable();
            $table->timestamps();
        });

        Schema::create('note_generation_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('note_generation_batches')->cascadeOnDelete();
            $table->foreignId('document_id')->nullable()->constrained('note_generation_documents')->nullOnDelete();
            $table->foreignId('approved_note_id')->nullable()->constrained('notes')->nullOnDelete();
            $table->string('source_document_name')->nullable();
            $table->string('title');
            $table->longText('description')->nullable();
            $table->longText('summary')->nullable();
            $table->json('topics')->nullable();
            $table->json('keywords')->nullable();
            $table->json('tags')->nullable();
            $table->json('related_notes')->nullable();
            $table->string('control_family', 32)->nullable();
            $table->string('control_code', 64)->nullable();
            $table->text('source_excerpt')->nullable();
            $table->decimal('confidence', 4, 3)->nullable();
            $table->boolean('is_selected')->default(true);
            $table->boolean('is_approved')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('note_generation_drafts');
        Schema::dropIfExists('note_generation_documents');
        Schema::dropIfExists('note_generation_batches');
    }
};
