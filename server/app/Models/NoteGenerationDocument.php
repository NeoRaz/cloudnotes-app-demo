<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NoteGenerationDocument extends Model
{
    use HasFactory;

    protected $table = 'note_generation_documents';

    protected $fillable = [
        'batch_id',
        'original_name',
        'stored_path',
        'mime_type',
        'source_hash',
        'extracted_text',
        'extraction_error',
        'page_count',
    ];

    public function batch()
    {
        return $this->belongsTo(NoteGenerationBatch::class, 'batch_id');
    }
}
