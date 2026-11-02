<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StatsController extends Controller
{
    // Reusable CASE WHEN for difficulty conversion (very-easy→1, easy→2, ..., very-hard→5)
    private const DIFFICULTY_CASE_WHEN = "(CASE
        WHEN %s = 'very-easy' THEN 1
        WHEN %s = 'easy' THEN 2
        WHEN %s = 'medium' THEN 3
        WHEN %s = 'hard' THEN 4
        WHEN %s = 'very-hard' THEN 5
        ELSE NULL END)";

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

    public function performance(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

        $validated = $request->validate([
            'month'       => 'nullable|date_format:Y-m',
            'category_id' => 'nullable|string|max:255',
        ]);

        $tz = $this->userTimezone($request);
        $month = $validated['month'] ?? now($tz)->format('Y-m');

        $startOfMonth = Carbon::parse($month . '-01', $tz)->startOfMonth()->utc();
        $endOfMonth = Carbon::parse($month . '-01', $tz)->endOfMonth()->utc();

        $difficultyCase = sprintf(self::DIFFICULTY_CASE_WHEN, 'expected_difficulty', 'expected_difficulty', 'expected_difficulty', 'expected_difficulty', 'expected_difficulty');
        $actualDifficultyCase = sprintf(self::DIFFICULTY_CASE_WHEN, 'actual_difficulty', 'actual_difficulty', 'actual_difficulty', 'actual_difficulty', 'actual_difficulty');

        $query = $user->tasks()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$startOfMonth, $endOfMonth]);

        if ($categoryId = Category::resolveId($validated['category_id'] ?? null)) {
            $query->where('category_id', $categoryId);
        }

        $performance = $query
            ->select(
                'id',
                'title',
                'completed_at',
                'category_id',
                'elapsed_time',
                'is_periodic',
                DB::raw("{$difficultyCase} as expected_difficulty_num"),
                DB::raw("{$actualDifficultyCase} as actual_difficulty_num"),
                'expected_satisfaction',
                'actual_satisfaction'
            )
            ->orderBy('completed_at')
            ->get();

        return response()->json([
            'data' => $performance->map(function ($item) use ($tz) {
                return [
                    'id' => $item->id,
                    'title' => $item->title,
                    'date' => $item->completed_at->copy()->setTimezone($tz)->toDateString(),
                    'category' => $item->category_id ?? 'others',
                    'expected_difficulty' => $item->expected_difficulty_num !== null ? (float)$item->expected_difficulty_num : null,
                    'actual_difficulty' => $item->actual_difficulty_num !== null ? (float)$item->actual_difficulty_num : null,
                    'expected_satisfaction' => $item->expected_satisfaction !== null ? (float)$item->expected_satisfaction : null,
                    'actual_satisfaction' => $item->actual_satisfaction !== null ? (float)$item->actual_satisfaction : null,
                    'elapsed_time' => $item->elapsed_time,
                    'is_periodic'  => (bool) $item->is_periodic,
                ];
            })
        ]);
    }

    public function weeklyReview(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

        $validated = $request->validate([
            'week' => 'nullable|string|regex:/^\d{4}-W\d{1,2}$/',
        ]);

        // Semana ISO no fuso do usuário ("o" é o ano ISO: 31/12 pode ser da W01 do ano seguinte)
        $tz = $this->userTimezone($request);
        $weekStr = $validated['week'] ?? now($tz)->format('o-\WW');
        [$year, $weekNum] = explode('-W', $weekStr);
        $monday = Carbon::now($tz)->setISODate((int)$year, (int)$weekNum)->startOfDay();
        $sunday = $monday->copy()->addDays(6)->endOfDay();

        $prevMonday = $monday->copy()->subWeek();
        $prevSunday = $sunday->copy()->subWeek();

        $buildSummary = function ($start, $end) use ($user, $tz) {
            $tasks = $user->tasks()
                ->where('status', 'completed')
                ->whereBetween('completed_at', [$start->copy()->utc(), $end->copy()->utc()])
                ->select('id', 'title', 'category_id', 'elapsed_time', 'estimated_time',
                         'expected_difficulty', 'actual_difficulty', 'actual_satisfaction',
                         'completed_at')
                ->get();

            $count = $tasks->count();
            $totalTime = $tasks->sum('elapsed_time');
            $avgSatisfaction = $count > 0 ? round($tasks->whereNotNull('actual_satisfaction')->avg('actual_satisfaction'), 2) : null;

            $byCategory = [];
            foreach ($tasks as $t) {
                $catId = $t->category_id ?? 'others';
                if (!isset($byCategory[$catId])) $byCategory[$catId] = ['count' => 0, 'time' => 0];
                $byCategory[$catId]['count']++;
                $byCategory[$catId]['time'] += $t->elapsed_time;
            }

            return [
                'total_completed'        => $count,
                'total_time_seconds'     => (int) $totalTime,
                'avg_satisfaction'       => $avgSatisfaction,
                'by_category'           => $byCategory,
                'tasks'                 => $tasks->map(fn ($t) => [
                    'id'               => $t->id,
                    'title'            => $t->title,
                    'category_id'      => $t->category_id,
                    'elapsed_time'     => $t->elapsed_time,
                    'estimated_time'   => $t->estimated_time,
                    'actual_satisfaction' => $t->actual_satisfaction,
                    'completed_at'     => $t->completed_at?->copy()->setTimezone($tz)->toDateString(),
                ])->values(),
            ];
        };

        $current  = $buildSummary($monday, $sunday);
        $previous = $buildSummary($prevMonday, $prevSunday);

        return response()->json([
            'week'    => $weekStr,
            'period'  => ['start' => $monday->toDateString(), 'end' => $sunday->toDateString()],
            'summary' => $current,
            'vs_last_week' => [
                'total_completed'    => $previous['total_completed'],
                'total_time_seconds' => $previous['total_time_seconds'],
                'avg_satisfaction'   => $previous['avg_satisfaction'],
            ],
        ]);
    }

    public function estimationPatterns(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

        $validated = $request->validate([
            'category_id'        => 'nullable|string|max:255',
            'expected_difficulty' => 'nullable|in:very-easy,easy,medium,hard,very-hard',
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

        if (!empty($validated['expected_difficulty'])) {
            $query->where('expected_difficulty', $validated['expected_difficulty']);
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
