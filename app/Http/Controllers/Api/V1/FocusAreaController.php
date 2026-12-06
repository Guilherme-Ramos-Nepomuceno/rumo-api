<?php

namespace App\Http\Controllers\Api\V1;

use App\FocusAreas\FocusAreaCatalog;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Counter;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Áreas de foco da pessoa (ADR-009, PRD-001 fase 3).
 *
 * PUT recebe a lista inteira, na ordem: adicionar é mandar com a área nova,
 * remover é mandar sem ela. Área nova cria as categorias que faltam; área
 * removida só esconde módulos, nunca apaga nada.
 */
class FocusAreaController extends Controller
{
    public function show(Request $request)
    {
        return response()->json($this->payload($request->user()));
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'areas'                 => 'required|array|min:1|max:6',
            'areas.*'               => ['required', 'distinct', Rule::in(FocusAreaCatalog::keys())],
            // Na primeira escolha, a pessoa pode desmarcar categorias sugeridas
            'skip_categories'       => 'nullable|array|max:20',
            'skip_categories.*'     => 'string|max:255',
        ]);

        $user = $request->user();
        $before = $user->onboarded_at ? FocusAreaCatalog::areasOf($user) : [];
        $areas = array_values($data['areas']);
        $added = array_values(array_diff($areas, $before));
        $created = [];

        DB::transaction(function () use ($user, $before, $areas, $added, $data, &$created) {
            // Compara com todas as categorias dela e do sistema, mesmo as escondidas
            $existing = Category::where(fn ($q) => $q->where('user_id', $user->id)->orWhere('is_system', true))->pluck('label')->all();
            foreach (FocusAreaCatalog::categoriesToCreate($added, $existing, $data['skip_categories'] ?? []) as $category) {
                $created[] = $user->categories()->create([
                    'label'    => $category['label'],
                    'icon'     => $category['icon'],
                    'quadrant' => $category['quadrant'],
                    'color'    => '#94a3b8', // a cor exibida é a do quadrante (ADR-008)
                ])->label;
            }

            $this->syncCounters($user, $before, $areas);

            $user->forceFill([
                'focus_areas'  => $areas,
                'onboarded_at' => $user->onboarded_at ?? now(),
            ])->save();
        });

        return response()->json($this->payload($user->fresh()) + ['created_categories' => $created]);
    }

    /**
     * Contadores das áreas (ADR-013): área nova liga o dela (ou cria, sem meta);
     * área removida desliga o que nenhuma outra área ativa usa. Nunca apaga registros.
     */
    private function syncCounters(User $user, array $before, array $areas): void
    {
        $wanted = FocusAreaCatalog::counterKinds($areas);
        $existing = Counter::where('user_id', $user->id)->where('kind', '!=', 'custom')->get()->keyBy('kind');

        foreach (FocusAreaCatalog::counterKinds(array_diff($areas, $before)) as $kind) {
            $existing->has($kind)
                ? $existing[$kind]->update(['enabled' => true])
                : CounterController::createPreset($user, $kind);
        }
        foreach (array_diff(FocusAreaCatalog::counterKinds($before), $wanted) as $kind) {
            $existing->get($kind)?->update(['enabled' => false]);
        }
    }

    private function payload(User $user): array
    {
        $areas = FocusAreaCatalog::areasOf($user);

        return [
            'areas'     => $user->focus_areas ? $areas : [],
            'active'    => $areas,
            'onboarded' => $user->onboarded_at !== null,
            'catalog'   => FocusAreaCatalog::publicCatalog(),
        ];
    }
}
