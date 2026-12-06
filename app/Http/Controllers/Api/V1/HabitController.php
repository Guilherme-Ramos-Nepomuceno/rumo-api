<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Habit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Hábitos sem funil (PRD-004, fase 4): o hábito nasce ativo e pode ser pausado.
 * Sem estágios, questionário, graduação nem vagas, e sem virar tarefa: o
 * registro é o check-in do hábito, que o Início mostra em "Hábitos de hoje".
 */
class HabitController extends Controller
{
    public function index(Request $request)
    {
        $habits = $request->user()->habits()->orderBy('created_at', 'desc')->get();

        return response()->json($habits->map(fn ($h) => $this->format($h)));
    }

    public function store(Request $request)
    {
        $data = $request->validate(array_merge(
            ['title' => 'required|string|max:255'],
            $this->rules(),
        ));

        $data['start_date'] = $data['start_date'] ?? now($this->userTimezone($request))->toDateString();
        $data = $this->withPause($data);

        $habit = $request->user()->habits()->create($data);

        return response()->json($this->format($habit->fresh()), 201);
    }

    public function show(Habit $habit)
    {
        Gate::authorize('view', $habit);

        return response()->json($this->format($habit));
    }

    public function update(Request $request, Habit $habit)
    {
        Gate::authorize('update', $habit);

        $data = $request->validate(array_merge(['title' => 'sometimes|string|max:255'], $this->rules()));
        $habit->update($this->withPause($data));

        return response()->json($this->format($habit->fresh()));
    }

    public function destroy(Habit $habit)
    {
        Gate::authorize('delete', $habit);

        // Soft delete: os check-ins continuam no histórico
        $habit->delete();

        return response()->json(null, 204);
    }

    private function rules(): array
    {
        return [
            'paused'          => 'sometimes|boolean',
            'start_date'      => 'nullable|date_format:Y-m-d',
            // Como registrar: marcar, quantidade (com unidade) ou tempo
            'tracks_time'     => 'nullable|boolean',
            'quantity_unit'   => 'nullable|string|max:24',
            'weekly_target'   => 'nullable|integer|between:1,7',
            'min_version'     => 'nullable|string|max:255',
            'std_version'     => 'nullable|string|max:255',
            'full_version'    => 'nullable|string|max:255',
            // "Depois de ___, eu ___" e o que deixar à vista
            'if_then_plan'    => 'nullable|string|max:2000',
            'environment_cue' => 'nullable|string|max:500',
        ];
    }

    /** "paused" vira paused_at: guarda quando pausou, e retomar limpa. */
    private function withPause(array $data): array
    {
        if (array_key_exists('paused', $data)) {
            $data['paused_at'] = $data['paused'] ? now() : null;
            unset($data['paused']);
        }

        return $data;
    }

    private function format(Habit $h): array
    {
        return [
            'id'              => $h->id,
            'title'           => $h->title,
            'paused'          => $h->paused_at !== null,
            'start_date'      => $h->start_date,
            'tracks_time'     => (bool) ($h->tracks_time ?? true),
            'quantity_unit'   => $h->quantity_unit,
            'weekly_target'   => $h->weekly_target,
            'min_version'     => $h->min_version,
            'std_version'     => $h->std_version,
            'full_version'    => $h->full_version,
            'if_then_plan'    => $h->if_then_plan,
            'environment_cue' => $h->environment_cue,
            'created_at'      => $h->created_at->toIso8601String(),
        ];
    }
}
