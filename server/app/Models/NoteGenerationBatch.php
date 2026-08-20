<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NoteGenerationBatch extends Model
{
    use HasFactory;

    protected $table = 'note_generation_batches';

    protected $fillable = [
        'user_id',
        'status',
        'source_documents_count',
        'draft_count',
        'approved_count',
        'error_count',
    ];

    public function documents()
    {
        return $this->hasMany(NoteGenerationDocument::class, 'batch_id');
    }

    public function drafts()
    {
        return $this->hasMany(NoteGenerationDraft::class, 'batch_id')->orderBy('sort_order');
    }
}
