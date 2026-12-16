<?php

namespace App\Projects;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ShareLink;
use App\Models\Task;
use App\Models\User;
use App\Notices\Notifier;
use App\Work\Deliveries;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Papéis, saída e remoção num projeto (ADR-026). Um projeto nunca fica sem
 * dono: o último dono não sai nem vira membro enquanto houver mais gente. Quem
 * sai ou é removido deixa no projeto as tarefas que criou. O histórico da
 * conversa só abre, nunca fecha o que a pessoa já viu.
 */
final class Membership
{
    public static function changeRole(ProjectMember $member, string $role): void
    {
        if ($member->role === ProjectMember::OWNER && $role === ProjectMember::MEMBER) {
            self::ensureAnotherOwner($member, 'role', 'O projeto precisa de pelo menos um dono. Faça outra pessoa dona antes.');
        }

        $member->update(['role' => $role]);
    }

    /** Passa a ver a conversa desde o começo. */
    public static function openHistory(ProjectMember $member): void
    {
        $member->update(['sees_messages_since' => null]);
    }

    /** A própria pessoa sai do projeto. */
    public static function leave(ProjectMember $member): void
    {
        $others = ProjectMember::where('project_id', $member->project_id)->whereKeyNot($member->id)->count();
        if ($others === 0) {
            throw ValidationException::withMessages(['member' => 'Você é a única pessoa no projeto. Para sair, exclua o projeto.']);
        }
        if ($member->role === ProjectMember::OWNER) {
            self::ensureAnotherOwner($member, 'member', 'Você é o único dono. Faça outra pessoa dona antes de sair.');
        }

        $member->delete();
        Deliveries::forgetMember($member->project_id, $member->user_id);
        self::dropShareLinks($member);
    }

    /** Um dono tira outra pessoa do projeto; ela recebe um aviso. */
    public static function remove(ProjectMember $member, User $by): void
    {
        $member->delete();
        Deliveries::forgetMember($member->project_id, $member->user_id);
        self::dropShareLinks($member);

        $removed = $member->user;
        $project = $member->project;
        if ($removed && $project) {
            Notifier::notify($removed, 'membro_removido', "{$by->name} tirou você do projeto {$project->title}.");
        }
    }

    /**
     * Projetos que travam a exclusão da conta: a pessoa é a única dona e há
     * mais gente neles. Ela passa a posse antes de excluir.
     *
     * @return Collection<int, Project>
     */
    public static function blockingAccountDeletion(User $user): Collection
    {
        $soleOwnerOf = ProjectMember::query()
            ->where('user_id', $user->id)
            ->where('role', ProjectMember::OWNER)
            ->whereNotExists(fn ($q) => $q->from('project_members as other')
                ->whereColumn('other.project_id', 'project_members.project_id')
                ->where('other.user_id', '!=', $user->id)
                ->where('other.role', ProjectMember::OWNER))
            ->whereExists(fn ($q) => $q->from('project_members as other')
                ->whereColumn('other.project_id', 'project_members.project_id')
                ->where('other.user_id', '!=', $user->id))
            ->pluck('project_id');

        return Project::whereIn('id', $soleOwnerOf)->orderBy('title')->get(['id', 'title'])->toBase();
    }

    /**
     * Antes de a conta sair: o projeto em grupo continua com quem fica. O
     * projeto que ela criou e as tarefas dela nesses projetos passam para o
     * dono mais antigo que fica; sem isso, a exclusão em cascata levaria o
     * trabalho do grupo junto.
     */
    public static function handOverBeforeDeletion(User $user): void
    {
        DB::transaction(function () use ($user) {
            $projectIds = ProjectMember::query()
                ->where('user_id', '!=', $user->id)
                ->whereIn('project_id', Project::where('user_id', $user->id)->select('id'))
                ->distinct()
                ->pluck('project_id')
                ->merge(Task::where('user_id', $user->id)->whereNotNull('project_id')->distinct()->pluck('project_id'))
                ->unique();

            foreach ($projectIds as $projectId) {
                $heir = ProjectMember::query()
                    ->where('project_id', $projectId)
                    ->where('user_id', '!=', $user->id)
                    ->orderByRaw('CASE WHEN role = ? THEN 0 ELSE 1 END', [ProjectMember::OWNER])
                    ->orderBy('created_at')
                    ->value('user_id');

                if ($heir === null) {
                    continue;
                }

                Project::whereKey($projectId)->where('user_id', $user->id)->update(['user_id' => $heir]);
                Task::where('project_id', $projectId)->where('user_id', $user->id)->update(['user_id' => $heir]);
            }
        });
    }

    /**
     * Quem sai deixa de ver as tarefas do projeto: os links públicos que fez
     * delas caem junto, e não voltam se a pessoa entrar de novo.
     */
    private static function dropShareLinks(ProjectMember $member): void
    {
        ShareLink::where('user_id', $member->user_id)
            ->where('kind', 'task')
            ->whereIn('target_id', Task::where('project_id', $member->project_id)->select('id'))
            ->delete();
    }

    private static function ensureAnotherOwner(ProjectMember $member, string $field, string $message): void
    {
        $owners = ProjectMember::where('project_id', $member->project_id)
            ->where('role', ProjectMember::OWNER)
            ->whereKeyNot($member->id)
            ->count();

        if ($owners === 0) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
