<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaskTag extends Model
{
    public $timestamps = false;
    protected $primaryKey = null;
    public $incrementing = false;

    protected $fillable = [
        'task_id',
        'tag_name',
    ];

    public function task()
    {
        return $this->belongsTo(Task::class);
    }
}
