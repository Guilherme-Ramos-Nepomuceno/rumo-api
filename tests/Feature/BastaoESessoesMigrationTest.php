<?php

namespace Tests\Feature;

use App\Models\Baton;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkSession;
use App\Work\WorkTime;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A migração do bastão e das sessões (ADR-027): o tempo que já existia vira sessões, e o total não muda. */
class BastaoESessoesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_07_200000_bastao_e_sessoes.php');
    }

    private function task(User $user, array $attributes): string
    {
        $id = (string) Str::uuid();
        DB::table('tasks')->insert(array_merge([
            'id' => $id,
            'user_id' => $user->id,
            'title' => 'T',
            'status' => 'paused',
            'start_date' => now(),
            'end_date' => now(),
            'estimated_time' => 0,
            'elapsed_time' => 0,
            'tracks_time' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));

        return $id;
    }

    public function test_o_tempo_antigo_vira_sessoes_de_quem_criou(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'UTC'));
        $migration = $this->migration();
        $migration->down();
        $this->assertFalse(Schema::hasTable('work_sessions'));

        $ana = User::factory()->create();
        $pausada = $this->task($ana, ['elapsed_time' => 600]);
        $emAndamento = $this->task($ana, ['status' => 'in-progress', 'elapsed_time' => 120, 'active_started_at' => now()->subMinutes(10)]);
        $semTempo = $this->task($ana, []);

        // Sem etapas aqui: no SQLite dos testes, pôr a chave estrangeira em
        // tasks recria a tabela e apaga as etapas em cascata (no Postgres a
        // coluna só é acrescentada). A conversão das etapas é a mesma de
        // WorkTime::adoptLegacy, testada em StepElapsedTimeTest.
        $migration->up();

        $this->assertSame(600, WorkSession::where('task_id', $pausada)->sole()->seconds());
        $this->assertSame(2, WorkSession::where('task_id', $emAndamento)->count());
        $this->assertSame($ana->id, Baton::where('task_id', $emAndamento)->sole()->user_id);
        $this->assertSame(0, WorkSession::where('task_id', $semTempo)->count());
        $this->assertSame($ana->id, WorkSession::first()->user_id);

        // O resumo calculado das sessões é o mesmo de antes
        foreach ([$pausada => 600, $emAndamento => 120] as $id => $elapsed) {
            $task = Task::findOrFail($id);
            WorkTime::sync($task);
            $this->assertSame($elapsed, $task->fresh()->elapsed_time);
        }
        $this->assertTrue(Task::findOrFail($emAndamento)->active_started_at->equalTo(now()->subMinutes(10)));

        Carbon::setTestNow();
    }
}
