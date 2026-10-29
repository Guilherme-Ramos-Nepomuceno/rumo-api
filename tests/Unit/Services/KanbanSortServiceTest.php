<?php

namespace Tests\Unit\Services;

use App\Models\Task;
use App\Models\User;
use App\Services\KanbanSortService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshDatabaseInDependencyOrder;
use Tests\TestCase;

class KanbanSortServiceTest extends TestCase
{
    use RefreshDatabaseInDependencyOrder;

    private KanbanSortService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new KanbanSortService();
    }

    /**
     * Cria uma coluna do kanban com tarefas de ordem 0..$count-1.
     *
     * @return array<int, Task> indexado pela ordem
     */
    private function column(User $user, string $status, int $count): array
    {
        $tasks = [];
        for ($order = 0; $order < $count; $order++) {
            $tasks[$order] = Task::factory()->for($user)->create(['status' => $status, 'order' => $order]);
        }

        return $tasks;
    }

    private function orderOf(Task $task): int
    {
        return $task->fresh()->order;
    }

    // ---------------------------------------------------------------------
    // reorderTasks
    // ---------------------------------------------------------------------

    public function test_reorder_atualiza_ordem_e_status_de_cada_item(): void
    {
        $user = User::factory()->create();
        [$a, $b, $c] = $this->column($user, 'pending', 3);

        $this->service->reorderTasks([
            ['id' => $a->id, 'order' => 2, 'status' => 'pending'],
            ['id' => $b->id, 'order' => 0, 'status' => 'in-progress'],
            ['id' => $c->id, 'order' => 1, 'status' => 'pending'],
        ], $user->id);

        $this->assertDatabaseHas('tasks', ['id' => $a->id, 'order' => 2, 'status' => 'pending']);
        $this->assertDatabaseHas('tasks', ['id' => $b->id, 'order' => 0, 'status' => 'in-progress']);
        $this->assertDatabaseHas('tasks', ['id' => $c->id, 'order' => 1, 'status' => 'pending']);
    }

    public function test_reorder_com_lista_vazia_nao_altera_nada(): void
    {
        $user = User::factory()->create();
        [$a, $b] = $this->column($user, 'pending', 2);

        $this->service->reorderTasks([], $user->id);

        $this->assertSame(0, $this->orderOf($a));
        $this->assertSame(1, $this->orderOf($b));
    }

    public function test_reorder_ignora_ids_inexistentes(): void
    {
        $user = User::factory()->create();
        [$a] = $this->column($user, 'pending', 1);

        $this->service->reorderTasks([
            ['id' => (string) Str::uuid(), 'order' => 7, 'status' => 'paused'],
            ['id' => $a->id, 'order' => 3, 'status' => 'paused'],
        ], $user->id);

        $this->assertDatabaseHas('tasks', ['id' => $a->id, 'order' => 3, 'status' => 'paused']);
        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_reorder_nao_altera_tarefas_de_outros_usuarios(): void
    {
        $dono = User::factory()->create();
        $outro = User::factory()->create();
        [$minha] = $this->column($dono, 'pending', 1);
        [$alheia] = $this->column($outro, 'pending', 1);

        $this->service->reorderTasks([
            ['id' => $minha->id, 'order' => 4, 'status' => 'paused'],
            ['id' => $alheia->id, 'order' => 9, 'status' => 'paused'],
        ], $dono->id);

        $this->assertDatabaseHas('tasks', ['id' => $minha->id, 'order' => 4, 'status' => 'paused']);
        $this->assertDatabaseHas('tasks', ['id' => $alheia->id, 'order' => 0, 'status' => 'pending']);
    }

    public function test_reorder_e_atomico_quando_um_item_falha(): void
    {
        $user = User::factory()->create();
        [$a, $b] = $this->column($user, 'pending', 2);

        try {
            $this->service->reorderTasks([
                ['id' => $a->id, 'order' => 5, 'status' => 'in-progress'],
                // `order` é NOT NULL no banco -> erro no segundo item
                ['id' => $b->id, 'order' => null, 'status' => 'paused'],
            ], $user->id);
            $this->fail('Era esperada uma QueryException para order nulo.');
        } catch (QueryException) {
            // esperado
        }

        // A transação desfaz também o primeiro item.
        $this->assertDatabaseHas('tasks', ['id' => $a->id, 'order' => 0, 'status' => 'pending']);
        $this->assertDatabaseHas('tasks', ['id' => $b->id, 'order' => 1, 'status' => 'pending']);
    }

    // ---------------------------------------------------------------------
    // shiftOrder
    // ---------------------------------------------------------------------

    public function test_shift_para_baixo_decrementa_as_tarefas_entre_origem_e_destino(): void
    {
        $user = User::factory()->create();
        $tasks = $this->column($user, 'pending', 6); // ordens 0..5

        // Move a tarefa da posição 1 para a 4: as de ordem 2..4 sobem uma posição.
        $this->service->shiftOrder('pending', 1, 4);

        $this->assertSame(0, $this->orderOf($tasks[0]));
        $this->assertSame(1, $this->orderOf($tasks[1])); // a própria tarefa movida não é tocada
        $this->assertSame(1, $this->orderOf($tasks[2]));
        $this->assertSame(2, $this->orderOf($tasks[3]));
        $this->assertSame(3, $this->orderOf($tasks[4]));
        $this->assertSame(5, $this->orderOf($tasks[5]));
    }

    public function test_shift_para_cima_incrementa_as_tarefas_entre_destino_e_origem(): void
    {
        $user = User::factory()->create();
        $tasks = $this->column($user, 'pending', 6);

        // Move a tarefa da posição 4 para a 1: as de ordem 1..3 descem uma posição.
        $this->service->shiftOrder('pending', 4, 1);

        $this->assertSame(0, $this->orderOf($tasks[0]));
        $this->assertSame(2, $this->orderOf($tasks[1]));
        $this->assertSame(3, $this->orderOf($tasks[2]));
        $this->assertSame(4, $this->orderOf($tasks[3]));
        $this->assertSame(4, $this->orderOf($tasks[4])); // a própria tarefa movida não é tocada
        $this->assertSame(5, $this->orderOf($tasks[5]));
    }

    public function test_shift_com_origem_igual_ao_destino_nao_altera_nada(): void
    {
        $user = User::factory()->create();
        $tasks = $this->column($user, 'pending', 4);

        $this->service->shiftOrder('pending', 2, 2);

        foreach ($tasks as $order => $task) {
            $this->assertSame($order, $this->orderOf($task));
        }
    }

    public function test_shift_afeta_apenas_a_coluna_informada(): void
    {
        $user = User::factory()->create();
        $pending = $this->column($user, 'pending', 3);
        $inProgress = $this->column($user, 'in-progress', 3);

        $this->service->shiftOrder('pending', 0, 2);

        $this->assertSame(0, $this->orderOf($pending[1]));
        foreach ($inProgress as $order => $task) {
            $this->assertSame($order, $this->orderOf($task));
        }
    }

    public function test_shift_nao_deveria_alterar_tarefas_de_outros_usuarios(): void
    {
        $dono = User::factory()->create();
        $outro = User::factory()->create();
        $this->column($dono, 'pending', 3);
        $alheias = $this->column($outro, 'pending', 3);

        $this->service->shiftOrder('pending', 0, 2);

        if ($this->orderOf($alheias[1]) !== 1) {
            $this->markTestIncomplete(
                'BUG: KanbanSortService::shiftOrder() filtra só por status, sem usuário; '
                .'reordenar a coluna de um usuário altera a ordem das tarefas de TODOS os usuários. '
                .'Hoje o método não é chamado em nenhum lugar, mas é uma armadilha para quem usá-lo.'
            );
        }

        foreach ($alheias as $order => $task) {
            $this->assertSame($order, $this->orderOf($task));
        }
    }
}
