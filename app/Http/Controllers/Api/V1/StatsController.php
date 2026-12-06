<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Counter;
use App\Models\CounterEntry;
use App\Models\HabitCheckin;
use App\Models\Objective;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StatsController extends Controller
{
    public function activity(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

        $validated = $request->validate([
            'start_date'  => 'nullable|date_format:Y-m-d|before_or_equal:end_date',
            'end_date'    => 'nullable|date_format:Y-m-d',
            'category_id' => 'nullable|string|max:255',
        ]);

        // Dias inteiros no fuso do usuário, convertidos para UTC (como estão no banco)
        $tz = $this->userTimezone($request);
        $startDate = Carbon::parse($validated['start_date'] ?? now($tz)->subYear()->toDateString(), $tz)->startOfDay()->utc();
        $endDate = Carbon::parse($validated['end_date'] ?? now($tz)->toDateString(), $tz)->endOfDay()->utc();
        $categoryId = Category::resolveId($validated['category_id'] ?? null);

        $query = $user->tasks()
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [$startDate, $endDate]);

        if ($categoryId) {
            $query->where('category_id', $categoryId);
        }

        // Agrupa em PHP: o dia de cada conclusão depende do fuso do usuário,
        // e o DATE() do banco usaria o dia em UTC
        $activities = $query->get(['completed_at', 'category_id'])
            ->groupBy(fn ($task) => $task->completed_at->copy()->setTimezone($tz)->toDateString().'|'.$task->category_id)
            ->map(fn ($group, $key) => [
                'date' => explode('|', $key)[0],
                'category' => $group->first()->category_id ?? 'others',
                'count' => $group->count(),
            ])
            ->sortBy('date')
            ->values();

        return response()->json(['data' => $activities]);
    }

    /**
     * Revisão da semana ou do mês (PRD-004, fase 2): o que a Revisão e a antiga
     * Performance mostravam, num período só, no fuso da pessoa. Traz as tarefas
     * concluídas com a estimativa e as notas do que aconteceu, para o front
     * calcular "Seus tempos" e "Como foi", e o total de cada contador ligado.
     */
    public function review(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

        $validated = $request->validate([
            'period' => 'nullable|in:week,month',
            'week'   => 'nullable|string|regex:/^\d{4}-W\d{1,2}$/',
            'month'  => 'nullable|date_format:Y-m',
        ]);

        $tz = $this->userTimezone($request);
        $kind = $validated['period'] ?? 'week';

        if ($kind === 'month') {
            $key = $validated['month'] ?? now($tz)->format('Y-m');
            $start = Carbon::parse($key . '-01', $tz)->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $prevStart = $start->copy()->subMonthNoOverflow()->startOfMonth();
            $prevEnd = $prevStart->copy()->endOfMonth();
        } else {
            // Semana ISO ("o" é o ano ISO: 31/12 pode ser da W01 do ano seguinte)
            $key = $validated['week'] ?? now($tz)->format('o-\WW');
            [$year, $weekNum] = explode('-W', $key);
            $start = Carbon::now($tz)->setISODate((int) $year, (int) $weekNum)->startOfDay();
            $end = $start->copy()->addDays(6)->endOfDay();
            $prevStart = $start->copy()->subWeek();
            $prevEnd = $end->copy()->subWeek();
        }

        return response()->json([
            'period_kind' => $kind,
            'key'         => $key,
            'period'      => ['start' => $start->toDateString(), 'end' => $end->toDateString()],
            'summary'     => $this->reviewSummary($user, $start, $end, $tz, true),
            'previous'    => $this->reviewSummary($user, $prevStart, $prevEnd, $tz, false),
            'counters'    => $this->counterTotals($user, $start, $end),
        ]);
    }

    /** Números de um período; com detalhes, também as tarefas, as categorias e o objetivo que mais avançou. */
    private function reviewSummary($user, Carbon $start, Carbon $end, string $tz, bool $details): array
    {
        $tasks = $user->tasks()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$start->copy()->utc(), $end->copy()->utc()])
            ->select('id', 'title', 'category_id', 'elapsed_time', 'estimated_time', 'tracks_time',
                     'actual_difficulty', 'completed_at')
            ->orderBy('completed_at')
            ->get();

        $count = $tasks->count();
        // Sem satisfação (ADR-019)
        $summary = [
            'total_completed'    => $count,
            'total_time_seconds' => (int) $tasks->sum('elapsed_time'),
            'habits_completed'   => HabitCheckin::whereIn('habit_id', $user->habits()->select('id'))
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->whereIn('version', HabitCheckin::DONE_VERSIONS)
                ->count(),
            // Energia do dia (PRD-004, fase 3): quantos dias a pessoa disse ter pouca
            'low_energy_days'    => $user->energyLevels()
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->where('level', 'low')
                ->count(),
        ];

        if (!$details) {
            return $summary;
        }

        $topObjective = null;
        if ($count > 0) {
            $bestRow = DB::table('objective_task')
                ->select('objective_id', DB::raw('COUNT(*) as completed_count'))
                ->whereIn('task_id', $tasks->pluck('id'))
                ->groupBy('objective_id')
                ->orderByDesc('completed_count')
                ->first();

            $obj = $bestRow ? Objective::where('user_id', $user->id)->find($bestRow->objective_id) : null;
            if ($obj) {
                $topObjective = ['id' => $obj->id, 'title' => $obj->title, 'completed_count' => (int) $bestRow->completed_count];
            }
        }

        $byCategory = [];
        foreach ($tasks as $t) {
            $catId = $t->category_id ?? 'others';
            $byCategory[$catId] ??= ['count' => 0, 'time' => 0];
            $byCategory[$catId]['count']++;
            $byCategory[$catId]['time'] += $t->elapsed_time;
        }

        return $summary + [
            'top_objective' => $topObjective,
            'by_category'   => $byCategory,
            'tasks'         => $tasks->map(fn ($t) => [
                'id'                  => $t->id,
                'title'               => $t->title,
                'category_id'         => $t->category_id,
                'elapsed_time'        => (int) $t->elapsed_time,
                // Sem tempo (ADR-010), a estimativa não vale para "Seus tempos"
                'estimated_time'      => $t->tracks_time === false ? null : $t->estimated_time,
                'actual_difficulty'   => $t->actual_difficulty,
                'completed_at'        => $t->completed_at?->copy()->setTimezone($tz)->toDateString(),
            ])->values(),
        ];
    }

    /** Total de cada contador ligado no período, na unidade base (ADR-013), e em quantos dias bateu a meta. */
    private function counterTotals($user, Carbon $start, Carbon $end): array
    {
        $counters = Counter::where('user_id', $user->id)->where('enabled', true)->orderBy('position')->get();
        if ($counters->isEmpty()) {
            return [];
        }

        $byDay = CounterEntry::whereIn('counter_id', $counters->pluck('id'))
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->select('counter_id', 'date', DB::raw('SUM(amount) as total'))
            ->groupBy('counter_id', 'date')
            ->get()
            ->groupBy('counter_id');

        return $counters->map(function (Counter $c) use ($byDay) {
            $days = $byDay->get($c->id, collect());

            return [
                'id'         => $c->id,
                'kind'       => $c->kind,
                'label'      => $c->label,
                'measure'    => $c->measure,
                'unit_label' => $c->unit_label,
                'daily_goal' => $c->daily_goal,
                'total'      => max(0, (int) $days->sum('total')),
                'goal_days'  => $c->daily_goal ? $days->filter(fn ($d) => (int) $d->total >= $c->daily_goal)->count() : null,
            ];
        })->values()->all();
    }

    public function estimationPatterns(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

        $validated = $request->validate([
            'category_id'        => 'nullable|string|max:255',
        ]);

        $query = $user->tasks()
            ->where('status', 'completed')
            ->where('elapsed_time', '>', 0)
            ->where('estimated_time', '>', 0)
            ->where('completed_at', '>=', now()->subDays(90));

        if (!empty($validated['category_id'])) {
            $resolvedId = Category::resolveId($validated['category_id']);
            if ($resolvedId) $query->where('category_id', $resolvedId);
        }

        $tasks = $query->select('estimated_time', 'elapsed_time')->get();
        $count = $tasks->count();

        if ($count === 0) {
            return response()->json(['sample_size' => 0]);
        }

        $avgEstimated = $tasks->avg('estimated_time');
        $avgActual    = $tasks->avg('elapsed_time');
        $biasPct      = $avgEstimated > 0
            ? round(($avgActual - $avgEstimated) / $avgEstimated * 100, 1)
            : 0;

        return response()->json([
            'sample_size'          => $count,
            'avg_estimated_seconds' => (int) round($avgEstimated),
            'avg_actual_seconds'    => (int) round($avgActual),
            'bias_pct'             => $biasPct,
        ]);
    }
}
