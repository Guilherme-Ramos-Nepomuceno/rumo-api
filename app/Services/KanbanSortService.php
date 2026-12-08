<?php

namespace App\Services;

use App\Access\WorkAccess;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class KanbanSortService
{
    /**
     * Reordena uma lista de tarefas recebida do frontend.
     * Payload esperado: [ ['id' => uuid, 'order' => int, 'status' => string], ... ]
     * Só altera tarefas do Kanban da pessoa (WorkAccess::personalTasks): as
     * que ela criou e as que estão com ela.
     */
    public function reorderTasks(array $items, User $user): void
    {
        DB::transaction(function () use ($items, $user) {
            foreach ($items as $item) {
                Task::whereKey($item['id'])->whereIn('id', WorkAccess::personalTasks($user)->select('id'))->update([
                    'order' => $item['order'],
                    'status' => $item['status'],
                ]);
            }
        });
    }

    /**
     * Lógica de Shift: Ao inserir uma tarefa em uma posição, empurra as outras para baixo.
     * Só afeta a coluna ($status) do usuário informado.
     */
    public function shiftOrder(string $userId, string $status, int $fromOrder, int $toOrder): void
    {
        // Simplificação: o Laravel permite atualizações em massa
        if ($fromOrder < $toOrder) {
            Task::where('user_id', $userId)
                ->where('status', $status)
                ->whereBetween('order', [$fromOrder + 1, $toOrder])
                ->decrement('order');
        } else {
            Task::where('user_id', $userId)
                ->where('status', $status)
                ->whereBetween('order', [$toOrder, $fromOrder - 1])
                ->increment('order');
        }
    }
}
