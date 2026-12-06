<?php

namespace App\Tasks;

/**
 * Templates de decomposição por categoria. Usados quando não há LLM disponível.
 * Tempos em minutos: otimista, provável e pessimista.
 */
final class BreakdownTemplates
{
    private const GENERIC = [
        ['title' => 'Separar o material necessário', 'done_criteria' => 'Tudo o que a tarefa precisa está à mão', 'minutes_optimistic' => 3, 'minutes_likely' => 5, 'minutes_pessimistic' => 10],
        ['title' => 'Fazer a primeira parte', 'done_criteria' => 'A parte inicial está concluída e revisada', 'minutes_optimistic' => 10, 'minutes_likely' => 15, 'minutes_pessimistic' => 25],
        ['title' => 'Fechar e registrar o resultado', 'done_criteria' => 'O resultado está salvo ou entregue', 'minutes_optimistic' => 3, 'minutes_likely' => 5, 'minutes_pessimistic' => 10],
    ];

    private const BY_CATEGORY = [
        'Treino' => [
            ['title' => 'Aquecer por 5 minutos', 'done_criteria' => 'Aquecimento feito sem pular etapas', 'minutes_optimistic' => 4, 'minutes_likely' => 5, 'minutes_pessimistic' => 8],
            ['title' => 'Fazer a primeira série', 'done_criteria' => 'Primeira série concluída com a carga planejada', 'minutes_optimistic' => 5, 'minutes_likely' => 8, 'minutes_pessimistic' => 12],
            ['title' => 'Fazer a segunda série', 'done_criteria' => 'Segunda série concluída', 'minutes_optimistic' => 5, 'minutes_likely' => 8, 'minutes_pessimistic' => 12],
            ['title' => 'Alongar e registrar', 'done_criteria' => 'Alongamento feito e treino anotado', 'minutes_optimistic' => 3, 'minutes_likely' => 5, 'minutes_pessimistic' => 8],
        ],
        'Estudo' => [
            ['title' => 'Ler o trecho de hoje', 'done_criteria' => 'Trecho lido até o fim, sem pular páginas', 'minutes_optimistic' => 10, 'minutes_likely' => 15, 'minutes_pessimistic' => 25],
            ['title' => 'Resumir em três frases', 'done_criteria' => 'Três frases escritas, sem olhar o texto', 'minutes_optimistic' => 5, 'minutes_likely' => 8, 'minutes_pessimistic' => 12],
            ['title' => 'Fazer dois exercícios', 'done_criteria' => 'Dois exercícios resolvidos e conferidos', 'minutes_optimistic' => 10, 'minutes_likely' => 15, 'minutes_pessimistic' => 25],
        ],
        'Casa' => [
            ['title' => 'Juntar o que precisa ser guardado', 'done_criteria' => 'Uma superfície ou cômodo com as coisas no lugar', 'minutes_optimistic' => 5, 'minutes_likely' => 8, 'minutes_pessimistic' => 12],
            ['title' => 'Limpar a superfície escolhida', 'done_criteria' => 'Superfície limpa e seca', 'minutes_optimistic' => 8, 'minutes_likely' => 12, 'minutes_pessimistic' => 20],
            ['title' => 'Guardar os materiais', 'done_criteria' => 'Materiais de limpeza guardados', 'minutes_optimistic' => 2, 'minutes_likely' => 3, 'minutes_pessimistic' => 5],
        ],
    ];

    /** @return array<int, array<string, mixed>> */
    public static function for(?string $categoryLabel): array
    {
        return self::BY_CATEGORY[$categoryLabel] ?? self::GENERIC;
    }
}
