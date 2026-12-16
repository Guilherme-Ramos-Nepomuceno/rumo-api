<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Uma mensagem da conversa de um projeto ou de uma tarefa dele (ADR-028), ou
 * uma linha de trabalho (`kind` event: concluiu, pegou o bastão, enviou).
 * Quem vê é decidido por App\Access\WorkAccess::messages(), que respeita de
 * quando cada pessoa vê a conversa.
 *
 * @property string $kind
 * @property string|null $body
 * @property list<string>|null $task_refs
 * @property Carbon|null $decided_at
 * @property Carbon|null $edited_at
 * @property Carbon|null $deleted_at
 * @property string|null $via
 * @property Carbon $created_at
 * @property-read User|null $author
 * @property-read User|null $decider
 */
class Message extends Model
{
    use HasUuids;

    public const MESSAGE = 'message';

    public const EVENT = 'event';

    /** Tamanho máximo de uma mensagem. */
    public const MAX = 4000;

    /** Microssegundos: a conversa pagina e busca o que mudou por eles. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'project_id', 'task_id', 'user_id', 'kind', 'event', 'body', 'task_refs',
        'decided_at', 'decided_by', 'edited_at', 'deleted_at', 'via',
    ];

    protected $casts = [
        'task_refs' => 'array',
        'decided_at' => 'datetime',
        'edited_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsToMany<User, $this> */
    public function mentioned(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'message_mentions');
    }

    /** @return HasMany<Task, $this> */
    public function spawnedTasks(): HasMany
    {
        return $this->hasMany(Task::class, 'source_message_id');
    }

    public function isOpenMessage(): bool
    {
        return $this->kind === self::MESSAGE && $this->deleted_at === null;
    }

    /** O instante exato, com microssegundos, para comparar no banco. */
    public function preciseCreatedAt(): string
    {
        return $this->created_at->format($this->dateFormat);
    }
}
