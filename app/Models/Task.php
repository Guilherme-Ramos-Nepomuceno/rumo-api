<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Task extends Model
{
    use HasFactory, HasUuids;

    /** Escala da dificuldade sentida, da tarefa e da etapa (ADR-019), como regra "in:" de validação. */
    public const DIFFICULTIES_RULE = 'very-easy,easy,medium,hard,very-hard';

    // actual_satisfaction fica no banco, sem leitura nem escrita (ADR-019)
    protected $fillable = [
        'user_id',
        'category_id',
        'habit_id',
        'title',
        'description',
        'status',
        'actual_difficulty',
        'rating_source',
        'progress',
        'order',
        'start_date',
        'end_date',
        'start_time',
        'end_time',
        'estimated_time',
        'elapsed_time',
        'active_started_at',
        'is_periodic',
        'periodic_value',
        'periodic_unit',
        'periodic_weekdays',
        'current_subtask_index',
        'completed_at',
        'tracks_time',
        'quantity_target',
        'quantity_unit',
        'quantity_done',
        'deliverable',
        'recipient_name',
        'comments',
        'recipient_email',
        'tags',
    ];

    protected $casts = [
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'completed_at' => 'datetime',
        'active_started_at' => 'datetime',
        'is_periodic' => 'boolean',
        'progress' => 'integer',
        'order' => 'integer',
        'estimated_time' => 'integer',
        'elapsed_time' => 'integer',
        'tracks_time' => 'boolean',
        'quantity_target' => 'float',
        'quantity_done' => 'float',
        'tags' => 'array',
        'periodic_weekdays' => 'array',
    ];

    protected static function booted(): void
    {
        // Dias da semana só valem para a recorrência semanal: em ordem, sem
        // repetição; lista vazia repete no mesmo dia da semana (null)
        static::saving(function (Task $task) {
            $days = $task->periodic_weekdays;
            if ($task->periodic_unit !== 'weeks' || ! is_array($days) || $days === []) {
                $task->periodic_weekdays = null;

                return;
            }
            $days = array_values(array_unique(array_map('intval', $days)));
            sort($days);
            $task->periodic_weekdays = $days;
        });
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsTo<Habit, $this> */
    public function habit(): BelongsTo
    {
        return $this->belongsTo(Habit::class);
    }

    /** @return HasMany<Subtask, $this> */
    public function subtasks(): HasMany
    {
        return $this->hasMany(Subtask::class)->orderBy('order');
    }
}
