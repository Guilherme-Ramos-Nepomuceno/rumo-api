<?php

namespace App\Services;

use App\Models\Subtask;
use App\Models\Task;

class TaskProgressService
{
    /**
     * Recalcula o progresso da tarefa pai com base nas etapas.
     *
     * O tempo decorrido da tarefa NÃO vem das etapas: o cronômetro da tarefa é a
     * fonte (elapsed_time + sessão em andamento). Somar as etapas aqui zerava o
     * tempo acumulado sempre que a lista de etapas era salva.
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

    /**
     * Marca uma etapa como feita, grava o tempo gasto nela e recalcula a tarefa.
     * Etapa já feita não muda: tocar de novo não soma tempo outra vez.
     */
    public function tickSubtask(Subtask $subtask): Task
    {
        $task = $subtask->task;

        if ($subtask->completed) {
            return $task;
        }

        $subtask->completed = true;
        $subtask->completed_at = now();
        $subtask->save();

        $this->settleStepTimes($task, [$subtask->id]);

        // As etapas são lineares no cartão: a atual é a próxima depois das feitas
        $task->current_subtask_index = $task->subtasks()->where('completed', true)->count();

        return $this->updateTaskProgress($task);
    }

    /**
     * Segundos no cronômetro da tarefa agora: o acumulado mais a sessão em
     * andamento (só em andamento e com início, a mesma regra do front).
     */
    public function elapsedNow(Task $task): int
    {
        $elapsed = (int) ($task->elapsed_time ?? 0);

        if ($task->status === 'in-progress' && $task->active_started_at) {
            $elapsed += max(0, (int) $task->active_started_at->diffInSeconds(now()));
        }

        return $elapsed;
    }

    /**
     * Tempo das etapas que acabaram de ser feitas (ids que estavam abertas antes
     * da operação). A primeira delas, pela ordem, fica com o que o cronômetro
     * correu desde a etapa anterior: tempo da tarefa menos o das etapas já feitas.
     * As outras fechadas junto ficam com zero (não se inventa uma divisão), e
     * tarefa sem tempo (tracks_time = false) não grava tempo em etapa.
     */
    public function settleStepTimes(Task $task, array $openBeforeIds): void
    {
        if ($openBeforeIds === [] || $task->tracks_time === false) {
            return;
        }

        $completed = $task->subtasks()->where('completed', true)->orderBy('order')->get();
        $justDone = $completed->whereIn('id', $openBeforeIds);
        $first = $justDone->first();

        if (! $first) {
            return;
        }

        $alreadySpent = $completed->whereNotIn('id', $openBeforeIds)->sum('elapsed_time');
        $first->elapsed_time = max(0, $this->elapsedNow($task) - (int) $alreadySpent);
        $first->save();
    }
}
