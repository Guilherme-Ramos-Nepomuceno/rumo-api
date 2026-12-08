<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * O bastão de uma tarefa sem etapas ou de uma etapa (ADR-027). Sem `user_id`,
 * está livre; com `user_id` e sem `parked_at`, a pessoa está trabalhando; com
 * `parked_at`, ela pausou e guardou. A chave única `key` é a trava no banco.
 * Quem mexe é App\Work\Batons.
 *
 * @property string|null $user_id
 * @property string|null $subtask_id
 * @property Carbon|null $taken_at
 * @property Carbon|null $parked_at
 * @property Carbon|null $released_at
 */
class Baton extends Model
{
    use HasUuids;

    protected $fillable = ['task_id', 'subtask_id', 'key', 'user_id', 'taken_at', 'parked_at', 'note', 'noted_by', 'released_at'];

    protected $casts = [
        'taken_at' => 'datetime',
        'parked_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public static function keyFor(Task $task, ?Subtask $step): string
    {
        return $step ? 'step:'.$step->id : 'task:'.$task->id;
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

    /** @return BelongsTo<User, $this> */
    public function noter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'noted_by');
    }
}
