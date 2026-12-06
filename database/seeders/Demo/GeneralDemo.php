<?php

namespace Database\Seeders\Demo;

/**
 * Geral: tudo ligado. Um pouco de cada área para ver todas as telas juntas:
 * Kanban, objetivos, contadores, hábitos, energia
 * e seis semanas de histórico em categorias dos quatro quadrantes.
 */
final class GeneralDemo
{
    public function __invoke(DemoBuilder $b): void
    {
        $b->addCategory('Treino', 'Dumbbell', 'physical');
        $b->addCategory('Família', 'Users', 'social');
        $b->addCategory('Lazer', 'Gamepad2', 'recovery');

        $b->counter('water', ['measure' => 'ml', 'step' => 250, 'daily_goal' => 2000], $b->taps(21, 3, 9, 4));
        $b->counter('reading', ['measure' => 'pages', 'step' => 5, 'daily_goal' => 20], $b->taps(21, 0, 5, 1));
        $b->counter('custom', ['label' => 'Passos', 'measure' => 'count', 'unit_label' => 'passos', 'step' => 1000, 'daily_goal' => 8000], $b->taps(14, 3, 10, 2));

        // Kanban
        $b->task('Relatório mensal de vendas', [
            'category' => 'Trabalho', 'minutes' => 90, 'status' => 'in-progress', 'day' => -1, 'due' => 1,
            'elapsed_time' => 35 * 60, 'active_started_at' => now()->subMinutes(15),
        ], [
            ['Exportar dados do mês', 15, 'done' => true],
            ['Montar gráficos', 40],
            ['Escrever conclusões', 30],
        ]);
        $course = $b->task('Curso de TypeScript — módulo 4', ['category' => 'Estudo', 'minutes' => 60, 'status' => 'paused', 'day' => -2, 'due' => 2, 'elapsed_time' => 25 * 60], [
            ['Aula de generics', 20, 'done' => true],
            ['Exercícios', 25],
            ['Mini projeto', 30],
        ]);
        $book = $b->task('Ler "O Hobbit"', ['category' => 'Estudo', 'tracks_time' => false, 'status' => 'in-progress', 'day' => -3, 'due' => 4]);
        $b->task('Ligar para a mãe', ['category' => 'Família', 'minutes' => 20, 'start_time' => '19:30']);
        $legs = $b->task('Treino de pernas', ['category' => 'Treino', 'minutes' => 50, 'start_time' => '18:00'], [
            ['Agachamento', 15],
            ['Leg press', 12],
            ['Panturrilha', 8],
        ]);
        $b->task('Série com a família', ['category' => 'Lazer', 'minutes' => 60, 'start_time' => '21:00']);
        $b->task('Revisar orçamento da casa', ['category' => 'Pessoal', 'minutes' => 30, 'day' => 2]);
        $b->task('Consulta no dentista', ['category' => 'Saúde', 'minutes' => 60, 'day' => 4, 'start_time' => '15:00']);
        $b->task('Enviar declaração do imposto', ['category' => 'Pessoal', 'minutes' => 45, 'day' => -6, 'due' => -2]);
        $b->task('Responder e-mails do fornecedor', ['category' => 'Trabalho', 'minutes' => 20, 'day' => -3, 'due' => -1]);

        // Objetivos
        $b->objective('Terminar o curso de TypeScript', ['category' => 'Estudo', 'target' => 21], [
            $b->done('Curso de TypeScript — módulo 1', 20, ['category' => 'Estudo', 'minutes' => 60, 'difficulty' => 'easy']),
            $b->done('Curso de TypeScript — módulo 2', 13, ['category' => 'Estudo', 'minutes' => 60, 'difficulty' => 'medium']),
            $b->done('Curso de TypeScript — módulo 3', 6, ['category' => 'Estudo', 'minutes' => 60, 'difficulty' => 'medium']),
            $course,
        ]);
        $b->objective('Correr 5 km sem parar', ['category' => 'Treino', 'target' => 45, 'description' => 'Três treinos por semana até a corrida de janeiro.'], [
            $b->done('Corrida 3 km', 10, ['category' => 'Treino', 'minutes' => 25, 'difficulty' => 'hard']),
            $b->done('Corrida 4 km', 3, ['category' => 'Treino', 'minutes' => 30, 'difficulty' => 'hard']),
            $legs,
        ]);
        $b->objective('Ler 12 livros no ano', ['category' => 'Estudo', 'target' => 35], [$book]);

        // Hábitos
        $walkPattern = 'ssmsxsssfss.sssmss.ss';
        $b->habit([
            'title' => 'Caminhar 15 minutos depois do almoço', 'started' => 20,
            'if_then_plan' => 'Se eu terminar de almoçar, então dou uma volta no quarteirão',
            'min_version' => '5 minutos', 'std_version' => '15 minutos', 'full_version' => '30 minutos',
        ], $walkPattern);

        $b->habit([
            'title' => "Beber um copo d'água ao acordar", 'started' => 70,
            'min_version' => 'Um gole', 'std_version' => '1 copo', 'full_version' => '2 copos',
        ], str_repeat('s', 12).'x'.str_repeat('s', 15));
        $b->habit([
            'title' => 'Meditar 5 minutos', 'paused' => true,
            'if_then_plan' => 'Se eu sentar para o café, então respiro por 5 minutos antes',
            'min_version' => '3 respirações', 'std_version' => '5 minutos', 'full_version' => '15 minutos guiados',
        ]);

        $b->energy(14);

        $b->history([
            ['Revisar pull requests', 'Trabalho', 45, 'medium'],
            ['Reunião com cliente', 'Trabalho', 60, 'medium'],
            ['Responder e-mails', 'Trabalho', 30, 'easy'],
            ['Videoaula de inglês', 'Estudo', 40, 'medium'],
            ['Treino de força', 'Treino', 50, 'hard'],
            ['Corrida leve', 'Treino', 30, 'medium'],
            ['Consulta de rotina', 'Saúde', 60, 'easy'],
            ['Pagar contas', 'Pessoal', 20, 'easy'],
            ['Faxina da semana', 'Pessoal', 90, 'hard'],
            ['Almoço com os pais', 'Família', 120, 'very-easy'],
            ['Jogar videogame', 'Lazer', 60, 'very-easy'],
            ['Organizar documentos', 'Outros', 30, 'easy'],
        ], 42, 2, 5);
    }
}
