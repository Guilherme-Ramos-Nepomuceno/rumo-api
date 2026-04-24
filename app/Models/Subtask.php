<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Subtask extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'task_id',
        'title',
        'estimated_time',
        'elapsed_time',
        'completed',
        'order',
        'completed_at',
    ];

    protected $casts = [
        'completed' => 'boolean',
        'completed_at' => 'datetime',
        'estimated_time' => 'integer',
        'elapsed_time' => 'integer',
        'order' => 'integer',
    ];

    public function task()
    {
        return $this->belongsTo(Task::class);
    }
}
