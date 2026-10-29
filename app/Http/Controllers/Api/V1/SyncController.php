<?php

namespace App\Http\Controllers\Api\V1;

  use App\Http\Controllers\Controller;
  use App\Http\Resources\TaskResource;
  use App\Http\Resources\CategoryResource;
  use Illuminate\Http\Request;
  use Illuminate\Support\Facades\DB;

  class SyncController extends Controller
  {
      public function sync(Request $request)
    {
        // O front envia um array de ações (queue)
        $queue = $request->all();

        if (!is_array($queue)) {
            return response()->json(['message' => 'Invalid queue format'], 400);
        }

        $user = $request->user();
        $results = [];

        foreach ($queue as $item) {
            $action = $item['action'] ?? null;
            $payload = $item['payload'] ?? [];

            try {
                // Cada ação tem sua própria transação — uma falha não aborta as demais
                $result = DB::transaction(function () use ($action, $payload, $user) {
                    switch ($action) {
                        case 'create_task':
                        case 'update_task':
                            $task = null;
                            if (isset($payload['id'])) {
                                $task = $user->tasks()->find($payload['id']);
                            }

                            // Status antes da edição: a recorrência só dispara na transição para completed
                            $wasCompleted = $task?->status === 'completed';

                            unset($payload['user_id']);

                            $subtasksData = $payload['subtasks'] ?? null;
                            $taskData = collect($payload)->except(['subtasks', 'user_id'])->toArray();

                            if (isset($taskData['category_id'])) {
                                $taskData['category_id'] = \App\Models\Category::resolveId($taskData['category_id']);
                            }

                            if ($task) {
                                if (isset($taskData['status']) && $taskData['status'] === 'in-progress' && !$task->start_date) {
                                    $taskData['start_date'] = now();
                                }
                                if (isset($taskData['status']) && $taskData['status'] === 'completed' && !$task->completed_at) {
                                    $taskData['completed_at'] = now();
                                }
                                $task->update($taskData);
                            } else {
                                if (isset($taskData['status']) && $taskData['status'] === 'in-progress' && !isset($taskData['start_date'])) {
                                    $taskData['start_date'] = now();
                                }
                                if (isset($taskData['status']) && $taskData['status'] === 'completed' && !isset($taskData['completed_at'])) {
                                    $taskData['completed_at'] = now();
                                }
                                $task = $user->tasks()->create($taskData);
                            }

                            if ($task->status === 'completed') {
                                $task->subtasks()->where('completed', false)->update([
                                    'completed' => true,
                                    'completed_at' => now()
                                ]);
                                if (! $wasCompleted) {
                                    app(\App\Services\TaskRecurrenceService::class)->handleRecurrence($task);
                                }
                            }

                            if ($subtasksData !== null) {
                                $incomingIds = collect($subtasksData)->pluck('id')->filter()->toArray();
                                $task->subtasks()->whereNotIn('id', $incomingIds)->delete();

                                foreach ($subtasksData as $index => $subData) {
                                    $subDataClean = collect($subData)->except(['task_id', 'created_at', 'updated_at'])->toArray();

                                    if (isset($subData['id'])) {
                                        $task->subtasks()->where('id', $subData['id'])->update(
                                            array_merge($subDataClean, ['order' => $index])
                                        );
                                    } else {
                                        $task->subtasks()->create(
                                            array_merge($subDataClean, ['order' => $index])
                                        );
                                    }
                                }
                                app(\App\Services\TaskProgressService::class)->updateTaskProgress($task);
                            }

                            return ['action' => $action, 'status' => 'success', 'id' => $task->id];

                        case 'subtask_tick':
                            if (isset($payload['id'])) {
                                $subtask = \App\Models\Subtask::whereHas('task', function ($q) use ($user) {
                                    $q->where('user_id', $user->id);
                                })->find($payload['id']);

                                if ($subtask) {
                                    $progressService = app(\App\Services\TaskProgressService::class);
                                    $progressService->tickSubtask(
                                        $subtask,
                                        $payload['elapsed_time_increment'] ?? 0
                                    );
                                    return ['action' => $action, 'status' => 'success', 'id' => $subtask->id];
                                }
                            }
                            return ['action' => $action, 'status' => 'ignored', 'message' => 'Subtask not found'];

                        case 'complete_task':
                            if (isset($payload['id'])) {
                                $task = $user->tasks()->find($payload['id']);
                                // Idempotente (ex.: retry da fila offline): tarefa já concluída
                                // não é alterada e não gera outra ocorrência periódica.
                                if ($task && $task->status === 'completed') {
                                    return ['action' => $action, 'status' => 'success', 'id' => $task->id, 'message' => 'Task already completed'];
                                }
                                if ($task) {
                                    $task->update([
                                        'status' => 'completed',
                                        'progress' => 100,
                                        'completed_at' => now(),
                                        'actual_difficulty' => $payload['actual_difficulty'] ?? $task->actual_difficulty,
                                        'actual_satisfaction' => $payload['actual_satisfaction'] ?? $task->actual_satisfaction,
                                    ]);
                                    $task->subtasks()->where('completed', false)->update([
                                        'completed' => true,
                                        'completed_at' => now()
                                    ]);
                                    app(\App\Services\TaskRecurrenceService::class)->handleRecurrence($task);
                                    return ['action' => $action, 'status' => 'success', 'id' => $task->id];
                                }
                            }
                            return ['action' => $action, 'status' => 'ignored', 'message' => 'Task not found'];

                        case 'delete_task':
                            if (isset($payload['id'])) {
                                $user->tasks()->where('id', $payload['id'])->delete();
                                return ['action' => $action, 'status' => 'success', 'id' => $payload['id']];
                            }
                            return ['action' => $action, 'status' => 'ignored', 'message' => 'No id provided'];

                        case 'category_create':
                            $existing = $user->categories()->where('label', $payload['label'])->first();
                            if ($existing) {
                                return ['action' => $action, 'status' => 'success', 'id' => $existing->id, 'message' => 'Category already exists'];
                            }
                            $category = new \App\Models\Category([
                                'label' => $payload['label'] ?? '',
                                'color' => $payload['color'] ?? '#6366f1',
                                'icon'  => $payload['icon'] ?? null,
                                'is_system' => false,
                            ]);
                            if (isset($payload['id'])) {
                                $category->id = $payload['id'];
                            }
                            $user->categories()->save($category);
                            return ['action' => $action, 'status' => 'success', 'id' => $category->id];

                        case 'user_update':
                            $user->update(['name' => $payload['name'] ?? $user->name]);
                            return ['action' => $action, 'status' => 'success'];

                        case 'attach_task_to_objective':
                            if (isset($payload['objective_id'], $payload['task_id'])) {
                                $objective = $user->objectives()->find($payload['objective_id']);
                                $task = $user->tasks()->find($payload['task_id']);
                                if ($objective && $task) {
                                    $objective->tasks()->syncWithoutDetaching([$task->id]);
                                    $objective->recalculateProgress();
                                    return ['action' => $action, 'status' => 'success'];
                                }
                            }
                            return ['action' => $action, 'status' => 'ignored', 'message' => 'Objective or task not found'];

                        default:
                            return ['action' => $action, 'status' => 'ignored', 'message' => 'Unknown action'];
                    }
                });

                $results[] = $result;

            } catch (\Exception $e) {
                // A transação desta ação foi revertida; as demais continuam
                $results[] = [
                    'action'     => $action ?? 'unknown',
                    'status'     => 'error',
                    'message'    => config('app.debug') ? $e->getMessage() : 'Action failed',
                    'payload_id' => $payload['id'] ?? null,
                ];
            }
        }

        return response()->json([
            'message' => 'Sync completed',
            'results' => $results,
            'user'    => $user->fresh(), // executado fora de qualquer transação individual
        ]);
    }

  }
