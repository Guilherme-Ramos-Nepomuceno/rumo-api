<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\TaskResource;
use App\Models\Subtask;
use App\Services\TaskProgressService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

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

        // O tempo da etapa vem do cronômetro da tarefa (TaskProgressService::settleStepTimes),
        // não de um número mandado pelo navegador: o front mandava 0 e a etapa ficava sem tempo.
        $task = $this->progressService->tickSubtask($subtask);

        return new TaskResource($task->load(['category', 'subtasks']));
    }
}
