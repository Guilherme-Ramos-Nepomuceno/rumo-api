<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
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

        $startDate = Carbon::parse($validated['start_date'] ?? now()->subYear())->startOfDay();
        $endDate = Carbon::parse($validated['end_date'] ?? now())->endOfDay();
        $categoryId = $this->mapCategoryId($validated['category_id'] ?? null);

        $query = $user->tasks()
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [$startDate, $endDate]);

        if ($categoryId) {
            $query->where('category_id', $categoryId);
        }

        $activities = $query->select(
            DB::raw('DATE(completed_at) as date'),
            'category_id',
            DB::raw('count(*) as count')
        )
        ->groupBy('date', 'category_id')
        ->orderBy('date')
        ->get();

        return response()->json([
            'data' => $activities->map(function ($activity) {
                return [
                    'date' => $activity->date,
                    'category' => $activity->category_id ?? 'others',
                    'count' => (int) $activity->count
                ];
            })
        ]);
    }

    public function performance(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

        $validated = $request->validate([
            'month'       => 'nullable|date_format:Y-m',
            'category_id' => 'nullable|string|max:255',
        ]);

        $month = $validated['month'] ?? now()->format('Y-m');

        $startOfMonth = Carbon::parse($month . '-01')->startOfMonth();
        $endOfMonth = Carbon::parse($month . '-01')->endOfMonth();

        $difficultyCase = sprintf(self::DIFFICULTY_CASE_WHEN, 'expected_difficulty', 'expected_difficulty', 'expected_difficulty', 'expected_difficulty', 'expected_difficulty');
        $actualDifficultyCase = sprintf(self::DIFFICULTY_CASE_WHEN, 'actual_difficulty', 'actual_difficulty', 'actual_difficulty', 'actual_difficulty', 'actual_difficulty');

        $performance = $user->tasks()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$startOfMonth, $endOfMonth])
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
            'data' => $performance->map(function ($item) {
                return [
                    'id' => $item->id,
                    'title' => $item->title,
                    'date' => Carbon::parse($item->completed_at)->toDateString(),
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

    private function mapCategoryId($categoryId)
    {
        // Skip if already a UUID or empty
        if (!$categoryId || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $categoryId)) {
            return $categoryId;
        }

        // Cache label→UUID mapping in memory (static) to avoid repeated queries
        static $categoryCache = [];

        if (isset($categoryCache[$categoryId])) {
            return $categoryCache[$categoryId];
        }

        $mapping = [
            'study' => 'Estudo',
            'work' => 'Trabalho',
            'health' => 'Saúde',
            'training' => 'Treino',
            'leisure' => 'Lazer',
            'water' => 'Água',
            'food' => 'Alimentação',
            'home' => 'Casa',
            'others' => 'Outros'
        ];

        $mappedLabel = $mapping[$categoryId] ?? $categoryId;
        $cat = \App\Models\Category::where('label', $mappedLabel)->first();
        $result = $cat?->id;

        // Cache the result for future calls in this request
        $categoryCache[$categoryId] = $result;

        return $result;
    }

    private function getFrontendCategoryKey($label)
    {
        $mapping = [
            'Estudo' => 'study',
            'Trabalho' => 'work',
            'Saúde' => 'health',
            'Treino' => 'training',
            'Lazer' => 'leisure',
            'Água' => 'water',
            'Alimentação' => 'food',
            'Casa' => 'home',
            'Outros' => 'others'
        ];

        return $mapping[$label] ?? 'others';
    }

    public function weeklyReview(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

        $validated = $request->validate([
            'week' => 'nullable|string|regex:/^\d{4}-W\d{1,2}$/',
        ]);

        // Calcular segunda e domingo da semana ISO
        $weekStr = $validated['week'] ?? now()->format('Y-\WW');
        [$year, $weekNum] = explode('-W', $weekStr);
        $monday = Carbon::now()->setISODate((int)$year, (int)$weekNum)->startOfDay();
        $sunday = $monday->copy()->addDays(6)->endOfDay();

        $prevMonday = $monday->copy()->subWeek();
        $prevSunday = $sunday->copy()->subWeek();

        $buildSummary = function ($start, $end) use ($user) {
            $tasks = $user->tasks()
                ->where('status', 'completed')
                ->whereBetween('completed_at', [$start, $end])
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

            $diffCase = sprintf(self::DIFFICULTY_CASE_WHEN, 'actual_difficulty', 'actual_difficulty', 'actual_difficulty', 'actual_difficulty', 'actual_difficulty');
            $expDiffCase = sprintf(self::DIFFICULTY_CASE_WHEN, 'expected_difficulty', 'expected_difficulty', 'expected_difficulty', 'expected_difficulty', 'expected_difficulty');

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
                    'completed_at'     => $t->completed_at?->toDateString(),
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
            $resolvedId = \App\Models\Category::resolveId($validated['category_id']);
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
