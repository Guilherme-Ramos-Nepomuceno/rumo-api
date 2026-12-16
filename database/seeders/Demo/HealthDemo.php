<?php

namespace Database\Seeders\Demo;

/**
 * Saúde: treinos com etapas, água no Início, um hábito ativo e um pausado,
 * a energia do dia e quatro semanas de histórico (parte sem nota).
 */
final class HealthDemo
{
    public function __invoke(DemoBuilder $b): void
    {
        $b->counter('water', ['measure' => 'ml', 'step' => 250, 'daily_goal' => 2000], $b->taps(21, 4, 9, 3));

        $b->task('Treino A — peito e tríceps', ['category' => 'Treino', 'minutes' => 55, 'start_time' => '18:30'], [
            ['Supino reto', 12],
            ['Supino inclinado com halteres', 10],
            ['Tríceps na polia', 8],
            ['Prancha', 5],
        ]);
        $b->task('Preparar marmitas da semana', ['category' => 'Alimentação', 'tracks_time' => false, 'status' => 'in-progress']);
        $b->task('Desligar as telas às 22h30', ['category' => 'Sono', 'tracks_time' => false, 'start_time' => '22:30', 'is_periodic' => true, 'periodic_value' => 1, 'periodic_unit' => 'days']);
        $b->task('Treino B — costas e bíceps', ['category' => 'Treino', 'minutes' => 55, 'day' => 1, 'start_time' => '18:30'], [
            ['Puxada alta', 12],
            ['Remada curvada', 10],
            ['Rosca direta', 8],
        ]);
        $b->task('Exame de sangue em jejum', ['category' => 'Saúde', 'minutes' => 40, 'day' => 3, 'start_time' => '07:30']);
        $b->task('Marcar consulta com a nutricionista', ['category' => 'Saúde', 'minutes' => 10, 'day' => -4, 'due' => -2]);

        $stretchPattern = 'sss.smsfsxsssmssssfs.';
        $b->habit([
            'title' => 'Alongar 5 minutos ao acordar', 'started' => 20,
            'if_then_plan' => 'Se eu sair da cama, então estendo o tapete e alongo',
            'min_version' => '1 alongamento', 'std_version' => '5 minutos', 'full_version' => '15 minutos de mobilidade',
            'environment_cue' => 'Tapete aberto ao lado da cama',
        ], $stretchPattern);

        $b->habit([
            'title' => 'Dormir 7 horas', 'paused' => true,
            'if_then_plan' => 'Se der 22h30, então desligo a TV e deixo o celular na sala',
            'min_version' => 'Deitar até 23h30', 'std_version' => 'Deitar até 23h', 'full_version' => 'Deitar às 22h30',
            'tracks_time' => false,
        ]);

        $b->energy(21);

        $b->history([
            ['Treino A — peito e tríceps', 'Treino', 55, 'hard'],
            ['Treino B — costas e bíceps', 'Treino', 55, 'hard'],
            ['Corrida leve 5 km', 'Treino', 35, 'medium'],
            ['Caminhada no parque', 'Treino', 40, 'easy'],
            ['Preparar o almoço', 'Alimentação', 40, 'easy'],
            ['Feira da semana', 'Alimentação', 50, 'easy'],
            ['Desligar as telas às 22h30', 'Sono', 0, 'medium', 'tracks_time' => false],
        ], 28, 1, 3);
    }
}
