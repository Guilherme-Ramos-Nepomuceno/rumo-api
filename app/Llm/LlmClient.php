<?php

namespace App\Llm;

/**
 * Contrato comum para provedores de LLM na decomposição de tarefas (PRD-002, seção 11).
 */
interface LlmClient
{
    /**
     * @param  array{title: string, description: ?string, category: ?string, category_average_minutes: ?float}  $context
     * @return array{items: array<int, array<string, mixed>>, input_tokens: int, output_tokens: int}
     */
    public function breakdown(string $apiKey, string $model, array $context): array;

    /**
     * Lista os modelos disponíveis para a chave informada.
     *
     * @return array<int, string>
     */
    public function listModels(string $apiKey): array;
}
