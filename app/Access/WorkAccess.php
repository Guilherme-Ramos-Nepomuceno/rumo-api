<?php

namespace App\Access;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\User;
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
 * mexe num projeto: os membros dele. Excluir a tarefa é de quem a criou ou de
 * um dono do projeto; mudar o status do projeto, excluí-lo e cuidar dos
 * membros é só dos donos.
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
        return Task::query()->where(fn (Builder $q) => $q
            ->where(fn (Builder $own) => $own->where('user_id', $user->id)->whereNull('project_id'))
            ->orWhereIn('project_id', self::memberOf($user)));
    }

    /**
     * @return Builder<Task> A rotina pessoal: o que está com a pessoa (ADR-027)
     *                       e o que ela criou sem mandar para ninguém, sem as
     *                       tarefas que ficaram num projeto de onde ela saiu.
     */
    public static function personalTasks(User $user): Builder
    {
        return Task::query()
            ->where(fn (Builder $q) => $q
                ->where('assignee_id', $user->id)
                ->orWhere(fn (Builder $own) => $own->where('user_id', $user->id)->whereNull('assignee_id')))
            ->where(fn (Builder $q) => $q->whereNull('project_id')->orWhereIn('project_id', self::memberOf($user)));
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
            ? $task->user_id === $user->id
            : self::roleIn($user, $task->project_id) !== null;
    }

    public static function canDeleteTask(User $user, Task $task): bool
    {
        if ($task->project_id === null) {
            return $task->user_id === $user->id;
        }

        $role = self::roleIn($user, $task->project_id);

        return $role === ProjectMember::OWNER || ($role !== null && $task->user_id === $user->id);
    }

    /** @return Builder<ProjectMember> Ids dos projetos da pessoa, para usar em whereIn. */
    private static function memberOf(User $user): Builder
    {
        return ProjectMember::query()->select('project_id')->where('user_id', $user->id);
    }

    private static function roleIn(User $user, string $projectId): ?string
    {
        return ProjectMember::query()
            ->where('project_id', $projectId)
            ->where('user_id', $user->id)
            ->value('role');
    }
}
