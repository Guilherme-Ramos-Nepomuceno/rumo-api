<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A energia do dia (PRD-004, fase 3): uma resposta, pouca, normal ou boa.
 * Linguagem neutra (ADR-003). Com pouca, os hábitos sugerem a versão mínima.
 */
class EnergyLevel extends Model
{
    use HasUuids;

    public const LEVELS = ['low', 'normal', 'good'];

    protected $fillable = ['user_id', 'date', 'level'];

    // date fica como string Y-m-d: é o dia do usuário, sem fuso
    protected $hidden = ['user_id'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
