<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * O código de 6 dígitos que confirma um e-mail (ADR-026). Só o hash fica
 * guardado; um código pendente por pessoa. Quem cria e confere é
 * App\Account\EmailConfirmation.
 *
 * @property Carbon $expires_at
 * @property Carbon $created_at
 */
class EmailCode extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'email', 'purpose', 'code_hash', 'attempts', 'expires_at'];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'attempts' => 'integer',
        'expires_at' => 'datetime',
    ];
}
