<?php

namespace App\Services;

use App\Models\Task;
use App\Models\Subtask;

class TaskProgressService
{
    /**
     * Recalcula o progresso e o tempo decorrido da tarefa pai com base nas subtasks.
     */
    public function updateTaskProgress(Task $task): Task
    {
        $subtasks = $task->subtasks;
        $totalSubtasks = $subtasks->count();

        if ($totalSubtasks === 0) {
            return $task;
        }

        $completedSubtasks = $subtasks->where('completed', true)->count();
        $task->progress = (int) (($completedSubtasks / $totalSubtasks) * 100);

        // Atualiza tempo total decorrido baseado nas subtasks
        $task->elapsed_time = $subtasks->sum('elapsed_time');

        $task->save();

        return $task;
    }

    /**
     * Marca uma subtask como finalizada e dispara o recalculo da Task.
     */
    public function tickSubtask(Subtask $subtask, int $elapsedTimeIncrement = 0): Task
    {
        $subtask->completed = true;
        $subtask->completed_at = now();
        $subtask->elapsed_time += $elapsedTimeIncrement;
        $subtask->save();

        $task = $subtask->task;
        
        // Incrementar o index da subtask atual na task pai
        // Regra de negócio: as subtasks são lineares no mobile/kanban
        $task->current_subtask_index = $task->subtasks()->where('completed', true)->count();
        
        return $this->updateTaskProgress($task);
    }
}
