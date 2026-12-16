<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Um convite para um projeto, preso a um e-mail (ADR-026). O token do link
 * fica só em hash; vence em 7 dias, vale uma vez e pode ser cancelado. Quem
 * aceita precisa estar logado com aquele e-mail, já confirmado.
 *
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $declined_at
 * @property Carbon|null $canceled_at
 */
class ProjectInvite extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const EXPIRED = 'expired';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const CANCELED = 'canceled';

    protected $fillable = ['project_id', 'email', 'invited_by', 'role', 'full_history', 'token_hash', 'expires_at'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'full_history' => 'boolean',
        'expires_at' => 'datetime',
        'accepted_at' => 'datetime',
        'declined_at' => 'datetime',
        'canceled_at' => 'datetime',
    ];

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Os que ainda podem ser aceitos.
     *
     * @param  Builder<ProjectInvite>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('accepted_at')->whereNull('declined_at')->whereNull('canceled_at')->where('expires_at', '>', now());
    }

    public function state(): string
    {
        return match (true) {
            $this->accepted_at !== null => self::ACCEPTED,
            $this->canceled_at !== null => self::CANCELED,
            $this->declined_at !== null => self::DECLINED,
            $this->expires_at->isPast() => self::EXPIRED,
            default => self::PENDING,
        };
    }

    /** O e-mail com o meio escondido: "c***@empresa.com". */
    public function emailHint(): string
    {
        [$local, $domain] = array_pad(explode('@', $this->email, 2), 2, '');

        return mb_substr($local, 0, 1).'***@'.$domain;
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
