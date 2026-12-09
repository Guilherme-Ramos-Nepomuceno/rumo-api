<?php

namespace App\Http\Controllers\Api\V1;

use App\Access\WorkAccess;
use App\Account\EmailConfirmation;
use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\Notice;
use App\Models\ProjectMember;
use App\Models\TerminalToken;
use App\Models\User;
use App\Models\WorkSession;
use App\Projects\Membership;
use App\Services\JwtService;
use App\Support\PasswordRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Conta do usuário: perfil, senha, exportação dos dados e exclusão (LGPD).
 * Tudo que é sensível pede a senha atual — um token roubado sozinho não basta.
 */
class AccountController extends Controller
{
    public function update(Request $request)
    {
        $user = $request->user();

        // O e-mail não muda por aqui: a troca pede um código no e-mail novo
        // (requestEmailChange e confirmEmailChange, ADR-026)
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
        ], [
            'name.required' => 'Informe seu nome.',
        ]);

        $user->update($data);

        return response()->json(['user' => $user->summary()]);
    }

    /**
     * Pede a troca do e-mail de login: confere a senha atual e manda um código
     * para o e-mail novo. Até o código voltar, o e-mail da conta não muda.
     */
    public function requestEmailChange(Request $request, EmailConfirmation $confirmation)
    {
        $user = $request->user();

        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'current_password' => 'nullable|string|max:255',
        ], [
            'email.required' => 'Informe o e-mail novo.',
            'email.email' => 'Informe um e-mail válido.',
            'email.unique' => 'Este e-mail já está cadastrado.',
        ]);

        if (mb_strtolower($data['email']) === mb_strtolower($user->email)) {
            throw ValidationException::withMessages(['email' => 'Este já é o e-mail da sua conta.']);
        }

        // Trocar o e-mail muda o login: exige a senha atual
        $this->ensurePassword($user, $data['current_password'] ?? null);

        $confirmation->send($user, $data['email'], EmailConfirmation::CHANGE);

        return response()->json(['email' => $data['email']], 202);
    }

    /** Troca o e-mail pelo que o código confirmou; ele já fica confirmado. */
    public function confirmEmailChange(Request $request, EmailConfirmation $confirmation)
    {
        $data = $request->validate(...AuthController::codeRules());
        $user = $request->user();

        $email = $confirmation->confirm($user, $data['code'], EmailConfirmation::CHANGE);

        // Alguém pode ter criado uma conta com ele enquanto o código estava no caminho
        if (User::where('email', $email)->whereKeyNot($user->id)->exists()) {
            throw ValidationException::withMessages(['code' => 'Este e-mail já está cadastrado.']);
        }

        $user->forceFill(['email' => $email, 'email_verified_at' => now()])->save();

        return response()->json(['user' => $user->summary()]);
    }

    public function updatePassword(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'current_password' => 'required|string|max:255',
            'password' => [...PasswordRules::rules(), 'confirmed'],
        ], [
            'current_password.required' => 'Informe a senha atual.',
            ...PasswordRules::messages(),
        ]);

        $this->ensurePassword($user, $data['current_password']);

        // Senha nova derruba todas as sessões; esta recebe um token novo
        $user->update(['password' => Hash::make($data['password'])]);
        $user->revokeAllTokens();

        return response()
            ->json(['message' => 'Senha alterada. As outras sessões foram encerradas.'])
            ->withCookie(app(JwtService::class)->sessionCookie($user->fresh()));
    }

    /**
     * Todos os dados do usuário em JSON (direito de portabilidade da LGPD).
     */
    public function export(Request $request)
    {
        $user = $request->user();

        $data = [
            'exported_at' => now()->toIso8601String(),
            'profile' => [
                'name' => $user->name,
                'email' => $user->email,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
            ],
            'categories' => $user->categories()
                ->get(['id', 'label', 'icon', 'color', 'created_at']),
            // O que criou e ainda vê: nada de um projeto de onde saiu (ADR-026)
            'tasks' => WorkAccess::createdTasks($user)
                ->with('subtasks:id,task_id,title,estimated_time,elapsed_time,completed,order,completed_at')
                ->orderBy('created_at')
                ->get()
                ->makeHidden(['user_id']),
            // Projetos (ADR-025); cada tarefa diz o seu no project_id
            'projects' => WorkAccess::createdProjects($user)
                ->orderBy('created_at')
                ->get(['id', 'title', 'description', 'category_id', 'target_date', 'status', 'created_at']),
            // Os projetos em que está, com o papel (ADR-026)
            'project_memberships' => ProjectMember::with('project:id,title')
                ->where('user_id', $user->id)
                ->orderBy('created_at')
                ->get()
                ->map(fn (ProjectMember $m) => [
                    'project_id' => $m->project_id,
                    'project' => $m->project?->title,
                    'role' => $m->role,
                    'joined_at' => $m->created_at->toIso8601String(),
                ]),
            // As sessões de trabalho da pessoa, de quando até quando (ADR-027)
            'work_sessions' => WorkSession::where('user_id', $user->id)
                ->orderBy('started_at')
                ->get(['task_id', 'subtask_id', 'started_at', 'ended_at', 'manual', 'note'])
                ->map(fn (WorkSession $s) => [
                    'task_id' => $s->task_id,
                    'subtask_id' => $s->subtask_id,
                    'started_at' => $s->started_at->toIso8601String(),
                    'ended_at' => $s->ended_at?->toIso8601String(),
                    'manual' => $s->manual,
                    'note' => $s->note,
                ]),
            // As mensagens que a pessoa escreveu nas conversas (ADR-028); apagada vai sem texto
            'messages' => Message::where('user_id', $user->id)
                ->where('kind', Message::MESSAGE)
                ->orderBy('created_at')
                ->get(['id', 'project_id', 'task_id', 'body', 'decided_at', 'edited_at', 'deleted_at', 'created_at', 'via'])
                ->map(fn (Message $m) => [
                    'id' => $m->id,
                    'project_id' => $m->project_id,
                    'task_id' => $m->task_id,
                    'body' => $m->deleted_at ? null : $m->body,
                    'decision' => $m->decided_at !== null,
                    'edited_at' => $m->edited_at?->toIso8601String(),
                    'deleted_at' => $m->deleted_at?->toIso8601String(),
                    'created_at' => $m->created_at->toIso8601String(),
                    'via' => $m->via,
                ]),
            // Os acessos pelo terminal (ADR-030): o aparelho e o uso, nunca o token
            'terminal_tokens' => $user->terminalTokens()->with('projects:id')->orderBy('created_at')->get()
                ->map(fn (TerminalToken $t) => [
                    'name' => $t->name,
                    'scope' => $t->scope,
                    'projects' => $t->all_projects ? 'all' : $t->projects->pluck('id')->values(),
                    'last_used_at' => $t->last_used_at?->toIso8601String(),
                    'created_at' => $t->created_at->toIso8601String(),
                ]),
            // Avisos do sino (ADR-026)
            'notices' => Notice::where('user_id', $user->id)
                ->orderBy('created_at')
                ->get(['id', 'kind', 'text', 'link', 'read_at', 'created_at']),
            // Contadores do Início (ADR-013), com cada registro
            'counters' => $user->counters()
                ->with('entries:id,counter_id,date,amount,created_at')
                ->orderBy('position')
                ->get(['id', 'kind', 'label', 'measure', 'unit_label', 'step', 'daily_goal', 'enabled', 'created_at']),
        ];

        $filename = 'rumo-meus-dados-'.now()->format('Y-m-d').'.json';

        return response()->json($data, 200, [
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Exclui a conta e tudo que pertence a ela (tarefas, categorias e
     * projetos saem por cascata no banco). Projeto em grupo fica com quem
     * fica (ADR-026): se a pessoa é a única dona de um, passa a posse antes.
     */
    public function destroy(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'password' => 'required|string|max:255',
        ], [
            'password.required' => 'Informe sua senha para confirmar.',
        ]);

        $this->ensurePassword($user, $data['password'], 'password');

        $blocking = Membership::blockingAccountDeletion($user);
        if ($blocking->isNotEmpty()) {
            throw ValidationException::withMessages([
                'password' => 'Passe a posse antes de excluir a conta. Você é a única dona ou dono de: '.$blocking->pluck('title')->implode(', ').'.',
            ]);
        }

        DB::transaction(function () use ($user) {
            Membership::handOverBeforeDeletion($user);
            $user->delete();
        });

        return response()->json(null, 204)->withoutCookie('token');
    }

    private function ensurePassword($user, ?string $password, string $field = 'current_password'): void
    {
        if (! $password) {
            throw ValidationException::withMessages([$field => 'Informe a senha atual.']);
        }

        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([$field => 'Senha incorreta.']);
        }
    }
}
