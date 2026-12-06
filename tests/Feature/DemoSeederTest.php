<?php

namespace Tests\Feature;

use App\Models\Task;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * As pessoas de demonstração respeitam as mesmas regras do app.
 *
 * Regressão: as sementes criavam tarefa com cronômetro "em andamento" sem
 * active_started_at, e o front recomeçava o cronômetro do zero a cada recarga.
 */
class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DemoSeeder::class);
    }

    public function test_cria_as_pessoas_com_tarefas_em_andamento(): void
    {
        $this->assertGreaterThan(0, Task::where('status', 'in-progress')->count());
    }

    public function test_tarefa_com_tempo_em_andamento_sempre_tem_inicio(): void
    {
        $semInicio = Task::where('status', 'in-progress')
            ->where('tracks_time', true)
            ->whereNull('active_started_at')
            ->pluck('title')
            ->all();

        $this->assertSame([], $semInicio, 'Tarefas com tempo em andamento sem active_started_at: '.implode(', ', $semInicio));
    }

    public function test_so_tarefa_em_andamento_tem_inicio_de_cronometro(): void
    {
        $foraDeAndamento = Task::where('status', '!=', 'in-progress')->whereNotNull('active_started_at')->pluck('title')->all();
        $semTempo = Task::where('tracks_time', false)->whereNotNull('active_started_at')->pluck('title')->all();

        $this->assertSame([], $foraDeAndamento, 'Cronômetro ligado fora de "em andamento": '.implode(', ', $foraDeAndamento));
        $this->assertSame([], $semTempo, 'Cronômetro ligado em tarefa sem tempo: '.implode(', ', $semTempo));
    }
}
