<?php

namespace App\Services;

use App\Models\Task;
use Carbon\Carbon;

class TaskRecurrenceService
{
    /**
     * Dias até a próxima ocorrência semanal. Com dias escolhidos (0 = domingo
     * a 6 = sábado), é o próximo deles na mesma semana; se não houver, o
     * primeiro da semana que vem (ou de daqui a N semanas). Sem dias
     * escolhidos, o mesmo dia da semana N semanas depois.
     *
     * @param  array<int, int>  $weekdays
     */
    public static function daysToNextWeekly(int $weekday, array $weekdays, int $everyWeeks): int
    {
        $days = $weekdays === [] ? [$weekday] : $weekdays;
        sort($days);
        foreach ($days as $day) {
            if ($day > $weekday) {
                return $day - $weekday;
            }
        }

        return 7 * max(1, $everyWeeks) - $weekday + $days[0];
    }

    /**
     * Se a tarefa for periódica, cria um clone para a próxima ocorrência.
     * O fuso da pessoa decide o dia da semana do prazo.
     */
    public function handleRecurrence(Task $task, ?string $timezone = null): ?Task
    {
        // Hábito não vira mais tarefa (PRD-004, fase 4): uma tarefa antiga de hábito
        // termina e não gera a próxima ocorrência
        if (! $task->is_periodic || ! $task->periodic_unit || ! $task->periodic_value || $task->habit_id) {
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
                $weekday = Carbon::parse($task->end_date)->setTimezone($timezone ?? config('app.user_timezone'))->dayOfWeek;
                $days = self::daysToNextWeekly($weekday, $task->periodic_weekdays ?? [], (int) $task->periodic_value);
                $nextStartDate->addDays($days);
                $nextEndDate->addDays($days);
                break;
            case 'months':
                $nextStartDate->addMonthsNoOverflow($task->periodic_value);
                $nextEndDate->addMonthsNoOverflow($task->periodic_value);
                break;
        }

        // Todas as ocorrências levam o id da primeira: é a série da sequência
        // por atividade recorrente (PRD-002, seção 5). O clone copia o campo.
        if (! $task->series_id) {
            $task->forceFill(['series_id' => $task->id])->save();
        }

        // Criar clone limpo
        $newTask = $task->replicate([
            'completed_at',
            'progress',
            'elapsed_time',
            'current_subtask_index',
            // Avaliação e cronômetro pertencem à ocorrência concluída, não à próxima
            'actual_difficulty',
            // Saiu do app (ADR-019), mas a coluna existe: a ocorrência antiga não passa a dela adiante
            'actual_satisfaction',
            'rating_source',
            // Sem notas esperadas (PRD-004, fase 1): a série antiga não passa a dela adiante
            'expected_difficulty',
            'expected_satisfaction',
            'active_started_at',
            'quantity_done',
            'comments',
            // Sem quantidade na tarefa (PRD-004, fase 5): a próxima ocorrência é uma tarefa comum
            'quantity_target',
            'quantity_unit',
        ]);

        $newTask->status = 'pending';
        $newTask->start_date = $nextStartDate;
        $newTask->end_date = $nextEndDate;
        $newTask->progress = 0;
        $newTask->elapsed_time = 0;
        $newTask->current_subtask_index = 0;
        $newTask->quantity_done = 0;
        $newTask->save();

        // Clonar subtasks também, mas resetadas: a dificuldade da etapa é da ocorrência concluída (ADR-019)
        foreach ($task->subtasks as $subtask) {
            $newSubtask = $subtask->replicate(['completed', 'completed_at', 'elapsed_time', 'skipped', 'difficulty']);
            $newSubtask->task_id = $newTask->id;
            $newSubtask->completed = false;
            $newSubtask->skipped = false;
            $newSubtask->elapsed_time = 0;
            $newSubtask->save();
        }

        return $newTask;
    }
}
