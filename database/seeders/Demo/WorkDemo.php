<?php

namespace Database\Seeders\Demo;

/**
 * Trabalho: Kanban cheio (em andamento, pausada, atrasadas, próximas),
 * objetivos com tarefas ligadas e seis semanas de histórico avaliado para a
 * Revisão.
 */
final class WorkDemo
{
    public function __invoke(DemoBuilder $b): void
    {
        $now = now();

        // Em andamento, com cronômetro rodando
        $report = $b->task('Proposta comercial — Grupo Aurora', [
            'category' => 'Projetos', 'minutes' => 120, 'status' => 'in-progress', 'day' => -1, 'due' => 1,
            'elapsed_time' => 50 * 60, 'active_started_at' => $now->copy()->subMinutes(20),
        ], [
            ['Levantar escopo com o time', 30, 'done' => true, 'done_criteria' => 'Lista de entregas fechada'],
            ['Montar cronograma e preço', 45, 'done' => true],
            ['Escrever a proposta', 30],
            ['Revisar com o gerente', 15],
        ]);
        $b->task('Migrar relatórios para o novo BI', [
            'category' => 'Projetos', 'minutes' => 90, 'status' => 'paused', 'day' => -2, 'due' => 3,
            'elapsed_time' => 35 * 60,
        ], [
            ['Mapear relatórios em uso', 20, 'done' => true],
            ['Recriar os painéis de vendas', 40],
            ['Validar números com o financeiro', 30],
        ]);

        // Atrasadas
        $b->task('Enviar nota de despesas de outubro', ['category' => 'Administrativo', 'minutes' => 20, 'day' => -5, 'due' => -2]);
        $b->task('Responder o jurídico sobre o contrato', ['category' => 'Trabalho', 'minutes' => 30, 'day' => -3, 'due' => -1]);

        // Hoje e próximos dias
        $b->task('Daily do time', ['category' => 'Reuniões', 'minutes' => 15, 'start_time' => '09:30', 'is_periodic' => true, 'periodic_value' => 1, 'periodic_unit' => 'days']);
        $b->task('1:1 com a Júlia', ['category' => 'Reuniões', 'minutes' => 30, 'start_time' => '14:00']);
        $b->task('Atualizar o quadro de metas do trimestre', ['category' => 'Administrativo', 'minutes' => 25]);
        $kickoff = $b->task('Kickoff do portal do cliente', ['category' => 'Reuniões', 'minutes' => 60, 'day' => 1, 'start_time' => '10:00']);
        $specs = $b->task('Especificar telas do portal', ['category' => 'Projetos', 'minutes' => 120, 'day' => 2, 'due' => 4]);
        $b->task('Planejamento da sprint', ['category' => 'Reuniões', 'minutes' => 60, 'day' => 3, 'start_time' => '10:00']);
        $b->task('Fechar horas do mês', ['category' => 'Administrativo', 'minutes' => 15, 'day' => 5]);

        // Objetivos
        $portalDone = [
            $b->done('Levantar requisitos do portal', 9, ['category' => 'Projetos', 'minutes' => 90, 'difficulty' => 'medium']),
            $b->done('Aprovar orçamento do portal', 6, ['category' => 'Reuniões', 'minutes' => 45, 'difficulty' => 'easy', 'comments' => 'Aprovado com corte de 10% no escopo.']),
        ];
        $b->objective('Lançar o portal do cliente', ['category' => 'Projetos', 'target' => 40, 'description' => 'Primeira versão com login, pedidos e segunda via.'], [...$portalDone, $kickoff, $specs]);
        $b->objective('Fechar a carteira do trimestre', ['category' => 'Trabalho', 'target' => 25], [
            $report,
            $b->done('Renovação — Cliente Norte', 12, ['category' => 'Trabalho', 'minutes' => 60, 'difficulty' => 'hard']),
            $b->done('Renovação — Cliente Sul', 4, ['category' => 'Trabalho', 'minutes' => 60, 'difficulty' => 'medium']),
        ]);
        $b->objective('Organizar a documentação da equipe', ['category' => 'Administrativo', 'status' => 'achieved'], [
            $b->done('Padronizar modelos de ata', 30, ['category' => 'Administrativo', 'minutes' => 40, 'difficulty' => 'easy']),
            $b->done('Publicar guia de onboarding', 26, ['category' => 'Administrativo', 'minutes' => 90, 'difficulty' => 'medium']),
        ]);

        $b->history([
            ['Revisar pull requests', 'Projetos', 45, 'medium'],
            ['Corrigir bug do checkout', 'Projetos', 90, 'hard'],
            ['Escrever testes do módulo de pedidos', 'Projetos', 60, 'medium'],
            ['Daily do time', 'Reuniões', 15, 'very-easy'],
            ['Reunião com cliente', 'Reuniões', 60, 'medium', 'comments' => 'Cliente pediu relatório semanal.'],
            ['Alinhamento com design', 'Reuniões', 30, 'easy'],
            ['Responder e-mails', 'Administrativo', 30, 'easy'],
            ['Lançar notas fiscais', 'Administrativo', 25, 'easy'],
            ['Preparar apresentação para a diretoria', 'Trabalho', 120, 'very-hard'],
            ['Análise de indicadores de vendas', 'Trabalho', 75, 'hard'],
        ], 42, 2, 5);
    }
}
