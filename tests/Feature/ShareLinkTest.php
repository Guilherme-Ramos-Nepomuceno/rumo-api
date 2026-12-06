<?php

namespace Tests\Feature;

use App\Models\Habit;
use App\Models\ShareLink;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Link público de compartilhamento (ADR-012, PRD-001 fase 6). */
class ShareLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eu = User::factory()->create();
    }

    private function tarefa(array $overrides = []): Task
    {
        $task = Task::factory()->create(array_merge([
            'user_id' => $this->eu->id,
            'category_id' => null,
            'title' => 'Relatório do trimestre',
            'description' => 'Fechar os números',
            'status' => 'completed',
            'start_date' => now(),
            'completed_at' => now(),
            'elapsed_time' => 3600,
            'actual_difficulty' => 'hard',
            'actual_satisfaction' => 4,
            'recipient_email' => 'chefe@exemplo.com',
            'comments' => 'Faltou o número de vendas',
        ], $overrides));
        Subtask::create(['task_id' => $task->id, 'title' => 'Planilha', 'estimated_time' => 300, 'order' => 0, 'completed' => true, 'difficulty' => 'easy']);

        return $task;
    }

    private function criar(array $body): TestResponse
    {
        return $this->actingAsJwt($this->eu)->postJson('/api/v1/share-links', $body);
    }

    public function test_cria_o_link_e_a_pagina_publica_mostra_a_tarefa_sem_os_extras_nao_marcados(): void
    {
        $task = $this->tarefa();

        $token = $this->criar(['kind' => 'task', 'target_id' => $task->id, 'includes' => []])
            ->assertCreated()
            ->assertJsonPath('link.kind', 'task')
            ->assertJsonPath('link.expires_at', null)
            ->json('link.token');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);

        $this->getJson("/api/v1/public/shares/{$token}")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('kind', 'task')
            ->assertJsonPath('task.title', 'Relatório do trimestre')
            ->assertJsonPath('task.subtasks.0.title', 'Planilha')
            ->assertJsonPath('task.elapsed_time', null)
            ->assertJsonPath('task.actual_difficulty', null)
            ->assertJsonPath('task.subtasks.0.difficulty', null)
            ->assertJsonMissingPath('task.actual_satisfaction')
            ->assertJsonPath('task.comments', null)
            ->assertJsonMissingPath('task.id')
            ->assertJsonMissingPath('task.recipient_email')
            ->assertJsonMissingPath('task.subtasks.0.id');
    }

    public function test_extras_marcados_vao_junto(): void
    {
        $task = $this->tarefa();
        $token = $this->criar(['kind' => 'task', 'target_id' => $task->id, 'includes' => ['time', 'rating', 'comments']])->json('link.token');

        $this->getJson("/api/v1/public/shares/{$token}")
            ->assertJsonPath('task.comments', 'Faltou o número de vendas')
            ->assertJsonPath('task.elapsed_time', 3600)
            ->assertJsonPath('task.actual_difficulty', 'hard')
            // A dificuldade da etapa vai com "Como foi" (ADR-019); a satisfação gravada antes, nunca
            ->assertJsonPath('task.subtasks.0.difficulty', 'easy')
            ->assertJsonMissingPath('task.actual_satisfaction');
    }

    public function test_comentario_e_gravado_ao_concluir(): void
    {
        $task = $this->tarefa(['status' => 'in-progress', 'completed_at' => null, 'comments' => null]);

        $this->actingAsJwt($this->eu)
            ->putJson("/api/v1/tasks/{$task->id}", ['status' => 'completed', 'comments' => 'Rendeu bem'])
            ->assertOk()
            ->assertJsonPath('data.comments', 'Rendeu bem');
    }

    public function test_pagina_publica_nao_le_nem_precisa_de_sessao(): void
    {
        $task = $this->tarefa();
        $token = $this->criar(['kind' => 'task', 'target_id' => $task->id, 'includes' => []])->json('link.token');

        // Sem token JWT nenhum
        $this->withoutToken()->getJson("/api/v1/public/shares/{$token}")->assertOk();
    }

    public function test_criar_de_novo_troca_o_link_e_o_antigo_para_de_funcionar(): void
    {
        $task = $this->tarefa();
        $antigo = $this->criar(['kind' => 'task', 'target_id' => $task->id, 'includes' => []])->json('link.token');
        $novo = $this->criar(['kind' => 'task', 'target_id' => $task->id, 'includes' => ['time']])->json('link.token');

        $this->assertNotSame($antigo, $novo);
        $this->assertSame(1, ShareLink::count());
        $this->getJson("/api/v1/public/shares/{$antigo}")->assertNotFound();
        $this->getJson("/api/v1/public/shares/{$novo}")->assertOk();
    }

    public function test_mostra_o_link_ativo_do_item(): void
    {
        $task = $this->tarefa();
        $this->actingAsJwt($this->eu)
            ->getJson("/api/v1/share-links?kind=task&target_id={$task->id}")
            ->assertOk()
            ->assertJsonPath('link', null);

        $token = $this->criar(['kind' => 'task', 'target_id' => $task->id, 'includes' => ['rating']])->json('link.token');

        $this->actingAsJwt($this->eu)
            ->getJson("/api/v1/share-links?kind=task&target_id={$task->id}")
            ->assertJsonPath('link.token', $token)
            ->assertJsonPath('link.includes', ['rating']);
    }

    public function test_desativar_derruba_a_pagina_publica(): void
    {
        $task = $this->tarefa();
        $link = $this->criar(['kind' => 'task', 'target_id' => $task->id, 'includes' => []])->json('link');

        $this->actingAsJwt($this->eu)->deleteJson("/api/v1/share-links/{$link['id']}")->assertNoContent();
        $this->getJson("/api/v1/public/shares/{$link['token']}")->assertNotFound();
    }

    public function test_link_vencido_responde_404(): void
    {
        $task = $this->tarefa();
        $link = $this->criar(['kind' => 'task', 'target_id' => $task->id, 'includes' => [], 'expires_in_days' => 7])
            ->assertCreated()
            ->json('link');
        $this->assertNotNull($link['expires_at']);

        $this->getJson("/api/v1/public/shares/{$link['token']}")->assertOk();

        Carbon::setTestNow(now()->addDays(8));
        $this->getJson("/api/v1/public/shares/{$link['token']}")->assertNotFound();
        $this->actingAsJwt($this->eu)
            ->getJson("/api/v1/share-links?kind=task&target_id={$task->id}")
            ->assertJsonPath('link', null);
        Carbon::setTestNow();
    }

    public function test_item_apagado_derruba_o_link(): void
    {
        $task = $this->tarefa();
        $token = $this->criar(['kind' => 'task', 'target_id' => $task->id, 'includes' => []])->json('link.token');

        $task->delete();
        $this->getJson("/api/v1/public/shares/{$token}")->assertNotFound();
    }

    public function test_nao_cria_nem_apaga_link_de_outra_pessoa(): void
    {
        $outra = User::factory()->create();
        $dela = Task::factory()->create(['user_id' => $outra->id, 'category_id' => null]);

        $this->criar(['kind' => 'task', 'target_id' => $dela->id, 'includes' => []])->assertNotFound();

        $link = ShareLink::create([
            'user_id' => $outra->id, 'token' => ShareLink::newToken(), 'kind' => 'task',
            'target_id' => $dela->id, 'includes' => [], 'timezone' => 'UTC',
        ]);
        $this->actingAsJwt($this->eu)->deleteJson("/api/v1/share-links/{$link->id}")->assertNotFound();
        $this->assertDatabaseHas('share_links', ['id' => $link->id]);
    }

    public function test_valida_o_pedido(): void
    {
        $task = $this->tarefa();

        $this->criar(['kind' => 'objetivo', 'target_id' => $task->id, 'includes' => []])->assertUnprocessable();
        $this->criar(['kind' => 'task', 'target_id' => $task->id, 'includes' => ['senha']])->assertUnprocessable();
        $this->criar(['kind' => 'task', 'target_id' => $task->id, 'includes' => [], 'expires_in_days' => 365])->assertUnprocessable();
        $this->withoutToken()->postJson('/api/v1/share-links', ['kind' => 'task', 'target_id' => $task->id, 'includes' => []])->assertUnauthorized();
    }

    public function test_token_com_formato_errado_nem_chega_ao_controller(): void
    {
        $this->getJson('/api/v1/public/shares/abc')->assertNotFound();
    }

    public function test_o_hoje_do_habito_e_o_de_quem_criou_o_link(): void
    {
        $habit = Habit::factory()->create(['user_id' => $this->eu->id, 'title' => 'Água']);

        // 01h de 27/11 em UTC ainda é 26/11 em São Paulo
        Carbon::setTestNow(Carbon::parse('2026-11-27 01:00:00', 'UTC'));
        $token = $this->actingAsJwt($this->eu)
            ->withHeader('X-Timezone', 'America/Sao_Paulo')
            ->postJson('/api/v1/share-links', ['kind' => 'habit', 'target_id' => $habit->id, 'includes' => []])
            ->json('link.token');

        $this->withHeader('X-Timezone', 'Asia/Tokyo')
            ->getJson("/api/v1/public/shares/{$token}")
            ->assertJsonPath('today', '2026-11-26');
        Carbon::setTestNow();
    }
}
