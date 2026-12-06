<?php

namespace Database\Seeders\Demo;

/**
 * Hábitos de construir: ativos (marcar, quantidade e tempo) e pausados, e a
 * energia do dia.
 */
final class BuildHabitsDemo
{
    public function __invoke(DemoBuilder $b): void
    {
        $walkPattern = 'sssmsxssfsss.ssmsssfsss.';
        $b->habit([
            'title' => 'Caminhar depois do almoço', 'started' => 24,
            'if_then_plan' => 'Se eu terminar de almoçar, então dou uma volta no quarteirão',
            'min_version' => '5 minutos', 'std_version' => '15 minutos', 'full_version' => '30 minutos',
            'environment_cue' => 'Tênis embaixo da mesa',
        ], $walkPattern);

        $readPattern = 'sm.ssfsxss.s';
        $b->habit([
            'title' => 'Ler antes de dormir', 'started' => 11,
            'if_then_plan' => 'Se eu deitar, então leio antes de pegar o celular',
            'min_version' => '2 páginas', 'std_version' => '10 páginas', 'full_version' => '1 capítulo',
            'tracks_time' => false, 'quantity_unit' => 'páginas',
        ], $readPattern);

        $b->habit([
            'title' => "Beber um copo d'água ao acordar", 'started' => 80,
            'min_version' => 'Um gole', 'std_version' => '1 copo', 'full_version' => '2 copos',
            'environment_cue' => 'Garrafa na mesa de cabeceira',
        ], str_repeat('s', 18).'x'.str_repeat('s', 9));
        $b->habit([
            'title' => 'Meditar 5 minutos', 'paused' => true,
            'if_then_plan' => "Se eu beber o copo d'água, então sento e respiro por 5 minutos",
            'min_version' => '3 respirações', 'std_version' => '5 minutos', 'full_version' => '15 minutos guiados',
        ]);
        $b->habit([
            'title' => 'Arrumar a mesa no fim do dia', 'paused' => true,
        ]);

        $b->energy(14);
    }
}
