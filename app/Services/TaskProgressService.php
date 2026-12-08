<?php

namespace App\Services;

use App\Models\Task;

class TaskProgressService
{
    /**
     * Recalcula o progresso da tarefa pai com base nas etapas.
     *
     * O tempo não passa por aqui: vem das sessões de trabalho (App\Work\WorkTime,
     * ADR-027). Somar as etapas aqui zerava o tempo sempre que a lista de etapas
     * era salva.
     */
    public function updateTaskProgress(Task $task): Task
    {
        $subtasks = $task->subtasks()->get();
        $totalSubtasks = $subtasks->count();

        if ($totalSubtasks === 0) {
            return $task;
        }

        $completedSubtasks = $subtasks->where('completed', true)->count();
        $task->progress = (int) (($completedSubtasks / $totalSubtasks) * 100);
        $task->save();

        return $task;
    }
}
