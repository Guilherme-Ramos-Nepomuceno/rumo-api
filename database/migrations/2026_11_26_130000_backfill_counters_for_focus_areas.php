<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// ADR-013: quem escolheu Saúde ou Estudo antes dos contadores não ganhou o
// contador da área (ele só nasce ao escolher). Cria os que faltam, sem meta,
// para o Início mostrar o que fazem e "Configurar". As categorias Água e
// Leitura dessas contas ficam como estão: nada é apagado.
return new class extends Migration
{
    // Fixo aqui (e não lido do config) para a migração não mudar se o catálogo mudar
    private const COUNTERS_BY_AREA = [
        'health' => ['kind' => 'water', 'label' => 'Água'],
        'study'  => ['kind' => 'reading', 'label' => 'Leitura'],
    ];

    public function up(): void
    {
        DB::table('users')->whereNotNull('focus_areas')->orderBy('id')->each(function ($user) {
            $areas = json_decode($user->focus_areas, true) ?: [];
            $have = DB::table('counters')->where('user_id', $user->id)->pluck('kind')->all();
            $position = (int) DB::table('counters')->where('user_id', $user->id)->max('position');

            foreach ($areas as $area) {
                $preset = self::COUNTERS_BY_AREA[$area] ?? null;
                if (!$preset || in_array($preset['kind'], $have, true)) {
                    continue;
                }
                DB::table('counters')->insert([
                    'id'         => (string) Str::uuid7(),
                    'user_id'    => $user->id,
                    'kind'       => $preset['kind'],
                    'label'      => $preset['label'],
                    'enabled'    => true,
                    'position'   => ++$position,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $have[] = $preset['kind'];
            }
        });
    }

    // Os contadores criados aqui podem já ter registros; voltar não os apaga
    public function down(): void {}
};
