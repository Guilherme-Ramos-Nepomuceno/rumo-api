<?php

namespace App\Access;

use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\User;
use App\Terminal\Terminal;
use Illuminate\Database\Eloquent\Builder;

/**
 * A regra única de quem vê e quem mexe no trabalho (ADR-026). Toda rota que
 * devolve tarefa, etapa ou projeto passa por aqui, pelas policies (TaskPolicy,
 * ProjectPolicy) ou pelas consultas abaixo. Não filtre tarefa ou projeto por
 * `user_id` fora deste arquivo: a rotina pessoal (Kanban, Histórico, Revisão
 * e sequência) usa `personalTasks()`.
 *
 * Tarefa sem projeto é de quem a criou. Tarefa num projeto é dos membros do
 * projeto: quem sai ou é removido deixa as tarefas que criou lá. Quem vê e
 * mexe num projeto: os membros dele. Excluir a tarefa, e tirá-la do projeto
 * (para outro ou para nenhum), é de quem a criou ou de um dono do projeto;
 * mudar o status do projeto, excluí-lo e cuidar dos membros é só dos donos.
 * O link público e a exportação da conta usam `createdTasks()`: o que a
 * pessoa criou e ainda vê, nada de um projeto de onde ela saiu.
 *
 * A conversa (ADR-028) é dos membros do projeto, e cada um vê só o que foi
 * escrito desde `sees_messages_since` (vazio vê tudo): toda rota de mensagem,
 * contagem e decisão passa por `messages()`.
 *
 * Pelo terminal (ADR-030), um token que não alcança todos os projetos vê só
 * os da lista dele, e nenhuma tarefa sem projeto: o limite entra aqui, em
 * `memberOf()` e `roleIn()`, para valer em toda rota de uma vez.
 */
final class WorkAccess
{
    /** @return Builder<Project> Os projetos em que a pessoa está, como dono ou membro. */
    public static function projects(User $user): Builder
    {
        return Project::query()->whereIn('id', self::memberOf($user));
    }

    /** @return Builder<Task> As tarefas que a pessoa vê: as dela sem projeto e as dos projetos dela. */
    public static function tasks(User $user): Builder
    {
        if (Terminal::projectLimit($user) !== null) {
            return Task::query()->whereIn('project_id', self::memberOf($user));
        }

        return Task::query()->where(fn (Builder $q) => $q
            ->where(fn (Builder $own) => $own->where('user_id', $user->id)->whereNull('project_id'))
            ->orWhereIn('project_id', self::memberOf($user)));
    }

    /**
     * @return Builder<Task> O que a pessoa criou e ainda vê: sem as tarefas que
     *                       ficaram num projeto de onde ela saiu.
     */
    public static function createdTasks(User $user): Builder
    {
        return self::tasks($user)->where('user_id', $user->id);
    }

    /** @return Builder<Project> Os projetos que a pessoa criou e em que ainda está. */
    public static function createdProjects(User $user): Builder
    {
        return self::projects($user)->where('user_id', $user->id);
    }

    /**
     * @return Builder<Task> A rotina pessoal: o que está com a pessoa (ADR-027)
     *                       e o que ela criou sem mandar para ninguém, sem as
     *                       tarefas que ficaram num projeto de onde ela saiu.
     */
    public static function personalTasks(User $user): Builder
    {
        $limited = Terminal::projectLimit($user) !== null;

        return Task::query()
            ->where(fn (Builder $q) => $q
                ->where('assignee_id', $user->id)
                ->orWhere(fn (Builder $own) => $own->where('user_id', $user->id)->whereNull('assignee_id')))
            ->where(fn (Builder $q) => $limited
                ? $q->whereIn('project_id', self::memberOf($user))
                : $q->whereNull('project_id')->orWhereIn('project_id', self::memberOf($user)));
    }

    /**
     * @return Builder<Message> As mensagens que a pessoa vê: dos projetos em
     *                          que está, escritas desde que ela vê a conversa.
     */
    public static function messages(User $user): Builder
    {
        $limit = Terminal::projectLimit($user);

        return Message::query()->whereExists(fn ($q) => $q->selectRaw('1')
            ->from('project_members as pm')
            ->whereColumn('pm.project_id', 'messages.project_id')
            ->where('pm.user_id', $user->id)
            ->when($limit !== null, fn ($w) => $w->whereIn('pm.project_id', $limit ?? []))
            ->where(fn ($w) => $w->whereNull('pm.sees_messages_since')
                ->orWhereColumn('messages.created_at', '>=', 'pm.sees_messages_since')));
    }

    public static function canSeeMessage(User $user, Message $message): bool
    {
        return self::messages($user)->whereKey($message->id)->exists();
    }

    public static function canSeeProject(User $user, Project $project): bool
    {
        return self::roleIn($user, $project->id) !== null;
    }

    public static function ownsProject(User $user, Project $project): bool
    {
        return self::roleIn($user, $project->id) === ProjectMember::OWNER;
    }

    public static function canSeeTask(User $user, Task $task): bool
    {
        return $task->project_id === null
            ? $task->user_id === $user->id && Terminal::projectLimit($user) === null
            : self::roleIn($user, $task->project_id) !== null;
    }

    public static function canDeleteTask(User $user, Task $task): bool
    {
        if ($task->project_id === null) {
            return $task->user_id === $user->id && Terminal::projectLimit($user) === null;
        }

        $role = self::roleIn($user, $task->project_id);

        return $role === ProjectMember::OWNER || ($role !== null && $task->user_id === $user->id);
    }

    /**
     * Tirar a tarefa do projeto dela, para outro ou para nenhum: a mesma regra
     * de excluir, senão um membro a levava para um projeto seu e a excluía de
     * lá. Pôr no projeto uma tarefa sem projeto é de quem a vê.
     */
    public static function canMoveTask(User $user, Task $task): bool
    {
        return $task->project_id === null
            ? self::canSeeTask($user, $task)
            : self::canDeleteTask($user, $task);
    }

    /** @return Builder<ProjectMember> Ids dos projetos da pessoa, para usar em whereIn. */
    private static function memberOf(User $user): Builder
    {
        $limit = Terminal::projectLimit($user);

        return ProjectMember::query()->select('project_id')->where('user_id', $user->id)
            ->when($limit !== null, fn (Builder $q) => $q->whereIn('project_id', $limit ?? []));
    }

    private static function roleIn(User $user, string $projectId): ?string
    {
        $limit = Terminal::projectLimit($user);
        if ($limit !== null && ! in_array($projectId, $limit, true)) {
            return null;
        }

        return ProjectMember::query()
            ->where('project_id', $projectId)
            ->where('user_id', $user->id)
            ->value('role');
    }
}
