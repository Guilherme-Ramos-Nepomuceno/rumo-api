<?php

namespace App\Llm;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Busca e guarda em cache (24h) a lista de modelos de cada provedor por usuário.
 * Se a busca falhar, cai na lista fixa de config('rumo.llm.providers').
 */
class ProviderModels
{
    public const CACHE_TTL_HOURS = 24;

    public function __construct(private BreakdownClient $client)
    {
    }

    /**
     * @return array<int, string>
     */
    public function forUser(string $userId, string $provider): array
    {
        $cached = Cache::get($this->cacheKey($userId, $provider));
        if (is_array($cached) && count($cached) > 0) {
            return $cached;
        }

        return config("rumo.llm.providers.{$provider}.models", []);
    }

    /**
     * @return array<int, string>
     */
    public function refresh(string $userId, string $provider, string $apiKey): array
    {
        try {
            $models = $this->client->listModels($apiKey, $provider);
            if (count($models) > 0) {
                Cache::put($this->cacheKey($userId, $provider), $models, now()->addHours(self::CACHE_TTL_HOURS));

                return $models;
            }
        } catch (\Throwable $e) {
            Log::info('llm models fallback', ['provider' => $provider] + LlmFailure::logContext($e));
        }

        return $this->forUser($userId, $provider);
    }

    private function cacheKey(string $userId, string $provider): string
    {
        return "llm_models:{$userId}:{$provider}";
    }
}
