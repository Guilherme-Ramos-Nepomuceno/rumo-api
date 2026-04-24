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

        return DB::transaction(function () use ($queue, $request) {
            $user = $request->user();
            $results = [];

            foreach ($queue as $item) {
                try {
                    $action = $item['action'] ?? null;
                    $payload = $item['payload'] ?? [];
                    
                    switch ($action) {
                        case 'create_task':
                        case 'update_task':
                            $task = null;
                            if (isset($payload['id'])) {
                                $task = $user->tasks()->find($payload['id']);
                            }
                            
                            // Remove IDs de relacionamento se vierem como objetos ou nulos malformados
                            unset($payload['user_id']); 

                            $subtasksData = $payload['subtasks'] ?? null;
                            $taskData = collect($payload)->except(['subtasks', 'user_id'])->toArray();

                            // Tentar mapear category_id usando o helper centralizado
                            if (isset($taskData['category_id'])) {
                                $taskData['category_id'] = \App\Models\Category::resolveId($taskData['category_id']);
                            }

                            if ($task) {
                                // Se o status mudar para in-progress e não tiver data de início, define agora
                                if (isset($taskData['status']) && $taskData['status'] === 'in-progress' && !$task->start_date) {
                                    $taskData['start_date'] = now();
                                }
                                // Se o status mudar para completed e não tiver data de conclusão, define agora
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

                            // Tratar recorrência se a task foi completada nesta ação
                            if ($task->status === 'completed') {
                                // Garantir que subtasks também estão completas
                                $task->subtasks()->where('completed', false)->update([
                                    'completed' => true,
                                    'completed_at' => now()
                                ]);
                                app(\App\Services\TaskRecurrenceService::class)->handleRecurrence($task);
                            }

                            // Sincronizar subtasks se presentes
                            if ($subtasksData !== null) {
                                $incomingIds = collect($subtasksData)->pluck('id')->filter()->toArray();
                                $task->subtasks()->whereNotIn('id', $incomingIds)->delete();

                                foreach ($subtasksData as $index => $subData) {
                                    // Limpar dados de subtask para evitar conflitos de massa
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

                            $results[] = ['action' => $action, 'status' => 'success', 'id' => $task->id];
                            break;

                        case 'subtask_tick':
                            if (isset($payload['id'])) {
                                $subtask = \App\Models\Subtask::whereHas('task', function($q) use ($user) {
                                    $q->where('user_id', $user->id);
                                })->find($payload['id']);
                                
                                if ($subtask) {
                                    $progressService = app(\App\Services\TaskProgressService::class);
                                    $task = $progressService->tickSubtask(
                                        $subtask, 
                                        $payload['elapsed_time_increment'] ?? 0
                                    );
                                    $results[] = ['action' => $action, 'status' => 'success', 'id' => $subtask->id];
                                }
                            }
                            break;

                        case 'complete_task':
                            if (isset($payload['id'])) {
                                $task = $user->tasks()->find($payload['id']);
                                if ($task) {
                                    $task->update([
                                        'status' => 'completed',
                                        'progress' => 100,
                                        'completed_at' => now(),
                                        'actual_difficulty' => $payload['actual_difficulty'] ?? $task->actual_difficulty,
                                        'actual_satisfaction' => $payload['actual_satisfaction'] ?? $task->actual_satisfaction,
                                    ]);
                                    
                                    // Garantir subtasks completas e disparar recorrência
                                    $task->subtasks()->where('completed', false)->update([
                                        'completed' => true,
                                        'completed_at' => now()
                                    ]);
                                    app(\App\Services\TaskRecurrenceService::class)->handleRecurrence($task);
                                    
                                    $results[] = ['action' => $action, 'status' => 'success', 'id' => $task->id];
                                }
                            }
                            break;

                        case 'delete_task':
                            if (isset($payload['id'])) {
                                $user->tasks()->where('id', $payload['id'])->delete();
                                $results[] = ['action' => $action, 'status' => 'success', 'id' => $payload['id']];
                            }
                            break;

                        case 'category_create':
                            $existing = $user->categories()->where('label', $payload['label'])->first();
                            if ($existing) {
                                $results[] = ['action' => $action, 'status' => 'success', 'id' => $existing->id, 'message' => 'Category already exists'];
                            } else {
                                $category = $user->categories()->create($payload);
                                $results[] = ['action' => $action, 'status' => 'success', 'id' => $category->id];
                            }
                            break;

                        case 'user_update':
                            $user->update($payload);
                            $results[] = ['action' => $action, 'status' => 'success'];
                            break;

                        default:
                            $results[] = ['action' => $action, 'status' => 'ignored', 'message' => 'Unknown action'];
                            break;
                    }
                } catch (\Exception $e) {
                    $results[] = [
                        'action' => $action ?? 'unknown',
                        'status' => 'error',
                        'message' => $e->getMessage(),
                        'payload_id' => $payload['id'] ?? null
                    ];
                }
            }

            return response()->json([
                'message' => 'Sync completed',
                'results' => $results,
                'user' => $user->fresh()
            ]);
        });
    }
  }
