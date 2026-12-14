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

    /**
     * Tamanhos máximos do que a pessoa escreve. Sem eles, um corpo de 1 MB
     * levava milhares de etapas (uma consulta por etapa) e parava a API, e o
     * título de etapa acima de 255 caía num erro 500 do banco.
     */
    public const MAX_STEPS = 100;

    public const MAX_DESCRIPTION = 20000;

    public const MAX_REORDER = 500;

    /** @return array<string, string> As mensagens desses limites, em português. */
    public static function sizeMessages(): array
    {
        return [
            'description.max' => 'A descrição passa de '.number_format(self::MAX_DESCRIPTION, 0, ',', '.').' caracteres.',
            'subtasks.max' => 'Uma tarefa tem até '.self::MAX_STEPS.' etapas.',
            'subtasks.*.title.max' => 'O nome da etapa passa de 255 caracteres.',
            'items.max' => 'Reordene até '.self::MAX_REORDER.' tarefas por vez.',
        ];
    }

    /**
     * O que todo TaskResource carrega: a categoria (nunca cai em "Outros"),
     * as etapas, os bastões, quem está com a tarefa e o tamanho do time.
     */
    public const RESOURCE_RELATIONS = [
        'category',
        'subtasks',
        'batons.user:id,name',
        'batons.noter:id,name',
        'assignee:id,name',
        'project:id,title',
        'project.members:id,project_id',
    ];

    protected $fillable = [
        'user_id',
        'category_id',
        // No máximo um projeto (ADR-025)
        'project_id',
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
        'comments',
        // Mensagem da conversa que virou esta tarefa (ADR-028)
        'source_message_id',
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

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Quem está com a tarefa (ADR-027): no máximo uma pessoa.
     *
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /** @return HasMany<Baton, $this> */
    public function batons(): HasMany
    {
        return $this->hasMany(Baton::class);
    }

    /** @return HasMany<WorkSession, $this> */
    public function workSessions(): HasMany
    {
        return $this->hasMany(WorkSession::class);
    }

    /** @return HasMany<TaskDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(TaskDelivery::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return HasMany<Subtask, $this> */
    public function subtasks(): HasMany
    {
        return $this->hasMany(Subtask::class)->orderBy('order');
    }
}
