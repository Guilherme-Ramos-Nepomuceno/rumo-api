<?php

namespace App\Work;

use App\Models\Baton;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkSession;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * O tempo vem das sessões de trabalho (ADR-027). `tasks.elapsed_time` é a
 * soma das sessões fechadas da tarefa, `tasks.active_started_at` é o início
 * da sessão aberta mais antiga e `subtasks.elapsed_time` é a soma das sessões
 * fechadas da etapa. Ninguém grava esses três à mão: quem muda o tempo chama
 * `sync()` no fim.
 */
final class WorkTime
{
    /** Recalcula o resumo da tarefa e das etapas a partir das sessões. */
    public static function sync(Task $task): void
    {
        $sessions = WorkSession::where('task_id', $task->id)->get(['subtask_id', 'started_at', 'ended_at']);
        $closed = $sessions->whereNotNull('ended_at');
        $open = $sessions->whereNull('ended_at');

        $task->elapsed_time = (int) $closed->sum(fn (WorkSession $s) => $s->seconds());
        $task->active_started_at = $open->min('started_at');

        // Alguém trabalhando põe a tarefa em andamento; ninguém mais, ela pausa
        if ($task->status !== 'completed') {
            if ($open->isNotEmpty()) {
                $task->status = 'in-progress';
            } elseif ($task->status === 'in-progress') {
                $task->status = 'paused';
            }
        }
        $task->save();

        $byStep = $closed->whereNotNull('subtask_id')->groupBy('subtask_id')
            ->map(fn (Collection $group) => (int) $group->sum(fn (WorkSession $s) => $s->seconds()));
        foreach ($task->subtasks()->get(['id', 'elapsed_time']) as $step) {
            $seconds = $byStep->get($step->id, 0);
            if ((int) $step->elapsed_time !== $seconds) {
                Subtask::whereKey($step->id)->update(['elapsed_time' => $seconds]);
            }
        }
    }

    /**
     * Tempo de antes das sessões (um registro criado sem elas): vira sessões
     * de quem criou a tarefa, como fez a migração, para o total não mudar.
     */
    public static function adoptLegacy(Task $task): void
    {
        if (WorkSession::where('task_id', $task->id)->exists()) {
            return;
        }

        $end = $task->completed_at ?? $task->updated_at ?? now();
        $stepTime = 0;
        foreach ($task->subtasks()->where('elapsed_time', '>', 0)->get() as $step) {
            $stepEnd = $step->completed_at ?? $end;
            self::closedSession($task, $task->user_id, $step->id, (int) $step->elapsed_time, $stepEnd);
            $stepTime += (int) $step->elapsed_time;
        }

        $rest = (int) $task->elapsed_time - $stepTime;
        if ($rest > 0) {
            self::closedSession($task, $task->user_id, null, $rest, $end);
        }

        // Em andamento: a sessão aberta de quem criou, com o bastão da etapa atual
        if ($task->status === 'in-progress' && $task->active_started_at && $task->tracks_time !== false) {
            $step = $task->subtasks()->where('completed', false)->first();
            WorkSession::create([
                'task_id' => $task->id,
                'subtask_id' => $step?->id,
                'user_id' => $task->user_id,
                'started_at' => $task->active_started_at,
            ]);
            Baton::firstOrCreate(
                ['key' => Baton::keyFor($task, $step)],
                ['task_id' => $task->id, 'subtask_id' => $step?->id, 'user_id' => $task->user_id, 'taken_at' => $task->active_started_at],
            );
        }
    }

    /**
     * "Meu tempo nesta tarefa", anotado à mão (ao concluir sem cronômetro, ou
     * zerado ao voltar para pendente): troca as sessões da pessoa na tarefa
     * por uma só. O tempo das outras pessoas não muda.
     */
    public static function logManual(Task $task, User $user, int $seconds): void
    {
        self::adoptLegacy($task);
        WorkSession::where('task_id', $task->id)->where('user_id', $user->id)->delete();
        Batons::releaseAllOf($task, $user);

        if ($seconds > 0) {
            $session = self::closedSession($task, $user->id, null, $seconds, now());
            $session->update(['manual' => true]);
        }
    }

    /**
     * Quem trabalhou na tarefa e quanto, com a sessão aberta contando até
     * agora. A conta excluída aparece sem nome.
     *
     * @return list<array{user_id: string|null, name: string|null, seconds: int, running: bool}>
     */
    public static function byPerson(Task $task): array
    {
        self::adoptLegacy($task);

        return WorkSession::where('task_id', $task->id)->with('user:id,name')->get()
            ->groupBy(fn (WorkSession $s) => $s->user_id ?? '')
            ->map(fn (Collection $group) => [
                'user_id' => $group->first()->user_id,
                'name' => $group->first()->user?->name,
                'seconds' => (int) $group->sum(fn (WorkSession $s) => $s->seconds()),
                'running' => $group->contains(fn (WorkSession $s) => $s->ended_at === null),
            ])
            ->sortByDesc('seconds')
            ->values()
            ->all();
    }

    private static function closedSession(Task $task, ?string $userId, ?string $stepId, int $seconds, CarbonInterface $end): WorkSession
    {
        return WorkSession::create([
            'task_id' => $task->id,
            'subtask_id' => $stepId,
            'user_id' => $userId,
            'started_at' => $end->copy()->subSeconds($seconds),
            'ended_at' => $end,
        ]);
    }
}
