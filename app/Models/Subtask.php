<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subtask extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'task_id',
        'title',
        'estimated_time',
        'elapsed_time',
        'completed',
        'order',
        'completed_at',
        'done_criteria',
        'optimistic_time',
        'pessimistic_time',
        'sets',
        'reps',
        'load',
        'skipped',
        // Dificuldade sentida na etapa, opcional (ADR-019)
        'difficulty',
    ];

    protected $casts = [
        'completed' => 'boolean',
        'skipped' => 'boolean',
        'completed_at' => 'datetime',
        'estimated_time' => 'integer',
        'elapsed_time' => 'integer',
        'order' => 'integer',
        'optimistic_time' => 'integer',
        'pessimistic_time' => 'integer',
    ];

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
