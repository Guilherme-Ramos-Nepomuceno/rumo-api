<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectInvite;
use App\Models\ProjectMember;
use App\Projects\Membership;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Quem está no projeto e os convites pendentes (ADR-026). Todo membro vê;
 * mudar papel, abrir o histórico e remover é dos donos. Tirar a si mesmo é
 * sair, e qualquer membro pode, desde que o projeto não fique sem dono.
 */
class ProjectMemberController extends Controller
{
    public function index(Request $request, Project $project)
    {
        Gate::authorize('view', $project);
        $me = $request->user();

        $members = $project->members()->with('user:id,name,email')->orderBy('created_at')->get();
        $invites = $project->invites()->pending()->with('inviter:id,name')->latest()->get();

        return response()->json([
            'my_role' => $members->firstWhere('user_id', $me->id)?->role,
            'members' => $members->map(fn (ProjectMember $m) => [
                'id' => $m->id,
                // Para marcar a pessoa com @ na conversa (ADR-028)
                'user_id' => $m->user_id,
                'name' => $m->user?->name,
                'email' => $m->user?->email,
                'role' => $m->role,
                'joined_at' => $m->created_at->toIso8601String(),
                'sees_messages_since' => $m->sees_messages_since?->toIso8601String(),
                'is_me' => $m->user_id === $me->id,
            ])->values(),
            'invites' => $invites->map(fn (ProjectInvite $i) => self::invite($i, $me->id))->values(),
        ]);
    }

    public function update(Request $request, Project $project, ProjectMember $member)
    {
        Gate::authorize('manage', $project);

        $data = $request->validate([
            'role' => ['sometimes', Rule::in([ProjectMember::OWNER, ProjectMember::MEMBER])],
            // O histórico da conversa só abre (true); fechar o que já foi visto não existe
            'full_history' => 'sometimes|accepted',
        ], [
            'role.in' => 'Papel inválido.',
            'full_history.accepted' => 'O histórico só pode ser aberto.',
        ]);

        if (isset($data['role'])) {
            Membership::changeRole($member, $data['role']);
        }
        if (isset($data['full_history'])) {
            Membership::openHistory($member);
        }

        return response()->json(null, 204);
    }

    public function destroy(Request $request, Project $project, ProjectMember $member)
    {
        Gate::authorize('view', $project);
        $me = $request->user();

        if ($member->user_id === $me->id) {
            Membership::leave($member);
        } else {
            Gate::authorize('manage', $project);
            Membership::remove($member, $me);
        }

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    public static function invite(ProjectInvite $invite, string $meId): array
    {
        return [
            'id' => $invite->id,
            'email' => $invite->email,
            'role' => $invite->role,
            'full_history' => $invite->full_history,
            'invited_by' => $invite->inviter?->name,
            'mine' => $invite->invited_by === $meId,
            'expires_at' => $invite->expires_at->toIso8601String(),
        ];
    }
}
