<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\EnergyLevel;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Energia do dia (PRD-004, fase 3): uma pergunta por dia, três respostas.
 * Substitui o check-in com físico e mental de manhã e à tarde, e a Estamina.
 */
class EnergyController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to'   => 'nullable|date_format:Y-m-d',
        ]);

        $from = $validated['from'] ?? now($this->userTimezone($request))->subDays(30)->toDateString();

        $levels = $request->user()
            ->energyLevels()
            ->where('date', '>=', $from)
            ->when($validated['to'] ?? null, fn ($q, $to) => $q->where('date', '<=', $to))
            ->orderBy('date', 'desc')
            ->get();

        return response()->json($levels->map(fn ($l) => $this->format($l)));
    }

    /** Um por dia: responder de novo no mesmo dia troca a resposta. */
    public function update(Request $request)
    {
        $data = $request->validate([
            'date'  => 'nullable|date_format:Y-m-d',
            'level' => ['required', Rule::in(EnergyLevel::LEVELS)],
        ]);

        $date = $data['date'] ?? now($this->userTimezone($request))->toDateString();
        $level = $request->user()->energyLevels()->updateOrCreate(['date' => $date], ['level' => $data['level']]);

        return response()->json($this->format($level), $level->wasRecentlyCreated ? 201 : 200);
    }

    private function format(EnergyLevel $l): array
    {
        return ['date' => $l->date, 'level' => $l->level];
    }
}
