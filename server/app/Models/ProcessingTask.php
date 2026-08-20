<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProcessingTask extends Model
{
    use HasFactory;

    protected $table = 'processing_tasks';

    protected $fillable = [
        'user_id',
        'type',
        'status',
        'progress',
        'message',
        'related_type',
        'related_id',
        'batch_id',
        'note_id',
        'metadata',
        'started_at',
        'completed_at',
        'failed_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'progress' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public static function createTask(array $data): self
    {
        return static::create(array_merge([
            'status' => 'queued',
            'progress' => 0,
            'metadata' => [],
        ], $data));
    }

    public function markRunning(string $message = 'Processing...', int $progress = 10): self
    {
        $this->forceFill([
            'status' => 'running',
            'progress' => max($this->progress, $progress),
            'message' => $message,
            'started_at' => $this->started_at ?? now(),
        ])->save();

        return $this;
    }

    public function updateProgress(int $progress, string $message, array $metadata = []): self
    {
        $currentMetadata = $this->metadata ?? [];

        $this->forceFill([
            'progress' => max(0, min(100, $progress)),
            'message' => $message,
            'metadata' => array_merge($currentMetadata, $metadata),
        ])->save();

        return $this;
    }

    public function markCompleted(string $message = 'Completed', array $metadata = []): self
    {
        $currentMetadata = $this->metadata ?? [];

        $this->forceFill([
            'status' => 'completed',
            'progress' => 100,
            'message' => $message,
            'metadata' => array_merge($currentMetadata, $metadata),
            'completed_at' => now(),
        ])->save();

        return $this;
    }

    public function markFailed(string $message, array $metadata = []): self
    {
        $currentMetadata = $this->metadata ?? [];

        $this->forceFill([
            'status' => 'failed',
            'progress' => min(99, max($this->progress, 0)),
            'message' => $message,
            'metadata' => array_merge($currentMetadata, $metadata),
            'failed_at' => now(),
        ])->save();

        return $this;
    }

    public static function recentForUser(int $userId, int $limit = 20)
    {
        return static::query()
            ->where('user_id', $userId)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }
}
