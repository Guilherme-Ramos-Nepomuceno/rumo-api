<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Habit;
use App\Models\HabitCheckin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class HabitCheckinController extends Controller
{
    public function index(Request $request, Habit $habit)
    {
        Gate::authorize('view', $habit);

        $validated = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to'   => 'nullable|date_format:Y-m-d',
        ]);

        $checkins = $habit->checkins()
            ->when($validated['from'] ?? null, fn ($q, $from) => $q->where('date', '>=', $from))
            ->when($validated['to'] ?? null, fn ($q, $to) => $q->where('date', '<=', $to))
            ->orderBy('date', 'desc')
            ->get();

        return response()->json($checkins->map(fn ($c) => $this->format($c)));
    }

    /**
     * Um check-in por dia: registrar de novo no mesmo dia substitui o anterior.
     */
    public function store(Request $request, Habit $habit)
    {
        Gate::authorize('update', $habit);

        $data = $request->validate([
            'date'                  => 'nullable|date_format:Y-m-d',
            'version'               => ['required', Rule::in(HabitCheckin::VERSIONS)],
            'quantity'              => 'nullable|numeric|min:0|max:100000',
            'elapsed_seconds'       => 'nullable|integer|min:0|max:86400',
        ]);

        $date = $data['date'] ?? now($this->userTimezone($request))->toDateString();

        $checkin = $habit->checkins()->updateOrCreate(
            ['date' => $date],
            collect($data)->except('date')->toArray(),
        );

        return response()->json($this->format($checkin), $checkin->wasRecentlyCreated ? 201 : 200);
    }

    private function format(HabitCheckin $c): array
    {
        return [
            'id'                    => $c->id,
            'habit_id'              => $c->habit_id,
            'date'                  => $c->date,
            'version'               => $c->version,
            'quantity'              => $c->quantity,
            'elapsed_seconds'       => $c->elapsed_seconds,
        ];
    }
}
