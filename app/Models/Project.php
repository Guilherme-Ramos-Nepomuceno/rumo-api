<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Um projeto junta tarefas com começo, prazo e fim (ADR-025). Uma tarefa
 * pertence a no máximo um projeto (`tasks.project_id`).
 */
class Project extends Model
{
    use HasFactory, HasUuids;

    /** Ativo, concluído ou arquivado (o antigo "abandonado"), como regra "in:" de validação. */
    public const STATUSES_RULE = 'active,completed,archived';

    protected $fillable = [
        'user_id',
        'category_id',
        'title',
        'description',
        'target_date',
        'status',
    ];

    protected $attributes = [
        'status' => 'active',
    ];

    protected $casts = [
        'target_date' => 'date',
    ];

    protected static function booted(): void
    {
        // Quem cria o projeto é dono dele (ADR-026)
        static::created(function (Project $project) {
            $project->members()->create(['user_id' => $project->user_id, 'role' => ProjectMember::OWNER]);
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

    /** @return HasMany<ProjectMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(ProjectMember::class);
    }

    /** @return HasMany<ProjectInvite, $this> */
    public function invites(): HasMany
    {
        return $this->hasMany(ProjectInvite::class);
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * Números do projeto, das tarefas carregadas com as etapas. O progresso é
     * trabalho feito sobre trabalho total, nunca a média dos percentuais: a
     * tarefa sem etapas vale uma unidade, e a com etapas vale uma por etapa.
     * Tarefa concluída não tem mais nada a fazer, então conta tudo como feito,
     * mesmo a etapa que a pessoa disse não ter feito.
     *
     * @return array{task_count: int, completed_task_count: int, work_total: int, work_done: int, elapsed_time: int}
     */
    public function summary(): array
    {
        $summary = ['task_count' => 0, 'completed_task_count' => 0, 'work_total' => 0, 'work_done' => 0, 'elapsed_time' => 0];

        foreach ($this->tasks as $task) {
            $completed = $task->status === 'completed';
            $steps = $task->subtasks;
            $units = max(1, $steps->count());

            $summary['task_count']++;
            $summary['completed_task_count'] += $completed ? 1 : 0;
            $summary['work_total'] += $units;
            $summary['work_done'] += $completed ? $units : $steps->where('completed', true)->count();
            $summary['elapsed_time'] += (int) $task->elapsed_time;
        }

        return $summary;
    }
}
