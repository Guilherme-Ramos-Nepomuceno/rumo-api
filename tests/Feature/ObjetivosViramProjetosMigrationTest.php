<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A migração que leva os objetivos para projetos (ADR-025): volta ao esquema
 * de objetivos com o down(), grava dados no formato antigo e roda o up().
 */
class ObjetivosViramProjetosMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_07_130000_objetivos_viram_projetos.php');
    }

    private function objective(User $user, string $title, string $status, string $createdAt): string
    {
        $id = (string) Str::uuid();
        DB::table('objectives')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'title' => $title,
            'status' => $status,
            'target_date' => '2027-01-15 00:00:00',
            'progress' => 0,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        return $id;
    }

    public function test_objetivos_viram_projetos_e_a_tarefa_fica_no_objetivo_mais_recente(): void
    {
        $migration = $this->migration();
        $migration->down();
        $this->assertTrue(Schema::hasTable('objectives'));
        $this->assertFalse(Schema::hasColumn('tasks', 'project_id'));

        $user = User::factory()->create();
        $antigo = $this->objective($user, 'Curso', 'achieved', '2026-01-01 10:00:00');
        $novo = $this->objective($user, 'Portal', 'abandoned', '2026-06-01 10:00:00');
        $ativo = $this->objective($user, 'Casa', 'active', '2026-03-01 10:00:00');
        $emDois = Task::factory()->for($user)->create();
        $soUm = Task::factory()->for($user)->create();
        $semObjetivo = Task::factory()->for($user)->create();
        DB::table('objective_task')->insert([
            ['objective_id' => $antigo, 'task_id' => $emDois->id],
            ['objective_id' => $novo, 'task_id' => $emDois->id],
            ['objective_id' => $ativo, 'task_id' => $soUm->id],
        ]);

        Log::spy();
        $migration->up();

        $this->assertFalse(Schema::hasTable('objectives'));
        $this->assertFalse(Schema::hasTable('objective_task'));
        $this->assertSame(
            ['Casa' => 'active', 'Curso' => 'completed', 'Portal' => 'archived'],
            DB::table('projects')->orderBy('title')->pluck('status', 'title')->all(),
        );
        $this->assertSame('2027-01-15', substr((string) DB::table('projects')->where('id', $ativo)->value('target_date'), 0, 10));
        $this->assertSame($novo, $emDois->fresh()->project_id);
        $this->assertSame($ativo, $soUm->fresh()->project_id);
        $this->assertNull($semObjetivo->fresh()->project_id);

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['tarefas'] === [
                ['tarefa' => $emDois->id, 'ficou_em' => $novo, 'saiu_de' => [$antigo]],
            ],
        );
    }
}
