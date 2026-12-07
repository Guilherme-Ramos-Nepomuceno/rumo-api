<?php

namespace App\Http\Controllers\Api\V1;

use App\Access\WorkAccess;
use App\Http\Controllers\Controller;
use App\Models\HabitCheckin;
use App\Models\Task;
use App\Streak\StreakDays;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Sequência do Início e das atividades recorrentes. A API
 * entrega os dados; a regra mora no front (lib/streak.ts), com teste.
 */
class StreakController extends Controller
{
    /** Quantos dias para trás entram na conta: a sequência não passa disso. */
    private const DAYS_BACK = 400;

    /** Ocorrências por série: bastam para a sequência de qualquer recorrência. */
    private const OCCURRENCES_PER_SERIES = 60;

    public function settings(Request $request)
    {
        return response()->json(['streak_days' => StreakDays::of($request->user())]);
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate(['streak_days' => ['required', Rule::in(StreakDays::OPTIONS)]]);

        $user = $request->user();
        $user->forceFill(['streak_days' => $data['streak_days']])->save();

        return response()->json(['streak_days' => StreakDays::of($user)]);
    }

    /**
     * - streak_days: os dias que contam.
     * - days: dias (no fuso da pessoa) com ao menos uma conclusão, de tarefa ou de hábito.
     * - recurring: para cada tarefa periódica ativa, as ocorrências da série
     *   (prazo e conclusão), da mais recente para a mais antiga.
     */
    public function show(Request $request)
    {
        $user = $request->user();
        $tz = $this->userTimezone($request);
        $from = now($tz)->subDays(self::DAYS_BACK)->startOfDay();

        $taskDays = WorkAccess::personalTasks($user)
            ->where('status', 'completed')
            ->where('completed_at', '>=', $from->copy()->utc())
            ->pluck('completed_at')
            ->map(fn ($at) => Carbon::parse($at)->setTimezone($tz)->toDateString());

        // Hábito feito conta como conclusão; "não fiz", não
        $habitDays = HabitCheckin::query()
            ->whereIn('habit_id', $user->habits()->select('id'))
            ->whereIn('version', HabitCheckin::DONE_VERSIONS)
            ->where('date', '>=', $from->toDateString())
            ->pluck('date')
            ->map(fn ($date) => substr((string) $date, 0, 10));

        $days = $taskDays->merge($habitDays)->unique()->sort()->values();

        return response()->json([
            'streak_days' => StreakDays::of($user),
            'days' => $days,
            'recurring' => $this->recurring($user),
        ]);
    }

    private function recurring($user): array
    {
        $seriesIds = WorkAccess::personalTasks($user)
            ->where('is_periodic', true)
            ->where('status', '!=', 'completed')
            ->whereNotNull('series_id')
            ->distinct()
            ->pluck('series_id');

        if ($seriesIds->isEmpty()) {
            return [];
        }

        return Task::query()
            ->where('user_id', $user->id)
            ->whereIn('series_id', $seriesIds)
            ->orderByDesc('end_date')
            ->get(['series_id', 'end_date', 'completed_at', 'status'])
            ->groupBy('series_id')
            ->map(fn ($occurrences, $seriesId) => [
                'series_id' => $seriesId,
                'occurrences' => $occurrences->take(self::OCCURRENCES_PER_SERIES)->map(fn (Task $t) => [
                    'due' => $t->end_date?->toIso8601String(),
                    'completed_at' => $t->status === 'completed' ? $t->completed_at?->toIso8601String() : null,
                ])->values(),
            ])
            ->values()
            ->all();
    }
}
