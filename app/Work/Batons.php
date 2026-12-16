<?php

namespace App\Work;

use App\Conversation\Conversations;
use App\Models\Baton;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkSession;
use App\Notices\Notifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * O bastão (ADR-027). Na tarefa sem etapas, o bastão é da tarefa; na tarefa
 * com etapas, é de cada etapa, e duas pessoas podem fazer etapas diferentes ao
 * mesmo tempo. Pegar o bastão é dar play; quem já está com ele faz o play dos
 * outros voltar 409 com o nome e o horário. A trava é no banco: a chave única
 * de `batons` e a troca condicional de dono, nunca uma conferência do front.
 *
 * Uma pessoa fica com no máximo um bastão por tarefa. Pausar guarda o bastão;
 * pausar e liberar solta, com a nota "Onde parei" para quem pegar depois.
 */
final class Batons
{
    /** Horas de bastão guardado e parado até ele ser liberado sozinho. */
    public const IDLE_HOURS = 24;

    /** Dar play: pega o bastão da tarefa ou de uma etapa e abre uma sessão. */
    public static function play(Task $task, User $user, ?string $stepId = null, bool $takeOver = false): Baton
    {
        if ($task->tracks_time === false) {
            throw ValidationException::withMessages(['task' => 'Esta tarefa não anota tempo.']);
        }
        if ($task->status === 'completed') {
            throw ValidationException::withMessages(['task' => 'A tarefa já foi concluída.']);
        }

        WorkTime::adoptLegacy($task);
        $step = self::target($task, $user, $stepId);
        $before = Baton::where('key', Baton::keyFor($task, $step))->first();
        $baton = self::take($task, $step, $user, $takeOver);
        WorkTime::sync($task);

        // Na conversa (ADR-028), só quando o bastão muda de mãos: voltar ao
        // próprio bastão guardado não vira linha
        $previous = $before?->getAttribute('user_id');
        if ($previous !== $user->id) {
            $what = $step ? "a etapa {$step->title} de {$task->title}" : "o bastão de {$task->title}";
            $from = $previous ? User::find($previous)?->name : null;
            Conversations::event($task, $user, $from ? 'baton_taken_over' : 'baton_taken', "pegou {$what}".($from ? ", que estava com {$from}" : ''));
        }

        return $baton;
    }

    /** Pausar (o bastão fica com a pessoa) ou pausar e liberar, com nota opcional. */
    public static function pause(Task $task, User $user, bool $release = false, ?string $note = null): void
    {
        WorkTime::adoptLegacy($task);

        DB::transaction(function () use ($task, $user, $release, $note) {
            $note = $release && $note !== null && trim($note) !== '' ? trim($note) : null;
            self::closeSessionsOf($task, $user, $release, $note);

            $mine = Baton::where('task_id', $task->id)->where('user_id', $user->id);
            if ($release) {
                $mine->update([
                    'user_id' => null,
                    'parked_at' => null,
                    'released_at' => now(),
                    'note' => $note,
                    'noted_by' => $note ? $user->id : null,
                ]);
            } else {
                $mine->whereNull('parked_at')->update(['parked_at' => now()]);
            }
        });

        WorkTime::sync($task);

        if ($release) {
            Conversations::event($task, $user, 'baton_released', "liberou {$task->title}".($note !== null && trim($note) !== '' ? '. Onde parou: '.trim($note) : ''));
        }
    }

    /**
     * "Próxima etapa": fecha a etapa, solta o bastão dela e, se a pessoa
     * estava trabalhando, passa para a próxima etapa livre.
     */
    public static function tick(Subtask $step, User $user): Task
    {
        $task = $step->task;
        if ($step->completed) {
            return $task;
        }

        $baton = Baton::where('key', Baton::keyFor($task, $step))->first();
        if ($baton && $baton->user_id !== null && $baton->user_id !== $user->id) {
            throw self::held($baton);
        }

        WorkTime::adoptLegacy($task);

        DB::transaction(function () use ($task, $step, $user) {
            $wasWorking = WorkSession::where('task_id', $task->id)->where('user_id', $user->id)->whereNull('ended_at')->exists();

            $step->update(['completed' => true, 'completed_at' => now()]);
            self::stepsClosed($task, [$step->id], $user);

            // As etapas são lineares no cartão: a atual é a próxima depois das feitas
            $task->current_subtask_index = $task->subtasks()->where('completed', true)->count();
            $task->save();

            if ($wasWorking) {
                $next = self::freeStep($task, $user);
                if ($next) {
                    self::take($task, $next, $user, false);
                }
            }
        });

        WorkTime::sync($task);

        return $task;
    }

    /**
     * Etapas que acabaram de ser fechadas (pelo "próxima etapa", pela edição
     * ou ao concluir a tarefa): as sessões abertas nelas fecham, de quem for,
     * e o bastão delas fica livre. A sessão de quem fechou que estava na
     * tarefa inteira (de antes de haver etapas) vai para a primeira delas.
     *
     * @param  list<string>  $stepIds  na ordem das etapas
     */
    public static function stepsClosed(Task $task, array $stepIds, ?User $by): void
    {
        if ($stepIds === []) {
            return;
        }

        if ($by) {
            WorkSession::where('task_id', $task->id)->where('user_id', $by->id)->whereNull('subtask_id')->whereNull('ended_at')
                ->update(['subtask_id' => $stepIds[0], 'ended_at' => now()]);
        }
        WorkSession::where('task_id', $task->id)->whereIn('subtask_id', $stepIds)->whereNull('ended_at')->update(['ended_at' => now()]);
        Baton::where('task_id', $task->id)->whereIn('subtask_id', $stepIds)
            ->update(['user_id' => null, 'parked_at' => null, 'released_at' => now(), 'note' => null, 'noted_by' => null]);
    }

    /** Tarefa concluída: todas as sessões fecham e todos os bastões ficam livres. */
    public static function finish(Task $task): void
    {
        WorkSession::where('task_id', $task->id)->whereNull('ended_at')->update(['ended_at' => now()]);
        Baton::where('task_id', $task->id)->update(['user_id' => null, 'parked_at' => null, 'released_at' => now()]);
    }

    /** A pessoa para de trabalhar na tarefa e solta os bastões dela ali, sem nota. */
    public static function releaseAllOf(Task $task, User $user): void
    {
        self::closeSessionsOf($task, $user, true, null);
        Baton::where('task_id', $task->id)->where('user_id', $user->id)
            ->update(['user_id' => null, 'parked_at' => null, 'released_at' => now()]);
    }

    /**
     * Bastões guardados e parados há mais de 24 horas, em tarefa de projeto
     * com mais gente: ficam livres, e quem os tinha recebe um aviso.
     */
    public static function releaseIdle(): int
    {
        $idle = Baton::query()
            ->whereNotNull('user_id')
            ->whereNotNull('parked_at')
            ->where('parked_at', '<=', now()->subHours(self::IDLE_HOURS))
            ->whereHas('task', fn ($q) => $q->whereNotNull('project_id')
                ->whereHas('project', fn ($p) => $p->has('members', '>', 1)))
            ->with(['task:id,title,project_id', 'user'])
            ->get();

        $released = 0;
        foreach ($idle as $baton) {
            $holder = $baton->user;
            $done = Baton::whereKey($baton->id)->where('user_id', $baton->user_id)->whereNotNull('parked_at')
                ->update(['user_id' => null, 'parked_at' => null, 'released_at' => now()]);
            if ($done === 0 || ! $holder) {
                continue;
            }
            $released++;
            Conversations::event($baton->task, null, 'baton_idle', "O bastão de {$baton->task->title} ficou livre depois de 24 horas parado.");
            Notifier::notify(
                $holder,
                'bastao_liberado',
                "O bastão de {$baton->task->title} foi liberado depois de 24 horas parado.",
                '/projetos/'.$baton->task->project_id,
            );
        }

        return $released;
    }

    /**
     * Qual bastão o play pega: a etapa pedida; senão a etapa em que a pessoa
     * já está; senão a primeira etapa aberta e livre; senão a primeira aberta
     * (e o 409 diz com quem ela está). Sem etapas abertas, o da tarefa.
     */
    private static function target(Task $task, User $user, ?string $stepId): ?Subtask
    {
        $open = $task->subtasks()->where('completed', false)->get();

        if ($stepId !== null) {
            $step = $open->firstWhere('id', $stepId);
            if (! $step) {
                throw ValidationException::withMessages(['subtask_id' => 'Esta etapa não está aberta nesta tarefa.']);
            }

            return $step;
        }

        if ($open->isEmpty()) {
            return null;
        }

        $held = Baton::where('task_id', $task->id)->whereIn('subtask_id', $open->pluck('id'))->whereNotNull('user_id')
            ->pluck('user_id', 'subtask_id');
        $mine = $open->first(fn (Subtask $s) => $held->get($s->id) === $user->id);

        return $mine ?? $open->first(fn (Subtask $s) => ! $held->has($s->id)) ?? $open->first();
    }

    /** A próxima etapa aberta que a pessoa pode pegar sem tirar de ninguém. */
    private static function freeStep(Task $task, User $user): ?Subtask
    {
        $open = $task->subtasks()->where('completed', false)->get();
        $held = Baton::where('task_id', $task->id)->whereIn('subtask_id', $open->pluck('id'))->whereNotNull('user_id')
            ->pluck('user_id', 'subtask_id');

        return $open->first(fn (Subtask $s) => ! $held->has($s->id) || $held->get($s->id) === $user->id);
    }

    private static function take(Task $task, ?Subtask $step, User $user, bool $takeOver): Baton
    {
        $key = Baton::keyFor($task, $step);

        try {
            return DB::transaction(function () use ($task, $step, $user, $takeOver, $key) {
                $baton = Baton::where('key', $key)->lockForUpdate()->first();
                $previous = null;

                if (! $baton) {
                    // Duas pessoas criando o mesmo bastão: a chave única deixa só uma
                    $baton = Baton::create([
                        'task_id' => $task->id,
                        'subtask_id' => $step?->id,
                        'key' => $key,
                        'user_id' => $user->id,
                        'taken_at' => now(),
                    ]);
                } elseif ($baton->user_id === $user->id) {
                    $baton->update(['parked_at' => null]);
                } else {
                    $previous = $baton->user_id;
                    if ($previous !== null && ! $takeOver) {
                        throw self::held($baton);
                    }

                    // Troca condicional: se outra pessoa pegou entre a leitura e
                    // aqui, nenhuma linha muda e o play dela vale
                    $swap = Baton::whereKey($baton->id);
                    $previous === null ? $swap->whereNull('user_id') : $swap->where('user_id', $previous);
                    if ($swap->update(['user_id' => $user->id, 'taken_at' => now(), 'parked_at' => null]) === 0) {
                        throw self::held($baton->fresh() ?? $baton);
                    }
                    $baton->refresh();
                }

                // Um bastão por pessoa na tarefa: o outro que ela guardava aqui fica livre
                $others = Baton::where('task_id', $task->id)->where('user_id', $user->id)->whereKeyNot($baton->id);
                $otherSteps = (clone $others)->pluck('subtask_id')->all();
                if ($otherSteps !== []) {
                    WorkSession::where('task_id', $task->id)->where('user_id', $user->id)->whereNull('ended_at')
                        ->where(fn ($q) => $q->whereIn('subtask_id', array_filter($otherSteps))
                            ->when($step !== null, fn ($q) => $q->orWhereNull('subtask_id')))
                        ->update(['ended_at' => now()]);
                    $others->update(['user_id' => null, 'parked_at' => null, 'released_at' => now()]);
                }

                if ($previous !== null) {
                    self::handOverFrom($task, $step, $previous, $user);
                }

                // A nota "Onde parei" é para quem pega depois: quem a deixou e volta não a vê
                Baton::whereKey($baton->id)->where('noted_by', $user->id)->update(['note' => null, 'noted_by' => null]);
                $baton->refresh();

                $open = WorkSession::where('task_id', $task->id)->where('user_id', $user->id)->whereNull('ended_at')
                    ->where('subtask_id', $step?->id)->exists();
                if (! $open) {
                    WorkSession::create([
                        'task_id' => $task->id,
                        'subtask_id' => $step?->id,
                        'user_id' => $user->id,
                        'started_at' => now(),
                    ]);
                }

                return $baton;
            });
        } catch (UniqueConstraintViolationException) {
            $winner = Baton::where('key', $key)->first();
            throw $winner ? self::held($winner) : self::busy();
        }
    }

    /** Um dono tomou o bastão: a sessão de quem estava com ele fecha (o tempo fica) e ela recebe um aviso. */
    private static function handOverFrom(Task $task, ?Subtask $step, string $previousId, User $by): void
    {
        WorkSession::where('task_id', $task->id)->where('user_id', $previousId)->whereNull('ended_at')
            ->where('subtask_id', $step?->id)->update(['ended_at' => now()]);

        $previous = User::find($previousId);
        if ($previous && $task->project_id) {
            Notifier::notify($previous, 'bastao_tomado', "{$by->name} pegou o bastão de {$task->title}.", '/projetos/'.$task->project_id);
        }
    }

    private static function closeSessionsOf(Task $task, User $user, bool $released, ?string $note): void
    {
        $open = WorkSession::where('task_id', $task->id)->where('user_id', $user->id)->whereNull('ended_at')->get();
        foreach ($open as $session) {
            $session->update(['ended_at' => now(), 'released' => $released, 'note' => $note]);
        }
    }

    private static function held(Baton $baton): HttpResponseException
    {
        $holder = $baton->user_id ? User::find($baton->user_id) : null;
        if (! $holder) {
            return self::busy();
        }

        return new HttpResponseException(response()->json([
            // O front escreve "Com a Ana desde 14:10" no fuso de quem vê
            'message' => "{$holder->name} está com o bastão.",
            'holder' => ['name' => $holder->name, 'since' => $baton->taken_at?->toIso8601String()],
        ], 409));
    }

    private static function busy(): HttpResponseException
    {
        return new HttpResponseException(response()->json(['message' => 'Outra pessoa acabou de pegar o bastão. Tente de novo.'], 409));
    }
}
