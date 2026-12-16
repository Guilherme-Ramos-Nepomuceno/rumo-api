<?php

namespace Tests\Feature;

use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Etapas enviadas no PUT /tasks/{id}: a lista inteira é a verdade.
 *
 * Regressão: o front cria a etapa com um id gerado no navegador (ação otimista)
 * e a API fazia UPDATE por esse id, que não existia: a etapa nunca era gravada
 * e sumia ao recarregar a página.
 */
class SubtaskSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    private Task $tarefa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eu = User::factory()->create();
        $this->tarefa = Task::factory()->create([
            'user_id' => $this->eu->id,
            'category_id' => null,
            'status' => 'in-progress',
            'start_date' => now(),
            'estimated_time' => 3600,
            'completed_at' => null,
        ]);
    }

    private function etapa(Task $tarefa, string $titulo, int $ordem = 0): Subtask
    {
        return $tarefa->subtasks()->create(['title' => $titulo, 'estimated_time' => 600, 'order' => $ordem]);
    }

    /** @param array<int, array<string, mixed>> $etapas */
    private function enviar(array $etapas)
    {
        return $this->actingAsJwt($this->eu)->putJson("/api/v1/tasks/{$this->tarefa->id}", ['subtasks' => $etapas]);
    }

    public function test_etapa_nova_com_id_do_navegador_e_gravada(): void
    {
        $existente = $this->etapa($this->tarefa, 'Exportar dados');
        $novoId = (string) Str::uuid();

        $this->enviar([
            ['id' => $existente->id, 'title' => 'Exportar dados', 'estimated_time' => 600],
            ['id' => $novoId, 'title' => 'Montar gráficos', 'estimated_time' => 2400],
        ])
            ->assertOk()
            ->assertJsonCount(2, 'data.subtasks')
            ->assertJsonPath('data.subtasks.1.id', $novoId)
            ->assertJsonPath('data.subtasks.1.title', 'Montar gráficos');

        // Persistiu: é o que volta ao recarregar a página
        $this->assertSame(['Exportar dados', 'Montar gráficos'], $this->tarefa->subtasks()->orderBy('order')->pluck('title')->all());
    }

    public function test_reenviar_a_mesma_lista_nao_duplica_a_etapa(): void
    {
        $novoId = (string) Str::uuid();
        $lista = [['id' => $novoId, 'title' => 'Montar gráficos', 'estimated_time' => 2400]];

        $this->enviar($lista)->assertOk();
        $this->enviar($lista)->assertOk();

        $this->assertSame(1, $this->tarefa->subtasks()->count());
    }

    public function test_etapa_sem_id_e_criada(): void
    {
        $this->enviar([['title' => 'Revisar', 'estimated_time' => 600]])->assertOk();

        $this->assertSame(['Revisar'], $this->tarefa->subtasks()->pluck('title')->all());
    }

    public function test_etapa_existente_e_atualizada_e_a_que_saiu_da_lista_e_removida(): void
    {
        $fica = $this->etapa($this->tarefa, 'Antes', 0);
        $sai = $this->etapa($this->tarefa, 'Vai sair', 1);

        $this->enviar([['id' => $fica->id, 'title' => 'Depois', 'estimated_time' => 900]])->assertOk();

        $this->assertSame('Depois', $fica->fresh()->title);
        $this->assertSame(900, $fica->fresh()->estimated_time);
        $this->assertNull(Subtask::find($sai->id));
    }

    public function test_id_de_etapa_de_outra_pessoa_nao_mexe_nela(): void
    {
        $outra = User::factory()->create();
        $tarefaDaOutra = Task::factory()->create(['user_id' => $outra->id, 'category_id' => null, 'start_date' => now(), 'estimated_time' => 600, 'completed_at' => null]);
        $alheia = $this->etapa($tarefaDaOutra, 'Etapa da outra pessoa');

        $this->enviar([['id' => $alheia->id, 'title' => 'Tentativa', 'estimated_time' => 600]])->assertOk();

        // A dela fica intacta e na tarefa dela; a minha ganha uma etapa nova, com outro id
        $this->assertSame('Etapa da outra pessoa', $alheia->fresh()->title);
        $this->assertSame($tarefaDaOutra->id, $alheia->fresh()->task_id);
        $minha = $this->tarefa->subtasks()->sole();
        $this->assertSame('Tentativa', $minha->title);
        $this->assertNotSame($alheia->id, $minha->id);
    }
}
