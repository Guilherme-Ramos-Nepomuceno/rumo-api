<?php

return [

    /*
    | Decomposição de tarefas por LLM (fase 4b + PRD-002 fase 8).
    | A chave e o modelo são escolhidos por cada pessoa na tela de configurações.
    */
    'llm' => [
        // Chamadas por usuário por dia. Depois disso, a decomposição volta para os templates.
        'daily_limit' => (int) env('RUMO_LLM_DAILY_LIMIT', 20),
        'timeout_seconds' => (int) env('RUMO_LLM_TIMEOUT', 20),

        'providers' => [
            'anthropic' => [
                'label' => 'Claude (Anthropic)',
                'base_url' => 'https://api.anthropic.com/v1/messages',
                'models_url' => 'https://api.anthropic.com/v1/models',
                'version_header' => '2023-06-01',
                'models' => [
                    'claude-fable-5-2',
                    'claude-opus-5-5',
                    'claude-sonnet-5-5',
                    'claude-haiku-5-5',
                ],
            ],
            'gemini' => [
                'label' => 'Google Gemini',
                'base_url' => 'https://generativelanguage.googleapis.com/v1beta',
                'models_url' => 'https://generativelanguage.googleapis.com/v1beta/models',
                'models' => [
                    'gemini-2.5-flash',
                    'gemini-2.5-pro',
                    'gemini-2.0-flash',
                ],
            ],
            'openai' => [
                'label' => 'OpenAI',
                'base_url' => 'https://api.openai.com/v1/chat/completions',
                'models_url' => 'https://api.openai.com/v1/models',
                'models' => [
                    'gpt-4o-mini',
                    'gpt-4o',
                    'o3-mini',
                ],
            ],
        ],
    ],

];
