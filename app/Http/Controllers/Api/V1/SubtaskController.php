<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\TaskResource;
use App\Models\Subtask;
use App\Models\Task;
use App\Services\TaskProgressService;
use App\Work\Batons;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SubtaskController extends Controller
{
    public function __construct(private readonly TaskProgressService $progressService) {}

    /**
     * "Próxima etapa" (ADR-027): o tempo da etapa é a soma das sessões nela,
     * nunca um número mandado pelo navegador. A etapa com o bastão de outra
     * pessoa volta 409.
     */
    public function tick(Request $request, Subtask $subtask)
    {
        Gate::authorize('update', $subtask->task);

        $task = Batons::tick($subtask, $request->user());
        $this->progressService->updateTaskProgress($task);

        return new TaskResource($task->load(Task::RESOURCE_RELATIONS));
    }
}
