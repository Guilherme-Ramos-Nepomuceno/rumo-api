<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Habit extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    // Igual ao default do banco, para valer já no model recém-criado. O estágio
    // não é mais lido (PRD-004); o hábito novo nasce em prática.
    protected $attributes = [
        'stage' => 'acting',
    ];

    // Hábitos sem funil (PRD-004, fase 4): as colunas do funil (estágio, importância,
    // questionário...) ficam no banco, sem leitura nem escrita, até a limpeza
    // depois do piloto.
    protected $fillable = [
        'user_id',
        'title',
        'paused_at',
        'start_date',
        'tracks_time',
        'quantity_unit',
        'weekly_target',
        'min_version',
        'std_version',
        'full_version',
        'if_then_plan',
        'environment_cue',
    ];

    // start_date fica como string Y-m-d: é o dia do usuário, sem fuso
    protected $casts = [
        'paused_at' => 'datetime',
        'tracks_time' => 'boolean',
        'weekly_target' => 'integer',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** @return HasMany<HabitCheckin, $this> */
    public function checkins(): HasMany
    {
        return $this->hasMany(HabitCheckin::class);
    }
}
