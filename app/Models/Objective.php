<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Objective extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'user_id',
        'category_id',
        'title',
        'description',
        'target_date',
        'status',
        'progress',
    ];

    protected $casts = [
        'target_date' => 'datetime',
        'progress'    => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function tasks()
    {
        return $this->belongsToMany(Task::class, 'objective_task');
    }

    public function recalculateProgress(): void
    {
        $total     = $this->tasks()->count();
        $completed = $this->tasks()->where('status', 'completed')->count();
        $progress  = $total > 0 ? (int) round($completed / $total * 100) : 0;
        $this->update(['progress' => $progress]);
    }
}
