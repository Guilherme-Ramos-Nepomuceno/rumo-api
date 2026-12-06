<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class LlmUsage extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'provider',
        'model',
        'purpose',
        'input_tokens',
        'output_tokens',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];
}
