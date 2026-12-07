<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Uma pessoa num projeto, como dono ou membro (ADR-026). Quem pode ver e
 * mexer no projeto e nas tarefas dele é decidido em App\Access\WorkAccess.
 * `sees_messages_since` é de quando a pessoa vê a conversa: vazio vê tudo.
 *
 * @property Carbon|null $sees_messages_since
 * @property Carbon $created_at
 */
class ProjectMember extends Model
{
    use HasUuids;

    public const OWNER = 'owner';

    public const MEMBER = 'member';

    protected $fillable = ['project_id', 'user_id', 'role', 'sees_messages_since'];

    protected $attributes = ['role' => self::MEMBER];

    protected $casts = ['sees_messages_since' => 'datetime'];

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
