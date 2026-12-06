<?php

namespace App\Streak;

use App\FocusAreas\FocusAreaCatalog;
use App\Models\User;

/**
 * Dias que contam na sequência do Início (PRD-002, seção 5). Um dia escolhido
 * vale quando tem ao menos uma conclusão; os outros não quebram a sequência.
 * A conta é feita no front (lib/streak.ts); aqui só a escolha e o padrão.
 */
final class StreakDays
{
    public const OPTIONS = ['weekdays', 'mon_sat', 'all'];

    /** A escolha da pessoa ou, sem escolha, o padrão das áreas de foco. */
    public static function of(User $user): string
    {
        if (in_array($user->streak_days, self::OPTIONS, true)) {
            return $user->streak_days;
        }

        // Só Trabalho: a rotina é de segunda a sexta. Os demais, todos os dias.
        return FocusAreaCatalog::areasOf($user) === ['work'] ? 'weekdays' : 'all';
    }
}
