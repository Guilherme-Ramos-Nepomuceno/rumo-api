<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Uma tarefa mandada para alguém do projeto (ADR-027). Quem recebe aceita (a
 * tarefa vai para o Kanban dela) ou recusa com um motivo curto. Para quem
 * ainda não está no projeto, fica presa ao e-mail até o convite ser aceito.
 *
 * @property string|null $to_user_id
 * @property-read User|null $sender
 * @property-read User|null $recipient
 * @property Carbon|null $answered_at
 * @property Carbon $created_at
 */
class TaskDelivery extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const CANCELED = 'canceled';

    protected $fillable = ['task_id', 'from_user_id', 'to_user_id', 'to_email', 'note', 'status', 'decline_reason', 'answered_at'];

    protected $attributes = ['status' => self::PENDING];

    protected $casts = ['answered_at' => 'datetime'];

    /**
     * @param  Builder<TaskDelivery>  $query
     * @return Builder<TaskDelivery>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::PENDING);
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }
}
