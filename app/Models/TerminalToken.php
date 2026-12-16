<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * O token pessoal de um terminal (ADR-030). Só o hash fica no banco; o texto
 * sai uma vez, para o terminal que fez o pedido. `scope` é `read` (só GET) ou
 * `write`; sem `all_projects`, o token só alcança os projetos da lista, e
 * nenhuma tarefa sem projeto. Revogar é apagar a linha.
 *
 * @property string $user_id
 * @property string $name
 * @property string $scope
 * @property bool $all_projects
 * @property Carbon|null $last_used_at
 * @property Carbon $created_at
 */
class TerminalToken extends Model
{
    use HasUuids;

    public const READ = 'read';

    public const WRITE = 'write';

    protected $fillable = ['user_id', 'name', 'token_hash', 'scope', 'all_projects', 'last_used_at'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'all_projects' => 'boolean',
        'last_used_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsToMany<Project, $this> */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'terminal_token_projects');
    }

    public function canWrite(): bool
    {
        return $this->scope === self::WRITE;
    }
}
