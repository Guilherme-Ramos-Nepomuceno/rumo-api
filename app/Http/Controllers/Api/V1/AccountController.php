<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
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

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'current_password' => 'nullable|string|max:255',
        ], [
            'name.required' => 'Informe seu nome.',
            'email.required' => 'Informe seu e-mail.',
            'email.email' => 'Informe um e-mail válido.',
            'email.unique' => 'Este e-mail já está cadastrado.',
        ]);

        // Trocar o e-mail muda o login: exige a senha atual
        if (isset($data['email']) && $data['email'] !== $user->email) {
            $this->ensurePassword($user, $data['current_password'] ?? null);
        }

        $user->update(collect($data)->only(['name', 'email'])->all());

        return response()->json(['user' => ['name' => $user->name, 'email' => $user->email]]);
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
                'created_at' => $user->created_at?->toIso8601String(),
            ],
            'categories' => $user->categories()
                ->get(['id', 'label', 'icon', 'color', 'created_at']),
            'tasks' => $user->tasks()
                ->with('subtasks:id,task_id,title,estimated_time,elapsed_time,completed,order,completed_at')
                ->orderBy('created_at')
                ->get()
                ->makeHidden(['user_id']),
            'objectives' => $user->objectives()
                ->with('tasks:id')
                ->orderBy('created_at')
                ->get()
                ->map(fn ($o) => [
                    ...$o->only(['id', 'title', 'description', 'category_id', 'target_date', 'status', 'progress', 'created_at']),
                    'task_ids' => $o->tasks->pluck('id'),
                ]),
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
     * objetivos saem por cascata no banco).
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

        DB::transaction(fn () => $user->delete());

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
