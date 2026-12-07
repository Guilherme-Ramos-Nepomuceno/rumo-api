<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Projeto no lugar de Objetivo (ADR-025): uma tarefa, um projeto, e o resumo calculado. */
class ProjectTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eu = User::factory()->create();
    }

    public function test_cria_edita_e_troca_o_status_do_projeto(): void
    {
        $id = $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/projects', ['title' => 'Reforma da cozinha', 'target_date' => '2027-01-15'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.target_date', '2027-01-15')
            ->assertJsonPath('data.work_total', 0)
            ->json('data.id');

        $this->actingAsJwt($this->eu)->putJson("/api/v1/projects/{$id}", ['status' => 'completed'])
            ->assertOk()->assertJsonPath('data.status', 'completed');
        $this->actingAsJwt($this->eu)->putJson("/api/v1/projects/{$id}", ['status' => 'archived'])
            ->assertOk()->assertJsonPath('data.status', 'archived');
    }

    public function test_status_antigos_de_objetivo_sao_recusados(): void
    {
        $projeto = Project::factory()->for($this->eu)->create();

        foreach (['achieved', 'abandoned'] as $antigo) {
            $this->actingAsJwt($this->eu)->putJson("/api/v1/projects/{$projeto->id}", ['status' => $antigo])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('status');
        }
    }

    public function test_tarefa_entra_troca_e_sai_do_projeto_pelo_project_id(): void
    {
        $obra = Project::factory()->for($this->eu)->create();
        $cliente = Project::factory()->for($this->eu)->create();

        $id = $this->actingAsJwt($this->eu)->postJson('/api/v1/tasks', [
            'title' => 'Orçar a bancada',
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-11',
            'project_id' => $obra->id,
        ])->assertCreated()->assertJsonPath('data.project_id', $obra->id)->json('data.id');

        // Um projeto só: trocar tira do anterior
        $this->actingAsJwt($this->eu)->putJson("/api/v1/tasks/{$id}", ['project_id' => $cliente->id])
            ->assertOk()->assertJsonPath('data.project_id', $cliente->id);
        $this->assertSame(0, $obra->tasks()->count());

        // Edição sem a chave mantém o projeto
        $this->actingAsJwt($this->eu)->putJson("/api/v1/tasks/{$id}", ['title' => 'Orçar a bancada de granito'])
            ->assertOk()->assertJsonPath('data.project_id', $cliente->id);

        // null tira do projeto
        $this->actingAsJwt($this->eu)->putJson("/api/v1/tasks/{$id}", ['project_id' => null])
            ->assertOk()->assertJsonPath('data.project_id', null);
    }

    public function test_detalhe_traz_todas_as_tarefas_com_etapas_e_o_progresso_por_trabalho_feito(): void
    {
        $projeto = Project::factory()->for($this->eu)->create();
        // Sem etapas, concluída: 1 de 1
        Task::factory()->for($this->eu)->create(['project_id' => $projeto->id, 'status' => 'completed', 'completed_at' => now(), 'elapsed_time' => 600]);
        // Com 3 etapas, uma feita: 1 de 3
        $comEtapas = Task::factory()->for($this->eu)->create(['project_id' => $projeto->id, 'status' => 'pending', 'elapsed_time' => 300]);
        $comEtapas->subtasks()->create(['title' => 'Medir', 'estimated_time' => 600, 'order' => 0, 'completed' => true, 'difficulty' => 'hard']);
        $comEtapas->subtasks()->create(['title' => 'Cortar', 'estimated_time' => 600, 'order' => 1]);
        $comEtapas->subtasks()->create(['title' => 'Instalar', 'estimated_time' => 600, 'order' => 2]);
        // Fora do projeto: não conta
        Task::factory()->for($this->eu)->create(['status' => 'completed']);

        $response = $this->actingAsJwt($this->eu)->getJson("/api/v1/projects/{$projeto->id}")
            ->assertOk()
            ->assertJsonPath('data.task_count', 2)
            ->assertJsonPath('data.completed_task_count', 1)
            ->assertJsonPath('data.work_total', 4)
            ->assertJsonPath('data.work_done', 2)
            ->assertJsonPath('data.elapsed_time', 900)
            ->assertJsonCount(2, 'data.tasks');
        $etapas = collect($response->json('data.tasks'))->firstWhere('id', $comEtapas->id)['subtasks'];
        $this->assertSame(['hard', null, null], array_column($etapas, 'difficulty'));
    }

    public function test_tarefa_concluida_conta_todas_as_etapas_como_feitas(): void
    {
        $projeto = Project::factory()->for($this->eu)->create();
        $tarefa = Task::factory()->for($this->eu)->create(['project_id' => $projeto->id, 'status' => 'completed', 'completed_at' => now()]);
        $tarefa->subtasks()->create(['title' => 'Feita', 'estimated_time' => 60, 'order' => 0, 'completed' => true]);
        $tarefa->subtasks()->create(['title' => 'Pulada', 'estimated_time' => 60, 'order' => 1, 'skipped' => true]);

        $this->actingAsJwt($this->eu)->getJson('/api/v1/projects')
            ->assertOk()
            ->assertJsonPath('data.0.work_total', 2)
            ->assertJsonPath('data.0.work_done', 2)
            ->assertJsonMissingPath('data.0.tasks');
    }

    public function test_excluir_o_projeto_mantem_as_tarefas_sem_projeto(): void
    {
        $projeto = Project::factory()->for($this->eu)->create();
        $tarefa = Task::factory()->for($this->eu)->create(['project_id' => $projeto->id]);

        $this->actingAsJwt($this->eu)->deleteJson("/api/v1/projects/{$projeto->id}")->assertNoContent();

        $this->assertModelMissing($projeto);
        $this->assertNull($tarefa->fresh()->project_id);
    }

    public function test_proxima_ocorrencia_da_tarefa_periodica_fica_no_mesmo_projeto(): void
    {
        $projeto = Project::factory()->for($this->eu)->create();
        $tarefa = Task::factory()->for($this->eu)->create([
            'project_id' => $projeto->id,
            'status' => 'pending',
            'is_periodic' => true,
            'periodic_value' => 1,
            'periodic_unit' => 'weeks',
        ]);

        $this->actingAsJwt($this->eu)->putJson("/api/v1/tasks/{$tarefa->id}", ['status' => 'completed'])->assertOk();

        $this->assertSame(2, $projeto->tasks()->count());
    }
}
