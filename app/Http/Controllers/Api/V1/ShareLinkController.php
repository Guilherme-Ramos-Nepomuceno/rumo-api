<?php

namespace App\Http\Controllers\Api\V1;

use App\Access\WorkAccess;
use App\Http\Controllers\Controller;
use App\Models\Habit;
use App\Models\ShareLink;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Links públicos da própria pessoa (ADR-012): ver o link ativo
 * de um item, criar (ou trocar) e desativar. A página pública fica no
 * PublicShareController.
 */
class ShareLinkController extends Controller
{
    /** O link ativo de um item, ou todos os links ativos da pessoa quando chamado sem filtro. */
    public function show(Request $request)
    {
        if (! $request->has('kind') && ! $request->has('target_id')) {
            $user = $request->user();
            $links = ShareLink::active()
                ->where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->get();

            $taskTitles = WorkAccess::createdTasks($user)
                ->whereIn('id', $links->where('kind', 'task')->pluck('target_id'))
                ->pluck('title', 'id');
            $habitTitles = Habit::where('user_id', $user->id)
                ->whereIn('id', $links->where('kind', 'habit')->pluck('target_id'))
                ->pluck('title', 'id');

            return response()->json([
                'links' => $links->map(fn (ShareLink $link) => array_merge($this->format($link), [
                    'title' => $link->kind === 'task'
                        ? ($taskTitles[$link->target_id] ?? 'Tarefa')
                        : ($habitTitles[$link->target_id] ?? 'Hábito'),
                ]))->values(),
            ]);
        }

        $data = $request->validate([
            'kind' => ['required', Rule::in(ShareLink::KINDS)],
            'target_id' => 'required|uuid',
        ]);

        $link = ShareLink::active()
            ->where('user_id', $request->user()->id)
            ->where('kind', $data['kind'])
            ->where('target_id', $data['target_id'])
            ->first();

        return response()->json(['link' => $link ? $this->format($link) : null]);
    }

    /**
     * Cria o link do item. Se já havia um, ele é trocado por outro: o endereço
     * antigo para de funcionar, e os extras e a validade passam a ser os novos.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(ShareLink::KINDS)],
            'target_id' => 'required|uuid',
            'includes' => 'present|array',
            'includes.*' => ['distinct', Rule::in(ShareLink::EXTRAS)],
            'expires_in_days' => ['nullable', 'integer', Rule::in(ShareLink::EXPIRES_IN_DAYS)],
        ]);

        $user = $request->user();
        $this->authorizeTarget($request, $data['kind'], $data['target_id']);

        ShareLink::where('user_id', $user->id)
            ->where('kind', $data['kind'])
            ->where('target_id', $data['target_id'])
            ->delete();

        $link = ShareLink::create([
            'user_id' => $user->id,
            'token' => ShareLink::newToken(),
            'kind' => $data['kind'],
            'target_id' => $data['target_id'],
            'includes' => array_values($data['includes']),
            'timezone' => $this->userTimezone($request),
            'expires_at' => isset($data['expires_in_days']) ? now()->addDays($data['expires_in_days']) : null,
        ]);

        return response()->json(['link' => $this->format($link)], 201);
    }

    public function destroy(Request $request, ShareLink $shareLink)
    {
        abort_unless($shareLink->user_id === $request->user()->id, 404);
        $shareLink->delete();

        return response()->noContent();
    }

    /**
     * O item existe e é da pessoa: a tarefa, ela criou e ainda vê (ADR-026),
     * nada de um projeto de onde saiu. 404 no resto, sem dizer por quê.
     */
    private function authorizeTarget(Request $request, string $kind, string $targetId): void
    {
        $user = $request->user();

        if ($kind === 'task') {
            abort_unless(WorkAccess::createdTasks($user)->whereKey($targetId)->exists(), 404);

            return;
        }

        abort_unless(Habit::where('user_id', $user->id)->whereKey($targetId)->exists(), 404);
    }

    private function format(ShareLink $link): array
    {
        return [
            'id' => $link->id,
            'token' => $link->token,
            'kind' => $link->kind,
            'target_id' => $link->target_id,
            'includes' => $link->includes ?? [],
            'expires_at' => $link->expires_at?->toIso8601String(),
            'created_at' => $link->created_at?->toIso8601String(),
        ];
    }
}
