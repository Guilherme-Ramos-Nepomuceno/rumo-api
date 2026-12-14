<?php

namespace App\Http\Controllers\Api\V1;

use App\Access\WorkAccess;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectInvite;
use App\Models\ProjectMember;
use App\Projects\Invitations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Convidar para o projeto (ADR-026). Todo membro convida membros; só um dono
 * convida outro dono. O link volta uma vez, na resposta, para quem convidou
 * poder copiar e mandar por onde quiser; depois só existe o hash.
 */
class ProjectInviteController extends Controller
{
    private const MAX_EMAILS = 10;

    public function store(Request $request, Project $project, Invitations $invitations)
    {
        Gate::authorize('view', $project);
        $me = $request->user();

        $data = $request->validate([
            'emails' => 'required|array|min:1|max:'.self::MAX_EMAILS,
            'emails.*' => 'required|string|email|max:255',
            'role' => ['sometimes', Rule::in([ProjectMember::OWNER, ProjectMember::MEMBER])],
            'full_history' => 'sometimes|boolean',
        ], [
            'emails.required' => 'Informe ao menos um e-mail.',
            'emails.max' => 'Convide até '.self::MAX_EMAILS.' pessoas por vez.',
            'emails.*.email' => 'Este e-mail não é válido: :input.',
            'role.in' => 'Papel inválido.',
        ]);

        $role = $data['role'] ?? ProjectMember::MEMBER;
        if ($role === ProjectMember::OWNER && ! WorkAccess::ownsProject($me, $project)) {
            abort(403, 'Só um dono convida outro dono.');
        }
        // Abrir o histórico é do dono (ADR-026). Sem isto, um membro que entrou
        // "só a partir de agora" convidava um e-mail seu com o histórico e lia
        // tudo o que veio antes dele
        if (($data['full_history'] ?? false) && ! WorkAccess::ownsProject($me, $project)) {
            abort(403, 'Só um dono abre o histórico da conversa.');
        }

        $emails = collect($data['emails'])->map(fn (string $e) => mb_strtolower(trim($e)))->unique()->values();
        $alreadyIn = $project->members()->with('user:id,email')->get()
            ->map(fn (ProjectMember $m) => mb_strtolower((string) $m->user?->email))
            ->intersect($emails);
        if ($alreadyIn->isNotEmpty()) {
            throw ValidationException::withMessages(['emails' => "Já está no projeto: {$alreadyIn->implode(', ')}."]);
        }

        $sent = $emails->map(function (string $email) use ($invitations, $project, $me, $role, $data) {
            $result = $invitations->invite($project, $me, $email, $role, (bool) ($data['full_history'] ?? false));

            return [...ProjectMemberController::invite($result['invite']->load('inviter:id,name'), $me->id), 'link' => $result['link']];
        });

        return response()->json(['invites' => $sent->values()], 201);
    }

    /** Manda de novo, com link novo; o anterior para de valer. */
    public function resend(Request $request, Project $project, ProjectInvite $invite, Invitations $invitations)
    {
        $this->authorizeInvite($request, $project, $invite);
        abort_unless($invite->state() === ProjectInvite::PENDING || $invite->state() === ProjectInvite::EXPIRED, 404);

        $result = $invitations->resend($invite, $request->user());

        return response()->json([
            'invite' => [...ProjectMemberController::invite($result['invite']->load('inviter:id,name'), $request->user()->id), 'link' => $result['link']],
        ]);
    }

    public function destroy(Request $request, Project $project, ProjectInvite $invite)
    {
        $this->authorizeInvite($request, $project, $invite);

        if ($invite->state() === ProjectInvite::PENDING) {
            $invite->forceFill(['canceled_at' => now()])->save();
        }

        return response()->json(null, 204);
    }

    /** Cancelar e reenviar é de quem convidou ou de um dono. */
    private function authorizeInvite(Request $request, Project $project, ProjectInvite $invite): void
    {
        Gate::authorize('view', $project);
        $me = $request->user();

        if ($invite->invited_by !== $me->id && ! WorkAccess::ownsProject($me, $project)) {
            abort(403, 'Só quem convidou ou um dono do projeto pode fazer isso.');
        }
    }
}
