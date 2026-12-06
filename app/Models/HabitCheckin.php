<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HabitCheckin extends Model
{
    use HasUuids;

    // Versões feitas e "não fiz"
    public const VERSIONS = ['min', 'std', 'full', 'skip'];

    // Dia que conta como feito na constância
    public const DONE_VERSIONS = ['min', 'std', 'full'];

    // actual_satisfaction e rating_source ficam no banco, sem leitura nem escrita (ADR-019)
    protected $fillable = [
        'habit_id',
        'date',
        'version',
        'quantity',
        'elapsed_seconds',
    ];

    // date fica como string Y-m-d: é o dia do usuário, sem fuso
    protected $casts = [
        'quantity' => 'float',
        'elapsed_seconds' => 'integer',
    ];

    /** @return BelongsTo<Habit, $this> */
    public function habit(): BelongsTo
    {
        return $this->belongsTo(Habit::class);
    }
}
