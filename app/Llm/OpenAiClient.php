<?php

namespace App\Llm;

use Illuminate\Support\Facades\Http;

class OpenAiClient implements LlmClient
{
    public function breakdown(string $apiKey, string $model, array $context): array
    {
        $provider = config('rumo.llm.providers.openai');

        $response = Http::withToken($apiKey)
            ->timeout((int) config('rumo.llm.timeout_seconds'))
            ->post($provider['base_url'], [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => BreakdownSchema::SYSTEM_PROMPT],
                    ['role' => 'user', 'content' => json_encode($context, JSON_UNESCAPED_UNICODE)],
                ],
                'tools' => [[
                    'type' => 'function',
                    'function' => [
                        'name' => BreakdownSchema::TOOL_NAME,
                        'description' => 'Envia a lista de subtarefas.',
                        'parameters' => BreakdownSchema::parameters(),
                    ],
                ]],
                'tool_choice' => [
                    'type' => 'function',
                    'function' => ['name' => BreakdownSchema::TOOL_NAME],
                ],
            ])
            ->throw();

        $argsRaw = $response->json('choices.0.message.tool_calls.0.function.arguments');
        $decoded = is_string($argsRaw) ? json_decode($argsRaw, true) : $argsRaw;
        $items = is_array($decoded) ? ($decoded['items'] ?? null) : null;

        if (! is_array($items)) {
            throw new \RuntimeException('Resposta da OpenAI sem subtarefas.');
        }

        return [
            'items' => $items,
            'input_tokens' => (int) $response->json('usage.prompt_tokens', 0),
            'output_tokens' => (int) $response->json('usage.completion_tokens', 0),
        ];
    }

    public function listModels(string $apiKey): array
    {
        $modelsUrl = (string) config('rumo.llm.providers.openai.models_url');

        $response = Http::withToken($apiKey)
            ->timeout((int) config('rumo.llm.timeout_seconds'))
            ->get($modelsUrl)
            ->throw();

        return collect($response->json('data', []))
            ->pluck('id')
            ->filter(fn ($id) => is_string($id) && preg_match('/^(gpt|o\d|chatgpt)/i', $id))
            ->sort()
            ->values()
            ->all();
    }
}
