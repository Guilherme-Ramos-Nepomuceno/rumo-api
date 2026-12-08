<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Uma sessão de trabalho (ADR-027): quem, em qual tarefa ou etapa, de quando
 * até quando. Aberta enquanto `ended_at` está vazio. O tempo da tarefa e o da
 * etapa são a soma das sessões fechadas (App\Work\WorkTime).
 *
 * @property string|null $subtask_id
 * @property string|null $user_id
 * @property Carbon $started_at
 * @property Carbon|null $ended_at
 */
class WorkSession extends Model
{
    use HasUuids;

    protected $fillable = ['task_id', 'subtask_id', 'user_id', 'started_at', 'ended_at', 'manual', 'released', 'note'];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'manual' => 'boolean',
        'released' => 'boolean',
    ];

    public function seconds(): int
    {
        return max(0, (int) $this->started_at->diffInSeconds($this->ended_at ?? now()));
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
