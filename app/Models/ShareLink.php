<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Link público de compartilhamento (ADR-012). O token é a única chave: quem tem
 * o link vê o item, só de leitura, até ele vencer ou ser desativado.
 */
class ShareLink extends Model
{
    use HasUuids;

    public const KINDS = ['task', 'habit'];

    // Extras que a pessoa pode marcar (R4.2)
    public const EXTRAS = ['time', 'rating', 'comments'];

    public const EXPIRES_IN_DAYS = [1, 7, 30];

    protected $fillable = ['user_id', 'token', 'kind', 'target_id', 'includes', 'timezone', 'expires_at'];

    protected $casts = [
        'includes' => 'array',
        'expires_at' => 'datetime',
    ];

    protected $hidden = ['user_id'];

    /** 32 caracteres hexadecimais: 128 bits aleatórios, impossível de adivinhar. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function includes(string $extra): bool
    {
        return in_array($extra, $this->includes ?? [], true);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Válidos: sem validade ou com validade no futuro. */
    public function scopeActive($query)
    {
        return $query->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
