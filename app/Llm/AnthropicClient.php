<?php

namespace App\Llm;

use Illuminate\Support\Facades\Http;

class AnthropicClient implements LlmClient
{
    public function breakdown(string $apiKey, string $model, array $context): array
    {
        $provider = config('rumo.llm.providers.anthropic');

        $response = Http::withHeaders([
            'x-api-key' => $apiKey,
            'anthropic-version' => $provider['version_header'],
            'content-type' => 'application/json',
        ])
            ->timeout((int) config('rumo.llm.timeout_seconds'))
            ->post($provider['base_url'], [
                'model' => $model,
                'max_tokens' => 1200,
                'system' => BreakdownSchema::SYSTEM_PROMPT,
                'messages' => [[
                    'role' => 'user',
                    'content' => json_encode($context, JSON_UNESCAPED_UNICODE),
                ]],
                'tools' => [[
                    'name' => BreakdownSchema::TOOL_NAME,
                    'description' => 'Envia a lista de subtarefas.',
                    'input_schema' => BreakdownSchema::parameters(),
                ]],
                'tool_choice' => ['type' => 'tool', 'name' => BreakdownSchema::TOOL_NAME],
            ])
            ->throw();

        $block = collect($response->json('content', []))->firstWhere('type', 'tool_use');
        $items = $block['input']['items'] ?? null;

        if (! is_array($items)) {
            throw new \RuntimeException('Resposta do LLM sem subtarefas.');
        }

        return [
            'items' => $items,
            'input_tokens' => (int) $response->json('usage.input_tokens', 0),
            'output_tokens' => (int) $response->json('usage.output_tokens', 0),
        ];
    }

    public function listModels(string $apiKey): array
    {
        $provider = config('rumo.llm.providers.anthropic');

        $response = Http::withHeaders([
            'x-api-key' => $apiKey,
            'anthropic-version' => $provider['version_header'],
        ])
            ->timeout((int) config('rumo.llm.timeout_seconds'))
            ->get($provider['models_url'])
            ->throw();

        return collect($response->json('data', []))
            ->pluck('id')
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->values()
            ->all();
    }
}
