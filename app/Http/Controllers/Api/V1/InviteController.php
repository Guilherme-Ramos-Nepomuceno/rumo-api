<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ProjectInvite;
use App\Models\User;
use App\Projects\Invitations;
use Illuminate\Http\Request;

/**
 * O lado de quem foi convidado (ADR-026). O token do link vai no corpo do
 * pedido, nunca na URL da API, para não parar em log (ADR-022). Antes de
 * aceitar, o convite só mostra o nome do projeto, quem convidou e o e-mail
 * com o meio escondido; quem está logado com outro e-mail não vê nem isso.
 */
class InviteController extends Controller
{
    /** Sem login: o que a página do link mostra para quem ainda vai entrar. */
    public function preview(Request $request)
    {
        $invite = $this->byToken($request);

        return response()->json([
            ...$this->summary($invite),
            'has_account' => $invite->state() === ProjectInvite::PENDING
                && User::whereRaw('LOWER(email) = ?', [$invite->email])->exists(),
        ]);
    }

    /** Logado: diz se o convite é para esta conta e se o e-mail já está confirmado. */
    public function lookup(Request $request)
    {
        $invite = $this->byToken($request);
        $user = $request->user();
        $forYou = mb_strtolower($user->email) === $invite->email;

        return response()->json([
            ...($forYou ? $this->summary($invite) : ['state' => $invite->state(), 'email_hint' => $invite->emailHint()]),
            'for_you' => $forYou,
            'email_verified' => $user->email_verified_at !== null,
        ]);
    }

    public function acceptByToken(Request $request, Invitations $invitations)
    {
        $project = $invitations->accept($this->byToken($request), $request->user());

        return response()->json(['project_id' => $project->id]);
    }

    /** Os convites pendentes para o e-mail confirmado da pessoa (vão no /avisos). */
    public function mine(Request $request)
    {
        return response()->json([
            'data' => Invitations::pendingFor($request->user())->map(fn (ProjectInvite $i) => [
                'id' => $i->id,
                'project' => $i->project?->title,
                'invited_by' => $i->inviter?->name,
                'role' => $i->role,
                'expires_at' => $i->expires_at->toIso8601String(),
            ])->values(),
        ]);
    }

    public function accept(Request $request, ProjectInvite $invite, Invitations $invitations)
    {
        $project = $invitations->accept($this->mineOr404($request, $invite), $request->user());

        return response()->json(['project_id' => $project->id]);
    }

    public function decline(Request $request, ProjectInvite $invite, Invitations $invitations)
    {
        $invitations->decline($this->mineOr404($request, $invite), $request->user());

        return response()->json(null, 204);
    }

    private function byToken(Request $request): ProjectInvite
    {
        $data = $request->validate(['token' => 'required|string|max:100']);

        return Invitations::findByToken($data['token']) ?? abort(404, 'Convite não encontrado.');
    }

    /** Convite de outro e-mail não existe para esta pessoa. */
    private function mineOr404(Request $request, ProjectInvite $invite): ProjectInvite
    {
        abort_unless(mb_strtolower($request->user()->email) === $invite->email, 404);

        return $invite;
    }

    /** @return array<string, mixed> */
    private function summary(ProjectInvite $invite): array
    {
        $state = $invite->state();
        if ($state !== ProjectInvite::PENDING) {
            return ['state' => $state];
        }

        return [
            'state' => $state,
            'project' => $invite->project?->title,
            'invited_by' => $invite->inviter?->name,
            'email_hint' => $invite->emailHint(),
            'role' => $invite->role,
        ];
    }
}
