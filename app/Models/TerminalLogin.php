<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Um pedido de `rumo login` (ADR-030): o terminal mostra o código curto, a
 * pessoa aprova no navegador e o terminal troca o pedido pelo token, uma vez.
 * Quem mexe é App\Terminal\Terminal.
 *
 * @property string $device_name
 * @property string $user_code
 * @property string|null $user_id
 * @property string|null $scope
 * @property bool $all_projects
 * @property list<string>|null $project_ids
 * @property Carbon|null $approved_at
 * @property Carbon|null $denied_at
 * @property Carbon|null $consumed_at
 * @property Carbon $expires_at
 * @property Carbon $created_at
 */
class TerminalLogin extends Model
{
    use HasUuids;

    protected $fillable = [
        'device_name', 'user_code', 'device_code_hash', 'user_id', 'scope',
        'all_projects', 'project_ids', 'approved_at', 'denied_at', 'consumed_at', 'expires_at',
    ];

    protected $hidden = ['device_code_hash'];

    protected $casts = [
        'all_projects' => 'boolean',
        'project_ids' => 'array',
        'approved_at' => 'datetime',
        'denied_at' => 'datetime',
        'consumed_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Ainda à espera da pessoa: nem aprovado, nem recusado, nem vencido. */
    public function isPending(): bool
    {
        return $this->approved_at === null && $this->denied_at === null && $this->expires_at->isFuture();
    }
}
