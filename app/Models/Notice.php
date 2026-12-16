<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Um aviso do sino (ADR-026): uma frase pronta e, se houver, o caminho no app
 * para onde ele leva. Quem cria é App\Notices\Notifier.
 *
 * @property Carbon|null $read_at
 * @property Carbon|null $emailed_at quando foi no resumo diário por e-mail
 * @property Carbon $created_at
 */
class Notice extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'kind', 'text', 'link', 'read_at'];

    protected $casts = [
        'read_at' => 'datetime',
        'emailed_at' => 'datetime',
    ];
}
