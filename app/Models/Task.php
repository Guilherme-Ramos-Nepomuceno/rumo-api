<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Task extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'user_id',
        'category_id',
        'title',
        'description',
        'status',
        'importance',
        'expected_difficulty',
        'actual_difficulty',
        'expected_satisfaction',
        'actual_satisfaction',
        'progress',
        'order',
        'start_date',
        'end_date',
        'start_time',
        'end_time',
        'estimated_time',
        'elapsed_time',
        'is_periodic',
        'periodic_value',
        'periodic_unit',
        'current_subtask_index',
        'completed_at',
    ];

    protected $casts = [
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'completed_at' => 'datetime',
        'is_periodic' => 'boolean',
        'progress' => 'integer',
        'order' => 'integer',
        'estimated_time' => 'integer',
        'elapsed_time' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function subtasks()
    {
        return $this->hasMany(Subtask::class)->orderBy('order');
    }

    public function tags()
    {
        // Usando uma relação manual ou tabela pivot simples conforme PRD
        return $this->hasMany(TaskTag::class);
    }
}
