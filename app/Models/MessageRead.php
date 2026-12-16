<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Até onde a pessoa leu uma conversa (ADR-028): a do projeto (`project:{id}`)
 * ou a de uma tarefa (`task:{id}`). Conta as não lidas.
 *
 * @property Carbon $read_at
 */
class MessageRead extends Model
{
    use HasUuids;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['user_id', 'project_id', 'task_id', 'key', 'read_at'];

    protected $casts = ['read_at' => 'datetime'];
}
