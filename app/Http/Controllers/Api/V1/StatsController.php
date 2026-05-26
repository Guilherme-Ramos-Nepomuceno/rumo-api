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

        $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d|before_or_equal:end_date',
            'end_date' => 'nullable|date_format:Y-m-d',
        ]);

        $startDate = Carbon::parse($request->query('start_date', now()->subYear()))->startOfDay();
        $endDate = Carbon::parse($request->query('end_date', now()))->endOfDay();
        $categoryId = $this->mapCategoryId($request->query('category_id'));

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

        $request->validate([
            'month' => 'nullable|date_format:Y-m',
        ]);

        $month = $request->query('month', now()->format('Y-m'));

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
}
