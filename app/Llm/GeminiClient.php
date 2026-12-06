<?php

namespace App\Llm;

use Illuminate\Support\Facades\Http;

/**
 * A chave vai no cabeçalho x-goog-api-key, nunca na URL: a URL aparece em
 * mensagens de erro e em logs (ADR-022).
 */
class GeminiClient implements LlmClient
{
    public function breakdown(string $apiKey, string $model, array $context): array
    {
        $baseUrl = rtrim((string) config('rumo.llm.providers.gemini.base_url'), '/');
        $url = "{$baseUrl}/models/".rawurlencode($model).':generateContent';

        $response = Http::withHeaders(['content-type' => 'application/json', 'x-goog-api-key' => $apiKey])
            ->timeout((int) config('rumo.llm.timeout_seconds'))
            ->post($url, [
                'systemInstruction' => [
                    'parts' => [['text' => BreakdownSchema::SYSTEM_PROMPT]],
                ],
                'contents' => [[
                    'role' => 'user',
                    'parts' => [['text' => json_encode($context, JSON_UNESCAPED_UNICODE)]],
                ]],
                'tools' => [[
                    'functionDeclarations' => [[
                        'name' => BreakdownSchema::TOOL_NAME,
                        'description' => 'Envia a lista de subtarefas.',
                        'parameters' => BreakdownSchema::parameters(),
                    ]],
                ]],
                'toolConfig' => [
                    'functionCallingConfig' => [
                        'mode' => 'ANY',
                        'allowedFunctionNames' => [BreakdownSchema::TOOL_NAME],
                    ],
                ],
            ])
            ->throw();

        $parts = $response->json('candidates.0.content.parts', []);
        $call = collect($parts)->first(fn ($p) => isset($p['functionCall']['name']) && $p['functionCall']['name'] === BreakdownSchema::TOOL_NAME);
        $items = $call['functionCall']['args']['items'] ?? null;

        if (! is_array($items)) {
            throw new \RuntimeException('Resposta do Gemini sem subtarefas.');
        }

        return [
            'items' => $items,
            'input_tokens' => (int) $response->json('usageMetadata.promptTokenCount', 0),
            'output_tokens' => (int) $response->json('usageMetadata.candidatesTokenCount', 0),
        ];
    }

    public function listModels(string $apiKey): array
    {
        $modelsUrl = (string) config('rumo.llm.providers.gemini.models_url');

        $response = Http::withHeaders(['x-goog-api-key' => $apiKey])
            ->timeout((int) config('rumo.llm.timeout_seconds'))
            ->get($modelsUrl)
            ->throw();

        return collect($response->json('models', []))
            ->filter(fn ($m) => in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true))
            ->map(fn ($m) => preg_replace('/^models\//', '', (string) ($m['name'] ?? '')))
            ->filter(fn ($id) => $id !== '')
            ->values()
            ->all();
    }
}
