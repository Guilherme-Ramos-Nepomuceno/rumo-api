<?php

namespace Database\Seeders\Demo;

/**
 * Estudo: matérias no Kanban, leitura medida em páginas no contador,
 * flashcards como hábito e cinco semanas de histórico para a Revisão.
 */
final class StudyDemo
{
    public function __invoke(DemoBuilder $b): void
    {
        $b->addCategory('Inglês', 'Languages', 'mental');
        $b->addCategory('Cálculo', 'Calculator', 'mental');

        $b->counter('reading', ['measure' => 'pages', 'step' => 5, 'daily_goal' => 20], $b->taps(28, 0, 6, 2));

        $b->task('Lista 4 — integrais por partes', ['category' => 'Cálculo', 'minutes' => 90, 'status' => 'in-progress', 'day' => -1, 'due' => 2, 'elapsed_time' => 40 * 60], [
            ['Exercícios 1 a 5', 30, 'done' => true],
            ['Exercícios 6 a 10', 30],
            ['Conferir gabarito e anotar dúvidas', 20, 'done_criteria' => 'Dúvidas no caderno para a monitoria'],
        ]);
        $b->task('Ler "Sapiens" — capítulos 3 e 4', ['category' => 'Estudo', 'tracks_time' => false, 'status' => 'in-progress', 'day' => -3, 'due' => 4]);
        $b->task('Resumo de História — Revolução Industrial', ['category' => 'Estudo', 'minutes' => 60, 'day' => -4, 'due' => -1]);
        $b->task('Aula de conversação', ['category' => 'Inglês', 'minutes' => 50, 'start_time' => '19:00']);
        $b->task('Simulado de Cálculo', ['category' => 'Cálculo', 'minutes' => 120, 'day' => 2, 'start_time' => '09:00']);
        $b->task('Entregar redação em inglês', ['category' => 'Inglês', 'minutes' => 45, 'day' => 1, 'due' => 3]);

        $cardsPattern = 'ssxssfs.ssmsssxsss';
        $b->habit([
            'title' => 'Revisar flashcards de inglês', 'started' => 18,
            'if_then_plan' => 'Se eu entrar no ônibus, então abro os flashcards',
            'min_version' => '5 cartões', 'std_version' => '20 cartões', 'full_version' => '50 cartões',
            'tracks_time' => false, 'quantity_unit' => 'cartões',
        ], $cardsPattern);

        $b->history([
            ['Lista de exercícios de Cálculo', 'Cálculo', 90, 'hard'],
            ['Videoaula de Cálculo', 'Cálculo', 45, 'medium'],
            ['Aula de conversação', 'Inglês', 50, 'easy'],
            ['Listening com podcast', 'Inglês', 30, 'easy'],
            ['Ler capítulo do livro', 'Estudo', 0, 'easy', 'tracks_time' => false],
            ['Resumo de aula', 'Estudo', 40, 'medium'],
            ['Revisão para a prova', 'Estudo', 120, 'very-hard'],
        ], 35, 1, 4);
    }
}
