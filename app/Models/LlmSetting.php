<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class LlmSetting extends Model
{
    use HasUuids;

    // api_key_encrypted nunca sai da API: só o booleano has_key
    protected $fillable = [
        'user_id',
        'provider',
        'model',
        'api_key_encrypted',
    ];

    protected $hidden = [
        'api_key_encrypted',
    ];
}
