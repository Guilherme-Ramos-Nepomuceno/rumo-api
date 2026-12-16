<?php

namespace Tests\Feature;

use App\Models\Counter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ADR-013: contas que escolheram a área antes dos contadores ganham os que faltam. */
class CounterBackfillTest extends TestCase
{
    use RefreshDatabase;

    private function backfill(): void
    {
        (require database_path('migrations/2026_11_26_130000_backfill_counters_for_focus_areas.php'))->up();
    }

    public function test_cria_os_contadores_das_areas_sem_meta_e_sem_duplicar(): void
    {
        $saude = User::factory()->create(['focus_areas' => ['work', 'health']]);
        $ambas = User::factory()->create(['focus_areas' => ['study', 'health']]);
        Counter::create(['user_id' => $ambas->id, 'kind' => 'water', 'label' => 'Água', 'daily_goal' => 2000, 'measure' => 'ml', 'step' => 250, 'position' => 1]);
        $geral = User::factory()->create(['focus_areas' => null]);

        $this->backfill();
        $this->backfill(); // rodar de novo não duplica

        $agua = Counter::where('user_id', $saude->id)->sole();
        $this->assertSame(['water', 'Água', true, null], [$agua->kind, $agua->label, $agua->enabled, $agua->daily_goal]);
        $this->assertSame(['reading', 'water'], Counter::where('user_id', $ambas->id)->orderBy('kind')->pluck('kind')->all());
        $this->assertSame(2000, Counter::where('user_id', $ambas->id)->where('kind', 'water')->value('daily_goal'));
        $this->assertSame(0, Counter::where('user_id', $geral->id)->count());
    }
}
