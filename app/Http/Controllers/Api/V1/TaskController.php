<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\TaskResource;
use App\Http\Resources\CategoryResource;
use App\Models\Task;
use App\Services\TaskProgressService;
use App\Services\KanbanSortService;
use App\Services\TaskRecurrenceService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    protected $progressService;
    protected $sortService;
    protected $recurrenceService;

    public function __construct(
        TaskProgressService $progressService,
        KanbanSortService $sortService,
        TaskRecurrenceService $recurrenceService
    ) {
        $this->progressService = $progressService;
        $this->sortService = $sortService;
        $this->recurrenceService = $recurrenceService;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $tasks = $user->tasks()
            ->with(['category', 'subtasks'])
            ->where('status', '!=', 'completed')
            ->orderBy('order')
            ->get();

        $categories = $user->categories()->get();
        $activityCount = $user->tasks()->where('status', 'completed')->count();

        return response()->json([
            'data' => TaskResource::collection($tasks),
            'categories' => CategoryResource::collection($categories),
            'activity_count' => $activityCount
        ]);
    }

    public function history(Request $request)
    {
        $validated = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date'   => 'nullable|date_format:Y-m-d',
            'page'       => 'nullable|integer|min:1',
        ]);

        $query = $request->user()->tasks()
            ->where('status', 'completed');

        // Dias inteiros no fuso do usuário: o end_date inclui o próprio dia
        $tz = $this->userTimezone($request);
        if (!empty($validated['start_date'])) {
            $query->where('completed_at', '>=', Carbon::parse($validated['start_date'], $tz)->startOfDay()->utc());
        }

        if (!empty($validated['end_date'])) {
            $query->where('completed_at', '<=', Carbon::parse($validated['end_date'], $tz)->endOfDay()->utc());
        }

        // Totais de todo o histórico (não só da página), para o cabeçalho
        $stats = [
            'total' => (clone $query)->count(),
            'total_time_seconds' => (int) (clone $query)->sum('elapsed_time'),
            'avg_satisfaction' => ($avg = (clone $query)->whereNotNull('actual_satisfaction')->avg('actual_satisfaction')) !== null
                ? round((float) $avg, 2)
                : null,
        ];

        return TaskResource::collection($query->with(['category'])->latest('completed_at')->paginate(20))
            ->additional(['stats' => $stats]);
    }


    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|in:pending,in-progress,paused,completed',
            'category_id' => 'nullable|string',
            'start_date' => 'required|date',
            'end_date' => 'required|date',
            'start_time' => 'nullable|string',
            'end_time' => 'nullable|string',
            'estimated_time' => 'nullable|integer',
            'expected_difficulty' => 'nullable|string',
            'expected_satisfaction' => 'nullable|integer',
            'is_periodic' => 'boolean',
            'periodic_value' => 'nullable|integer',
            'periodic_unit' => 'nullable|in:days,weeks,months',
            'subtasks' => 'nullable|array',
            'subtasks.*.title' => 'required|string',
            'subtasks.*.estimated_time' => 'required|integer',
        ]);

        $data['category_id']   = \App\Models\Category::resolveId($data['category_id'] ?? null);
        $data['estimated_time'] = $data['estimated_time'] ?? 0;
        $data['elapsed_time']   = 0;

        return DB::transaction(function () use ($data, $request) {
            $task = $request->user()->tasks()->create(collect($data)->except('subtasks')->toArray());

            if (isset($data['subtasks'])) {
                foreach ($data['subtasks'] as $index => $subtaskData) {
                    $task->subtasks()->create(array_merge($subtaskData, ['order' => $index]));
                }
            }

            $this->progressService->updateTaskProgress($task);

            return new TaskResource($task->load(['category', 'subtasks']));
        });
    }

    public function show(Task $task)
    {
        Gate::authorize('view', $task);
        return new TaskResource($task->load(['category', 'subtasks']));
    }

    public function update(Request $request, Task $task)
    {
        Gate::authorize('update', $task);

        $data = $request->validate([
            'title' => 'string|max:255',
            'description' => 'nullable|string',
            'status' => 'in:pending,in-progress,paused,completed',
            'category_id' => 'nullable|string', // Flexível
            'progress' => 'integer|min:0|max:100',
            'actual_difficulty' => 'nullable|string',
            'actual_satisfaction' => 'nullable|integer',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'start_time' => 'nullable|string',
            'end_time' => 'nullable|string',
            'estimated_time' => 'nullable|integer',
            'elapsed_time' => 'nullable|integer',
            'active_started_at' => 'nullable',
            'is_periodic' => 'nullable|boolean',
            'periodic_value' => 'nullable|integer',
            'periodic_unit' => 'nullable|in:days,weeks,months',
            'current_subtask_index' => 'nullable|integer',
            'subtasks' => 'nullable|array',
            'subtasks.*.id' => 'nullable|uuid',
            'subtasks.*.title' => 'required|string',
            'subtasks.*.estimated_time' => 'required|integer',
            'subtasks.*.completed' => 'boolean',
        ]);

        if (array_key_exists('category_id', $data)) {
            $data['category_id'] = \App\Models\Category::resolveId($data['category_id']);
        }

        return DB::transaction(function () use ($task, $data) {
            // Status antes da edição: a recorrência só dispara na transição para completed
            $wasCompleted = $task->status === 'completed';

            $taskData = collect($data)->except('subtasks')->toArray();

            // active_started_at pode chegar como ms (número) — converter para datetime
            if (array_key_exists('active_started_at', $taskData) && is_numeric($taskData['active_started_at'])) {
                $ms = (int) $taskData['active_started_at'];
                $taskData['active_started_at'] = \Carbon\Carbon::createFromTimestampMs($ms);
            }

            // elapsed_time e estimated_time são NOT NULL no banco — nunca deixar null passar
            if (array_key_exists('elapsed_time', $taskData) && $taskData['elapsed_time'] === null) {
                $taskData['elapsed_time'] = $task->elapsed_time ?? 0;
            }
            if (array_key_exists('estimated_time', $taskData) && $taskData['estimated_time'] === null) {
                $taskData['estimated_time'] = $task->estimated_time ?? 0;
            }

            // Se o status mudar para completed e não tiver data de conclusão, define agora
            if (isset($taskData['status']) && $taskData['status'] === 'completed' && !$task->completed_at) {
                $taskData['completed_at'] = now();
            }

            $task->update($taskData);

            if (isset($data['subtasks'])) {
                $incomingIds = collect($data['subtasks'])->pluck('id')->filter()->toArray();
                
                // Remover subtasks que não estão no payload
                $task->subtasks()->whereNotIn('id', $incomingIds)->delete();

                foreach ($data['subtasks'] as $index => $subtaskData) {
                    // Limpar dados de subtask para evitar conflitos de massa
                    $subDataClean = collect($subtaskData)->except(['task_id', 'created_at', 'updated_at'])->toArray();

                    if (isset($subtaskData['id'])) {
                        $task->subtasks()->where('id', $subtaskData['id'])->update(
                            array_merge($subDataClean, ['order' => $index])
                        );
                    } else {
                        $task->subtasks()->create(
                            array_merge($subDataClean, ['order' => $index])
                        );
                    }
                }
                
                // Recalcular progresso
                $this->progressService->updateTaskProgress($task);
            }

            // Se o status mudou para completed, disparar lógica de conclusão e recorrência
            if ($task->status === 'completed') {
                $task->subtasks()->where('completed', false)->update([
                    'completed' => true,
                    'completed_at' => now()
                ]);
                if (! $wasCompleted) {
                    $this->recurrenceService->handleRecurrence($task);
                }
            }

            return new TaskResource($task->load(['category', 'subtasks']));
        });
    }

    public function complete(Request $request, Task $task)
    {
        Gate::authorize('update', $task);

        $data = $request->validate([
            'actual_difficulty' => 'required|string',
            'actual_satisfaction' => 'required|integer',
        ]);

        // Idempotente: concluir de novo uma tarefa já concluída não altera nada
        // (nem completed_at) e não gera outra ocorrência periódica.
        if ($task->status === 'completed') {
            return new TaskResource($task->load(['category', 'subtasks']));
        }

        return DB::transaction(function () use ($task, $data) {
            $task->update(array_merge($data, [
                'status' => 'completed',
                'progress' => 100,
                'completed_at' => now(),
            ]));

            // Marcar subtasks restantes como completas
            $task->subtasks()->where('completed', false)->update([
                'completed' => true,
                'completed_at' => now()
            ]);

            // Trata recorrência
            $this->recurrenceService->handleRecurrence($task);

            return new TaskResource($task->load(['category', 'subtasks']));
        });
    }

    public function reorder(Request $request)
    {
        $data = $request->validate([
            'items' => 'required|array',
            'items.*.id' => [
                'required',
                'uuid',
                Rule::exists('tasks', 'id')->where('user_id', $request->user()->id),
            ],
            'items.*.order' => 'required|integer',
            'items.*.status' => 'required|in:pending,in-progress,paused,completed',
        ]);

        $this->sortService->reorderTasks($data['items'], $request->user()->id);

        return response()->json(['message' => 'Tasks reordered successfully']);
    }

    public function destroy(Task $task)
    {
        Gate::authorize('delete', $task);
        $task->delete();
        return response()->json(null, 204);
    }

    public function clear(Request $request)
    {
        $request->user()->tasks()->delete();
        return response()->json(['message' => 'All tasks cleared successfully'], 200);
    }
}
