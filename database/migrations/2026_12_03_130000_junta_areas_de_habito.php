<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PRD-004, fase 6: "Criar hábitos" e "Largar um hábito" viram a área "Hábitos".
 * Fica na posição da primeira das duas (a principal continua a principal) e não
 * se repete quando a pessoa tinha as duas.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereNotNull('focus_areas')->orderBy('id')->each(function ($user) {
            $areas = json_decode($user->focus_areas, true);
            if (! is_array($areas)) {
                return;
            }
            $next = [];
            foreach ($areas as $area) {
                $area = in_array($area, ['build_habits', 'quit_habit'], true) ? 'habits' : $area;
                if (! in_array($area, $next, true)) {
                    $next[] = $area;
                }
            }
            if ($next !== $areas) {
                DB::table('users')->where('id', $user->id)->update(['focus_areas' => json_encode($next)]);
            }
        });
    }

    public function down(): void
    {
        // Não dá para saber se era criar ou largar: volta como "Criar hábitos"
        DB::table('users')->whereNotNull('focus_areas')->orderBy('id')->each(function ($user) {
            $areas = json_decode($user->focus_areas, true);
            if (is_array($areas) && in_array('habits', $areas, true)) {
                $areas = array_map(fn ($a) => $a === 'habits' ? 'build_habits' : $a, $areas);
                DB::table('users')->where('id', $user->id)->update(['focus_areas' => json_encode($areas)]);
            }
        });
    }
};
