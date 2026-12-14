<?php

namespace App\Work;

use App\Access\WorkAccess;
use App\Conversation\Conversations;
use App\Models\Baton;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\TaskDelivery;
use App\Models\User;
use App\Models\WorkSession;
use App\Notices\Notifier;
use App\Projects\Invitations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mandar uma tarefa para alguém do projeto (ADR-027). Quem recebe vê a tarefa
 * em Recebidas, no Início; aceitar a põe no Kanban dela (`assignee_id`),
 * recusar pede um motivo curto e avisa quem mandou. Uma tarefa tem no máximo
 * um responsável e uma entrega pendente: mandar de novo cancela a anterior.
 * Para um e-mail de fora do projeto, vai um convite (as regras do convite
 * valem) e a entrega espera a pessoa entrar.
 */
final class Deliveries
{
    public function __construct(private readonly Invitations $invitations) {}

    /**
     * Quem pode mandar: quem criou a tarefa, quem está com ela ou um dono.
     */
    public static function canSend(User $user, Task $task): bool
    {
        if ($task->project_id === null || ! WorkAccess::canSeeTask($user, $task)) {
            return false;
        }

        return $task->user_id === $user->id
            || $task->assignee_id === $user->id
            || WorkAccess::ownsProject($user, $task->project()->firstOrFail());
    }

    /**
     * @return array{delivery: TaskDelivery, invite_link: string|null}
     */
    public function send(Task $task, User $from, ?string $toUserId, ?string $email, ?string $note): array
    {
        if ($task->project_id === null) {
            throw ValidationException::withMessages(['task' => 'Ponha a tarefa num projeto para mandar para alguém.']);
        }
        if ($task->status === 'completed') {
            throw ValidationException::withMessages(['task' => 'A tarefa já foi concluída.']);
        }

        /** @var Project $project */
        $project = $task->project()->firstOrFail();
        $email = $email !== null ? mb_strtolower(trim($email)) : null;

        if ($toUserId === null && $email !== null) {
            $toUserId = ProjectMember::where('project_id', $project->id)
                ->whereIn('user_id', User::whereRaw('LOWER(email) = ?', [$email])->select('id'))
                ->value('user_id');
        }

        if ($toUserId !== null) {
            $isMember = ProjectMember::where('project_id', $project->id)->where('user_id', $toUserId)->exists();
            if (! $isMember) {
                throw ValidationException::withMessages(['to_user_id' => 'Essa pessoa não está no projeto.']);
            }
            if ($toUserId === $from->id) {
                throw ValidationException::withMessages(['to_user_id' => 'Escolha outra pessoa.']);
            }
            if ($toUserId === $task->assignee_id) {
                throw ValidationException::withMessages(['to_user_id' => 'A tarefa já está com essa pessoa.']);
            }
        }

        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        $delivery = DB::transaction(function () use ($task, $from, $toUserId, $email, $note) {
            $task->deliveries()->pending()->update(['status' => TaskDelivery::CANCELED, 'answered_at' => now()]);

            return $task->deliveries()->create([
                'from_user_id' => $from->id,
                'to_user_id' => $toUserId,
                'to_email' => $toUserId === null ? $email : null,
                'note' => $note,
            ]);
        });

        $link = null;
        if ($toUserId === null && $email !== null) {
            $link = $this->invitations->invite($project, $from, $email, ProjectMember::MEMBER, false)['link'];
        } elseif ($recipient = User::find($toUserId)) {
            Notifier::notify($recipient, 'tarefa_recebida', "{$from->name} mandou a tarefa {$task->title} para você.", '/home');
        }

        $to = $toUserId !== null ? User::find($toUserId)?->name : $email;
        Conversations::event($task, $from, 'delivery_sent', "mandou {$task->title} para {$to}");

        return ['delivery' => $delivery, 'invite_link' => $link];
    }

    /** Aceitar: a tarefa vai para o Kanban de quem recebeu. */
    public static function accept(TaskDelivery $delivery, User $user): Task
    {
        $task = DB::transaction(function () use ($delivery, $user) {
            $locked = TaskDelivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            self::ensurePending($locked);

            $locked->update(['status' => TaskDelivery::ACCEPTED, 'answered_at' => now()]);
            $task = $locked->task()->firstOrFail();
            $task->forceFill(['assignee_id' => $user->id])->save();

            return $task;
        });

        $sender = $delivery->sender;
        if ($sender && $sender->id !== $user->id) {
            Notifier::notify($sender, 'tarefa_aceita', "{$user->name} aceitou a tarefa {$task->title}.", '/projetos/'.$task->project_id);
        }
        Conversations::event($task, $user, 'delivery_accepted', "aceitou {$task->title}");

        return $task;
    }

    /** Recusar, com um motivo curto que volta para quem mandou. */
    public static function decline(TaskDelivery $delivery, User $user, string $reason): void
    {
        $reason = trim($reason);

        DB::transaction(function () use ($delivery, $reason) {
            $locked = TaskDelivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            self::ensurePending($locked);
            $locked->update(['status' => TaskDelivery::DECLINED, 'decline_reason' => $reason, 'answered_at' => now()]);
        });

        $sender = $delivery->sender;
        $task = $delivery->task;
        if ($sender && $task && $sender->id !== $user->id) {
            Notifier::notify($sender, 'tarefa_recusada', "{$user->name} recusou a tarefa {$task->title}: {$reason}", '/projetos/'.$task->project_id);
        }
        if ($task) {
            Conversations::event($task, $user, 'delivery_declined', "recusou {$task->title}: {$reason}");
        }
    }

    /** Quem entrou no projeto por convite passa a ver as tarefas mandadas para o e-mail dela. */
    public static function bindInvite(Project $project, User $user): void
    {
        TaskDelivery::pending()
            ->whereNull('to_user_id')
            ->whereRaw('LOWER(to_email) = ?', [mb_strtolower($user->email)])
            ->whereIn('task_id', Task::where('project_id', $project->id)->select('id'))
            ->update(['to_user_id' => $user->id, 'to_email' => null]);
    }

    /**
     * Quem saiu do projeto: as tarefas que estavam com ela voltam para quem
     * criou, as entregas pendentes para ela são canceladas e os bastões dela
     * ficam livres (o tempo que ela trabalhou fica nas tarefas).
     */
    public static function forgetMember(string $projectId, string $userId): void
    {
        $taskIds = Task::where('project_id', $projectId)->select('id');

        Task::where('project_id', $projectId)->where('assignee_id', $userId)->update(['assignee_id' => null]);
        TaskDelivery::pending()->where('to_user_id', $userId)->whereIn('task_id', $taskIds)
            ->update(['status' => TaskDelivery::CANCELED, 'answered_at' => now()]);

        $user = User::find($userId);
        if (! $user) {
            return;
        }
        $touched = Task::where('project_id', $projectId)
            ->where(fn ($q) => $q->whereHas('batons', fn ($b) => $b->where('user_id', $userId))
                ->orWhereHas('workSessions', fn ($s) => $s->where('user_id', $userId)->whereNull('ended_at')))
            ->get();
        foreach ($touched as $task) {
            Batons::releaseAllOf($task, $user);
            WorkTime::sync($task);
        }
    }

    /**
     * A tarefa mudou de projeto ou saiu dele: quem estava com ela e não está
     * no projeto novo deixa de estar, e a entrega pendente é cancelada.
     */
    public static function projectChanged(Task $task): void
    {
        $task->deliveries()->pending()->update(['status' => TaskDelivery::CANCELED, 'answered_at' => now()]);

        $keeps = $task->assignee_id !== null && $task->project_id !== null
            && ProjectMember::where('project_id', $task->project_id)->where('user_id', $task->assignee_id)->exists();
        if ($task->assignee_id !== null && ! $keeps) {
            $task->forceFill(['assignee_id' => null])->save();
        }

        // Quem não vê mais a tarefa para de trabalhar nela: fecha a sessão
        // aberta e solta o bastão, também o guardado numa pausa
        $working = WorkSession::where('task_id', $task->id)->whereNull('ended_at')->whereNotNull('user_id')->pluck('user_id')
            ->merge(Baton::where('task_id', $task->id)->whereNotNull('user_id')->pluck('user_id'))
            ->unique();
        $released = false;
        foreach (User::whereIn('id', $working)->get() as $user) {
            if (! WorkAccess::canSeeTask($user, $task)) {
                Batons::releaseAllOf($task, $user);
                $released = true;
            }
        }
        if ($released) {
            WorkTime::sync($task);
        }
    }

    private static function ensurePending(TaskDelivery $delivery): void
    {
        if ($delivery->status !== TaskDelivery::PENDING) {
            abort(410, 'Esta tarefa já foi respondida ou não está mais com você.');
        }
    }
}
