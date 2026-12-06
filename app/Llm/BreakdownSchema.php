<?php

namespace App\Llm;

class BreakdownSchema
{
    public const TOOL_NAME = 'submit_breakdown';

    public const SYSTEM_PROMPT = 'Você quebra uma tarefa em subtarefas de até 25 minutos. Cada subtarefa começa com verbo concreto, tem um critério de pronto observável e três estimativas em minutos (otimista, provável, pessimista). Responda só pela ferramenta. Textos em português do Brasil.';

    public static function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'items' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 12,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'done_criteria' => ['type' => 'string'],
                            'minutes_optimistic' => ['type' => 'integer', 'minimum' => 1],
                            'minutes_likely' => ['type' => 'integer', 'minimum' => 1],
                            'minutes_pessimistic' => ['type' => 'integer', 'minimum' => 1],
                        ],
                        'required' => ['title', 'done_criteria', 'minutes_optimistic', 'minutes_likely', 'minutes_pessimistic'],
                    ],
                ],
            ],
            'required' => ['items'],
        ];
    }
}
