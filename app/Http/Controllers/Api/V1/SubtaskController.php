<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\TaskResource;
use App\Models\Subtask;
use App\Services\TaskProgressService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Request;

class SubtaskController extends Controller
{
    protected $progressService;

    public function __construct(TaskProgressService $progressService)
    {
        $this->progressService = $progressService;
    }

    public function tick(Request $request, Subtask $subtask)
    {
        Gate::authorize('update', $subtask->task);

        $data = $request->validate([
            'elapsed_time_increment' => 'nullable|integer'
        ]);

        $task = $this->progressService->tickSubtask(
            $subtask, 
            $data['elapsed_time_increment'] ?? 0
        );

        return new TaskResource($task->load('subtasks'));
    }
}
