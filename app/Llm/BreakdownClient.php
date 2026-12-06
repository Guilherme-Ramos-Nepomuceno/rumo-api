<?php

namespace App\Llm;

/**
 * Roteia a chamada de decomposição e a listagem de modelos para o LlmClient do provedor.
 */
class BreakdownClient
{
    public const TOOL_NAME = BreakdownSchema::TOOL_NAME;

    public function clientFor(string $provider): LlmClient
    {
        return match ($provider) {
            'gemini' => new GeminiClient(),
            'openai' => new OpenAiClient(),
            default => new AnthropicClient(),
        };
    }

    /**
     * @param  array{title: string, description: ?string, category: ?string, category_average_minutes: ?float}  $context
     * @return array{items: array<int, array<string, mixed>>, input_tokens: int, output_tokens: int}
     */
    public function breakdown(string $apiKey, string $model, array $context, string $provider = 'anthropic'): array
    {
        return $this->clientFor($provider)->breakdown($apiKey, $model, $context);
    }

    /**
     * @return array<int, string>
     */
    public function listModels(string $apiKey, string $provider = 'anthropic'): array
    {
        return $this->clientFor($provider)->listModels($apiKey);
    }
}
