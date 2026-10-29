<?php

namespace App\Services;

use App\Models\Task;
use Carbon\Carbon;

class TaskRecurrenceService
{
    /**
     * Se a tarefa for periódica, cria um clone para a próxima ocorrência.
     */
    public function handleRecurrence(Task $task): ?Task
    {
        if (!$task->is_periodic || !$task->periodic_unit || !$task->periodic_value) {
            return null;
        }

        $nextStartDate = Carbon::parse($task->start_date);
        $nextEndDate = Carbon::parse($task->end_date);

        switch ($task->periodic_unit) {
            case 'days':
                $nextStartDate->addDays($task->periodic_value);
                $nextEndDate->addDays($task->periodic_value);
                break;
            case 'weeks':
                $nextStartDate->addWeeks($task->periodic_value);
                $nextEndDate->addWeeks($task->periodic_value);
                break;
            case 'months':
                $nextStartDate->addMonthsNoOverflow($task->periodic_value);
                $nextEndDate->addMonthsNoOverflow($task->periodic_value);
                break;
        }

        // Criar clone limpo
        $newTask = $task->replicate([
            'completed_at', 
            'progress', 
            'elapsed_time',
            'current_subtask_index',
            // Avaliação e cronômetro pertencem à ocorrência concluída, não à próxima
            'actual_difficulty',
            'actual_satisfaction',
            'active_started_at',
        ]);

        $newTask->status = 'pending';
        $newTask->start_date = $nextStartDate;
        $newTask->end_date = $nextEndDate;
        $newTask->progress = 0;
        $newTask->elapsed_time = 0;
        $newTask->current_subtask_index = 0;
        $newTask->save();

        // Clonar subtasks também, mas resetadas
        foreach ($task->subtasks as $subtask) {
            $newSubtask = $subtask->replicate(['completed', 'completed_at', 'elapsed_time']);
            $newSubtask->task_id = $newTask->id;
            $newSubtask->completed = false;
            $newSubtask->elapsed_time = 0;
            $newSubtask->save();
        }

        return $newTask;
    }
}
