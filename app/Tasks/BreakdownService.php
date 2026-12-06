<?php

namespace App\Tasks;

use App\Llm\BreakdownClient;
use App\Llm\LlmFailure;
use App\Models\Category;
use App\Models\LlmSetting;
use App\Models\LlmUsage;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Decomposição de tarefa em subtarefas (fase 4).
 * Usa o LLM da própria pessoa quando há chave, modelo e limite diário disponíveis.
 * Caso contrário, usa os templates por categoria. Sempre aplica as mesmas regras de parada.
 */
class BreakdownService
{
    public const MAX_MINUTES = 25;

    public function __construct(private BreakdownClient $client)
    {
    }

    /**
     * @return array{source: string, limit_reached: bool, items: array<int, array<string, mixed>>, hint: ?array{factor: float, sample_size: int}}
     */
    public function breakdown(User $user, array $input, Carbon $now): array
    {
        $category = $this->category($user, $input['category_id'] ?? null);
        $hint = $this->estimationHint($user, $category?->id);

        $raw = null;
        $source = 'template';
        $limitReached = false;

        $llm = LlmSetting::where('user_id', $user->id)->first();

        if ($llm && $llm->api_key_encrypted && $llm->model) {
            if ($this->usedToday($user, $now) >= config('rumo.llm.daily_limit')) {
                $limitReached = true;
            } else {
                try {
                    $result = $this->client->breakdown(
                        Crypt::decryptString($llm->api_key_encrypted),
                        $llm->model,
                        [
                            'title' => $input['title'],
                            'description' => $input['description'] ?? null,
                            'category' => $category?->label,
                            'category_average_minutes' => $this->categoryAverageMinutes($user, $category?->id),
                        ],
                        $llm->provider ?? 'anthropic',
                    );

                    $raw = $result['items'];
                    $source = 'llm';

                    LlmUsage::create([
                        'user_id' => $user->id,
                        'provider' => $llm->provider,
                        'model' => $llm->model,
                        'purpose' => 'breakdown',
                        'input_tokens' => $result['input_tokens'],
                        'output_tokens' => $result['output_tokens'],
                        'created_at' => $now,
                    ]);
                } catch (\Throwable $e) {
                    // Falha do provedor (chave inválida, tempo esgotado, resposta fora do formato): cai nos templates
                    Log::info('breakdown fallback', ['user' => $user->id] + LlmFailure::logContext($e));
                }
            }
        }

        $raw ??= BreakdownTemplates::for($category?->label);

        return [
            'source' => $source,
            'limit_reached' => $limitReached,
            'items' => array_map(fn (array $item) => $this->checked($item, $hint), $raw),
            'hint' => $hint,
        ];
    }

    /**
     * PERT: (otimista + 4 × provável + pessimista) / 6.
     * Depois aplica a correção histórica, se houver. Marca para revisão o que não passa nas regras de parada.
     */
    public function checked(array $item, ?array $hint): array
    {
        $o = (int) ($item['minutes_optimistic'] ?? 0);
        $l = (int) ($item['minutes_likely'] ?? 0);
        $p = (int) ($item['minutes_pessimistic'] ?? 0);

        $pert = $o > 0 && $l > 0 && $p > 0 ? ($o + 4 * $l + $p) / 6 : $l;
        $corrected = $hint ? $pert * $hint['factor'] : $pert;

        $title = trim((string) ($item['title'] ?? ''));
        $criteria = trim((string) ($item['done_criteria'] ?? ''));

        return [
            'title' => $title,
            'done_criteria' => $criteria,
            'minutes_optimistic' => $o ?: null,
            'minutes_likely' => $l ?: null,
            'minutes_pessimistic' => $p ?: null,
            'estimate_minutes' => (int) round($corrected),
            'needs_review' => $title === ''
                || $criteria === ''
                || ($p ?: $l) > self::MAX_MINUTES
                || $corrected > self::MAX_MINUTES,
        ];
    }

    /**
     * Fator de correção pela própria história: mediana de real ÷ estimado nas tarefas concluídas
     * (mesma categoria, quando houver). Precisa de pelo menos 3 tarefas para valer.
     *
     * @return array{factor: float, sample_size: int}|null
     */
    public function estimationHint(User $user, ?string $categoryId): ?array
    {
        $ratios = Task::query()
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->whereNotNull('estimated_time')
            ->where('estimated_time', '>', 0)
            ->whereNotNull('elapsed_time')
            ->where('elapsed_time', '>', 0)
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->get(['estimated_time', 'elapsed_time'])
            ->map(fn ($t) => $t->elapsed_time / $t->estimated_time)
            ->sort()
            ->values();

        $n = $ratios->count();
        if ($n < 3) {
            return null;
        }

        $median = $n % 2 === 1
            ? $ratios[intdiv($n, 2)]
            : ($ratios[$n / 2 - 1] + $ratios[$n / 2]) / 2;

        return ['factor' => round(max(0.5, min(3.0, $median)), 2), 'sample_size' => $n];
    }

    private function category(User $user, ?string $id): ?Category
    {
        if (!$id) {
            return null;
        }

        return Category::where('id', $id)
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('is_system', true))
            ->first();
    }

    /** Tempo real médio da categoria, em minutos (o banco guarda segundos) */
    private function categoryAverageMinutes(User $user, ?string $categoryId): ?float
    {
        $avg = Task::query()
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->whereNotNull('elapsed_time')
            ->where('elapsed_time', '>', 0)
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->avg('elapsed_time');

        return $avg === null ? null : round((float) $avg / 60, 1);
    }

    private function usedToday(User $user, Carbon $now): int
    {
        return LlmUsage::where('user_id', $user->id)
            ->where('created_at', '>=', $now->copy()->startOfDay())
            ->count();
    }
}
