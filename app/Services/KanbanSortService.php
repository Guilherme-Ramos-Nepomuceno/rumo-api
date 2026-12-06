<?php

namespace App\Services;

use App\Models\Task;
use Illuminate\Support\Facades\DB;

class KanbanSortService
{
    /**
     * Reordena uma lista de tarefas recebida do frontend.
     * Payload esperado: [ ['id' => uuid, 'order' => int, 'status' => string], ... ]
     * Só altera tarefas que pertencem ao usuário informado.
     */
    public function reorderTasks(array $items, string $userId): void
    {
        DB::transaction(function () use ($items, $userId) {
            foreach ($items as $item) {
                Task::where('id', $item['id'])->where('user_id', $userId)->update([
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
