<?php

namespace App\FocusAreas;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Regras do catálogo de áreas de foco (ADR-009). O catálogo é config/focus_areas.php.
 * Desde o PRD-004 (fase 6), a área é só o pacote inicial: não esconde telas.
 */
final class FocusAreaCatalog
{
    public const GENERAL = 'general';

    /** @return array<string, array> */
    public static function areas(): array
    {
        return config('focus_areas.areas');
    }

    /** @return array<int, string> */
    public static function keys(): array
    {
        return array_keys(self::areas());
    }

    /** Áreas da pessoa, na ordem; sem nenhuma, vale Geral. @return array<int, string> */
    public static function areasOf(User $user): array
    {
        $areas = array_values(array_filter((array) ($user->focus_areas ?? []), fn ($a) => isset(self::areas()[$a])));

        return $areas === [] ? [self::GENERAL] : $areas;
    }

    /**
     * Categorias do sistema que as áreas mostram, ou null quando todas aparecem (Geral).
     *
     * @param  array<int, string>  $areas
     * @return array<int, string>|null
     */
    public static function systemCategoryLabels(array $areas): ?array
    {
        $labels = [];
        foreach ($areas as $area) {
            $listed = self::areas()[$area]['system_categories'] ?? [];
            if (in_array('*', $listed, true)) {
                return null;
            }
            $labels = array_merge($labels, $listed);
        }

        return array_values(array_unique($labels));
    }

    /**
     * Categorias a criar ao adicionar áreas: as das áreas novas cujo nome ainda não
     * existe (sem acento nem maiúsculas), tirando as que a pessoa desmarcou.
     *
     * @param  array<int, string>  $newAreas
     * @param  array<int, string>  $existingLabels
     * @param  array<int, string>  $skip
     * @return array<int, array{label: string, icon: string, quadrant: string}>
     */
    public static function categoriesToCreate(array $newAreas, array $existingLabels, array $skip = []): array
    {
        $taken = array_flip(array_map([self::class, 'normalize'], array_merge($existingLabels, $skip)));
        $out = [];
        foreach ($newAreas as $area) {
            foreach (self::areas()[$area]['categories'] ?? [] as $category) {
                $key = self::normalize($category['label']);
                if (!isset($taken[$key])) {
                    $out[] = $category;
                    $taken[$key] = true;
                }
            }
        }

        return $out;
    }

    public static function normalize(string $label): string
    {
        return trim(preg_replace('/\s+/', ' ', Str::lower(Str::ascii($label))));
    }

    /** Contadores prontos que as áreas põem no Início, sem repetir (ADR-013). @param array<int, string> $areas */
    public static function counterKinds(array $areas): array
    {
        $kinds = [];
        foreach ($areas as $area) {
            $kinds = array_merge($kinds, self::areas()[$area]['counters'] ?? []);
        }

        return array_values(array_unique($kinds));
    }

    /** O catálogo como o front lê: só o que a tela precisa. */
    public static function publicCatalog(): array
    {
        return collect(self::areas())->map(fn ($a, $key) => [
            'key'         => $key,
            'label'       => $a['label'],
            'description' => $a['description'],
            'categories'  => array_map(fn ($c) => $c['label'], $a['categories']),
            'counters'    => array_map(fn ($k) => config("focus_areas.counters.{$k}.label"), $a['counters'] ?? []),
            'defaults'    => $a['defaults'],
        ])->values()->all();
    }
}
