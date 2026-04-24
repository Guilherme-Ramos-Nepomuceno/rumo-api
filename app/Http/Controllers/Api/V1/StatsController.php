<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class StatsController extends Controller
{
    public function activity(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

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
                $category = $activity->category_id ? \App\Models\Category::find($activity->category_id) : null;
                return [
                    'date' => $activity->date,
                    'category' => $category ? $category->id : 'others',
                    'count' => (int) $activity->count
                ];
            })
        ]);
    }

    public function performance(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

        $month = $request->query('month', now()->format('Y-m'));
        // Removido o filtro de categoria aqui para retornar tudo e permitir filtro no front
        // ou se preferir manter o filtro no back, passamos o category_id

        $startOfMonth = Carbon::parse($month . '-01')->startOfMonth();
        $endOfMonth = Carbon::parse($month . '-01')->endOfMonth();

        $query = $user->tasks()
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$startOfMonth, $endOfMonth]);

        $performance = $query->select(
            DB::raw('DATE(completed_at) as date'),
            'category_id',
            DB::raw("AVG(CASE 
                WHEN expected_difficulty = 'very-easy' THEN 1
                WHEN expected_difficulty = 'easy' THEN 2
                WHEN expected_difficulty = 'medium' THEN 3
                WHEN expected_difficulty = 'hard' THEN 4
                WHEN expected_difficulty = 'very-hard' THEN 5
                ELSE NULL END) as avg_expected_difficulty"),
            DB::raw("AVG(CASE 
                WHEN actual_difficulty = 'very-easy' THEN 1
                WHEN actual_difficulty = 'easy' THEN 2
                WHEN actual_difficulty = 'medium' THEN 3
                WHEN actual_difficulty = 'hard' THEN 4
                WHEN actual_difficulty = 'very-hard' THEN 5
                ELSE NULL END) as avg_actual_difficulty"),
            DB::raw('AVG(expected_satisfaction) as avg_expected_satisfaction'),
            DB::raw('AVG(actual_satisfaction) as avg_actual_satisfaction')
        )
        ->groupBy('date', 'category_id')
        ->orderBy('date')
        ->get();

        return response()->json([
            'data' => $performance->map(function ($item) {
                $category = $item->category_id ? \App\Models\Category::find($item->category_id) : null;
                return [
                    'date' => $item->date,
                    'category' => $category ? $category->id : 'others',
                    'expected_difficulty' => round((float)$item->avg_expected_difficulty, 2),
                    'actual_difficulty' => round((float)$item->avg_actual_difficulty, 2),
                    'expected_satisfaction' => round((float)$item->avg_expected_satisfaction, 2),
                    'actual_satisfaction' => round((float)$item->avg_actual_satisfaction, 2),
                ];
            })
        ]);
    }

    private function mapCategoryId($categoryId)
    {
        if (!$categoryId || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $categoryId)) {
            return $categoryId;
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
        return $cat?->id;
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
