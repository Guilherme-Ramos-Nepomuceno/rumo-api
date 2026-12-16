<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Contador no Início (ADR-013): água, leitura ou um que a pessoa criou. Sem
 * meta, ainda não foi configurado, e o Início mostra o que ele faz.
 */
class Counter extends Model
{
    use HasUuids;

    public const KINDS = ['water', 'reading', 'custom'];

    public const MEASURES = ['ml', 'pages', 'time', 'count'];

    protected $fillable = ['user_id', 'kind', 'label', 'measure', 'unit_label', 'step', 'daily_goal', 'enabled', 'position'];

    protected $casts = [
        'step' => 'integer',
        'daily_goal' => 'integer',
        'enabled' => 'boolean',
        'position' => 'integer',
    ];

    protected $hidden = ['user_id'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<CounterEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(CounterEntry::class);
    }

    /** Medidas que o contador aceita: as do pronto, ou qualquer uma no personalizado. @return array<int, string> */
    public function allowedMeasures(): array
    {
        return config("focus_areas.counters.{$this->kind}.measures") ?? self::MEASURES;
    }
}
