<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NoteGenerationDraft extends Model
{
    use HasFactory;

    protected $table = 'note_generation_drafts';

    protected $fillable = [
        'batch_id',
        'document_id',
        'approved_note_id',
        'source_document_name',
        'title',
        'description',
        'summary',
        'topics',
        'keywords',
        'tags',
        'related_notes',
        'control_family',
        'control_code',
        'source_excerpt',
        'confidence',
        'title_source',
        'quality_status',
        'quality_notes',
        'is_selected',
        'is_approved',
        'is_rejected',
        'rejected_at',
        'sort_order',
    ];

    protected $casts = [
        'topics' => 'array',
        'keywords' => 'array',
        'tags' => 'array',
        'related_notes' => 'array',
        'confidence' => 'float',
        'quality_notes' => 'array',
        'is_selected' => 'boolean',
        'is_approved' => 'boolean',
        'is_rejected' => 'boolean',
        'rejected_at' => 'datetime',
    ];

    public function batch()
    {
        return $this->belongsTo(NoteGenerationBatch::class, 'batch_id');
    }

    public function document()
    {
        return $this->belongsTo(NoteGenerationDocument::class, 'document_id');
    }
}
