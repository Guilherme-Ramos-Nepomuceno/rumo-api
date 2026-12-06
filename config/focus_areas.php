<?php

/*
| Catálogo das áreas de foco (ADR-009, PRD-001 fase 3). Fonte única: o front lê
| por GET /focus-areas. Uma área nova é uma entrada aqui. Desde o PRD-004
| (fase 6), a área é só o pacote inicial: não esconde telas nem muda o Início.
|
| - categories: criadas ao escolher a área, com ícone e quadrante (ADR-008).
| - counters: contadores que a área põe no Início (ADR-013). Nascem sem meta:
|   o Início mostra o que fazem e um botão para configurar.
| - system_categories: categorias do sistema que a área mostra ("Outros" aparece sempre).
| - defaults: padrão da primeira escolha (anotar tempo em tarefa nova).
*/

return [

    // Contadores prontos (ADR-013). Água mede em ml; Leitura, em páginas ou tempo
    // (a pessoa escolhe ao configurar). Personalizados não estão aqui.
    'counters' => [
        'water' => [
            'label'       => 'Água',
            'description' => 'Os copos do dia, um toque por copo.',
            'measures'    => ['ml'],
        ],
        'reading' => [
            'label'       => 'Leitura',
            'description' => 'Páginas ou tempo de leitura por dia, com a semana em barras.',
            'measures'    => ['pages', 'time'],
        ],
    ],

    'areas' => [
        'health' => [
            'label'       => 'Saúde',
            'description' => 'Treino, alimentação, água e sono, com contagens rápidas.',
            'categories'  => [
                ['label' => 'Treino', 'icon' => 'Dumbbell', 'quadrant' => 'physical'],
                ['label' => 'Alimentação', 'icon' => 'Utensils', 'quadrant' => 'physical'],
                ['label' => 'Sono', 'icon' => 'Moon', 'quadrant' => 'recovery'],
            ],
            'counters'    => ['water'],
            'system_categories' => ['Saúde'],
            'defaults' => ['tracks_time' => false],
        ],
        'work' => [
            'label'       => 'Trabalho',
            'description' => 'Projetos e entregas no Kanban, com prazos e objetivos.',
            'categories'  => [
                ['label' => 'Projetos', 'icon' => 'FolderOpen', 'quadrant' => 'mental'],
                ['label' => 'Reuniões', 'icon' => 'Users', 'quadrant' => 'social'],
                ['label' => 'Administrativo', 'icon' => 'FileText', 'quadrant' => 'mental'],
            ],
            'system_categories' => ['Trabalho'],
            'defaults' => ['tracks_time' => true],
        ],
        'study' => [
            'label'       => 'Estudo',
            'description' => 'Estudo e leitura, com páginas e tempo de estudo.',
            'categories'  => [],
            'counters'    => ['reading'],
            'system_categories' => ['Estudo'],
            'defaults' => ['tracks_time' => true],
        ],
        // Criar e largar viraram uma área só (PRD-004, fase 6): a direção é escolhida
        // ao criar cada hábito
        'habits' => [
            'label'       => 'Hábitos',
            'description' => 'Criar uma rotina nova ou largar um hábito, começando pequeno.',
            'categories'  => [],
            'system_categories' => ['Pessoal'],
            'defaults' => ['tracks_time' => false],
        ],
        'general' => [
            'label'       => 'Geral',
            'description' => 'Tudo junto: tarefas, hábitos, contadores e objetivos.',
            'categories'  => [],
            'system_categories' => ['*'],
            'defaults' => ['tracks_time' => true],
        ],
    ],
];
