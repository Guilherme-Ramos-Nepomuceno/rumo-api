<?php

namespace Tests\Feature;

use App\Models\Baton;
use App\Models\Notice;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkSession;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * O bastão (ADR-027): uma pessoa por vez na tarefa sem etapas e em cada
 * etapa. A trava é no banco: os dois testes de corrida fazem a outra pessoa
 * pegar o bastão entre a leitura e a escrita de quem chegou depois.
 */
class BatonTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    private User $bruno;

    private User $carla;

    private Project $projeto;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-07 13:00:00', 'UTC'));
        $this->ana = User::factory()->create(['name' => 'Ana']);
        $this->bruno = User::factory()->create(['name' => 'Bruno']);
        $this->carla = User::factory()->create(['name' => 'Carla']);
        $this->projeto = Project::factory()->for($this->ana)->create(['title' => 'Reforma da cozinha']);
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $this->bruno->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function tarefa(int $etapas = 0): Task
    {
        $task = Task::factory()->create([
            'user_id' => $this->ana->id,
            'project_id' => $this->projeto->id,
            'category_id' => null,
            'title' => 'Orçar a bancada',
            'status' => 'pending',
            'tracks_time' => true,
            'elapsed_time' => 0,
            'active_started_at' => null,
            'completed_at' => null,
        ]);
        foreach (range(1, $etapas) as $i) {
            if ($etapas === 0) {
                break;
            }
            Subtask::factory()->for($task)->create([
                'title' => "Etapa {$i}",
                'order' => $i - 1,
                'completed' => false,
                'completed_at' => null,
                'elapsed_time' => 0,
            ]);
        }

        return $task->fresh(['subtasks']);
    }

    private function play(User $user, Task $task, array $body = [])
    {
        return $this->actingAsJwt($user)->postJson("/api/v1/tasks/{$task->id}/play", $body);
    }

    public function test_quem_chega_depois_ve_com_quem_esta_o_bastao(): void
    {
        $task = $this->tarefa();
        $this->play($this->ana, $task)->assertOk()->assertJsonPath('data.batons.0.holder.name', 'Ana');

        $this->play($this->bruno, $task)
            ->assertStatus(409)
            ->assertJsonPath('holder.name', 'Ana')
            ->assertJsonPath('holder.since', now()->toIso8601String());

        $this->assertSame(0, WorkSession::where('user_id', $this->bruno->id)->count());
    }

    public function test_corrida_na_troca_so_uma_pessoa_fica_com_o_bastao(): void
    {
        // O bastão existe e está livre; a Ana pega entre a leitura e a escrita do Bruno
        $task = $this->tarefa();
        $this->play($this->ana, $task)->assertOk();
        $this->actingAsJwt($this->ana)->postJson("/api/v1/tasks/{$task->id}/pause", ['release' => true])->assertOk();
        $this->assertNull(Baton::sole()->user_id);

        $this->interleave(fn () => DB::table('batons')->update(['user_id' => $this->ana->id, 'taken_at' => now(), 'parked_at' => null]));

        $this->play($this->bruno, $task)->assertStatus(409)->assertJsonPath('holder.name', 'Ana');
        $this->assertNotSame($this->bruno->id, Baton::sole()->user_id);
        $this->assertSame(0, WorkSession::where('user_id', $this->bruno->id)->count());
    }

    public function test_corrida_na_criacao_a_chave_unica_deixa_so_uma(): void
    {
        // Ninguém pegou ainda; a Ana cria o bastão entre a leitura e a criação do Bruno
        $task = $this->tarefa();

        $this->interleave(fn () => DB::table('batons')->insert([
            'id' => (string) Str::uuid(),
            'task_id' => $task->id,
            'key' => 'task:'.$task->id,
            'user_id' => $this->ana->id,
            'taken_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        // No SQLite dos testes, a gravação da Ana volta junto com o pedido do
        // Bruno (é a mesma conexão); no Postgres ela fica e o 409 traz o nome
        $this->play($this->bruno, $task)->assertStatus(409);
        $this->assertSame(0, Baton::where('user_id', $this->bruno->id)->count());
        $this->assertSame(0, WorkSession::where('user_id', $this->bruno->id)->count());
    }

    public function test_duas_pessoas_em_etapas_diferentes_ao_mesmo_tempo(): void
    {
        $task = $this->tarefa(3);
        [$primeira, $segunda] = $task->subtasks;

        $this->play($this->ana, $task)->assertOk();
        // O play do Bruno pega a próxima etapa livre
        $this->play($this->bruno, $task)->assertOk();

        $this->assertSame($this->ana->id, Baton::where('subtask_id', $primeira->id)->value('user_id'));
        $this->assertSame($this->bruno->id, Baton::where('subtask_id', $segunda->id)->value('user_id'));
        $this->assertSame(2, WorkSession::whereNull('ended_at')->count());
        $this->assertSame('in-progress', $task->fresh()->status);

        // A Ana pausa; o Bruno continua, e a tarefa segue em andamento
        $this->actingAsJwt($this->ana)->postJson("/api/v1/tasks/{$task->id}/pause")->assertOk()->assertJsonPath('data.status', 'in-progress');
    }

    public function test_tempo_de_cada_pessoa_e_o_total(): void
    {
        $task = $this->tarefa(2);
        $this->play($this->ana, $task)->assertOk();
        $this->play($this->bruno, $task)->assertOk();

        Carbon::setTestNow(now()->addMinutes(5));
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/tasks/{$task->id}/pause")->assertOk();
        Carbon::setTestNow(now()->addMinutes(5));
        $this->actingAsJwt($this->ana)->postJson("/api/v1/tasks/{$task->id}/pause")->assertOk();

        $this->actingAsJwt($this->bruno)->getJson("/api/v1/tasks/{$task->id}/work")
            ->assertOk()
            ->assertJsonPath('total', 900)
            ->assertJsonPath('people.0.name', 'Ana')
            ->assertJsonPath('people.0.seconds', 600)
            ->assertJsonPath('people.0.is_me', false)
            ->assertJsonPath('people.1.name', 'Bruno')
            ->assertJsonPath('people.1.seconds', 300)
            ->assertJsonPath('people.1.is_me', true);

        $this->assertSame(900, $task->fresh()->elapsed_time);
    }

    public function test_pausar_guarda_o_bastao(): void
    {
        $task = $this->tarefa(1);
        $etapa = $task->subtasks[0];
        $this->play($this->ana, $task)->assertOk();
        $this->actingAsJwt($this->ana)->postJson("/api/v1/tasks/{$task->id}/pause")
            ->assertOk()
            ->assertJsonPath('data.batons.0.running', false)
            ->assertJsonPath('data.batons.0.is_me', true);

        $this->play($this->bruno, $task, ['subtask_id' => $etapa->id])->assertStatus(409);
        // Nem o "próxima etapa" passa por cima de quem está com o bastão
        $this->actingAsJwt($this->bruno)->patchJson("/api/v1/subtasks/{$etapa->id}/tick")->assertStatus(409);
        $this->assertFalse((bool) $etapa->fresh()->completed);
    }

    public function test_pausar_e_liberar_deixa_a_nota_para_quem_pegar(): void
    {
        $task = $this->tarefa(2);
        $this->play($this->ana, $task)->assertOk();
        $this->actingAsJwt($this->ana)
            ->postJson("/api/v1/tasks/{$task->id}/pause", ['release' => true, 'note' => 'Falta medir a pia'])
            ->assertOk();

        $this->play($this->bruno, $task)
            ->assertOk()
            ->assertJsonPath('data.batons.0.holder.name', 'Bruno')
            ->assertJsonPath('data.batons.0.note.text', 'Falta medir a pia')
            ->assertJsonPath('data.batons.0.note.by', 'Ana');

        $this->assertTrue(WorkSession::where('user_id', $this->ana->id)->sole()->released);
    }

    public function test_dono_toma_o_bastao_e_a_pessoa_recebe_aviso(): void
    {
        $task = $this->tarefa();
        $this->play($this->bruno, $task)->assertOk();
        Carbon::setTestNow(now()->addMinutes(7));

        // Membro não toma
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $this->carla->id]);
        $this->play($this->carla, $task, ['take_over' => true])->assertForbidden();

        $this->play($this->ana, $task, ['take_over' => true])->assertOk()->assertJsonPath('data.batons.0.holder.name', 'Ana');

        // O tempo do Bruno fica na tarefa
        $this->assertSame(420, WorkSession::where('user_id', $this->bruno->id)->sole()->seconds());
        $aviso = Notice::where('user_id', $this->bruno->id)->sole();
        $this->assertSame('bastao_tomado', $aviso->kind);
        $this->assertSame('Ana pegou o bastão de Orçar a bancada.', $aviso->text);
    }

    public function test_bastao_parado_ha_24_horas_e_liberado_com_aviso(): void
    {
        $emGrupo = $this->tarefa();
        $this->play($this->bruno, $emGrupo)->assertOk();
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/tasks/{$emGrupo->id}/pause")->assertOk();

        // Tarefa pessoal, sem projeto: o bastão nunca é liberado sozinho
        $pessoal = Task::factory()->create(['user_id' => $this->bruno->id, 'project_id' => null, 'category_id' => null, 'status' => 'pending', 'tracks_time' => true, 'elapsed_time' => 0]);
        $this->play($this->bruno, $pessoal)->assertOk();
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/tasks/{$pessoal->id}/pause")->assertOk();

        Carbon::setTestNow(now()->addHours(23));
        $this->artisan('rumo:liberar-bastoes')->assertSuccessful();
        $this->assertSame($this->bruno->id, Baton::where('task_id', $emGrupo->id)->value('user_id'));

        Carbon::setTestNow(now()->addHours(2));
        $this->artisan('rumo:liberar-bastoes')->assertSuccessful();
        $this->assertNull(Baton::where('task_id', $emGrupo->id)->value('user_id'));
        $this->assertSame($this->bruno->id, Baton::where('task_id', $pessoal->id)->value('user_id'));

        $aviso = Notice::where('user_id', $this->bruno->id)->sole();
        $this->assertSame('bastao_liberado', $aviso->kind);
        $this->assertSame("/projetos/{$this->projeto->id}", $aviso->link);
    }

    public function test_bastao_em_uso_nao_e_liberado_sozinho(): void
    {
        $task = $this->tarefa();
        $this->play($this->bruno, $task)->assertOk();

        Carbon::setTestNow(now()->addHours(30));
        $this->artisan('rumo:liberar-bastoes')->assertSuccessful();

        $this->assertSame($this->bruno->id, Baton::sole()->user_id);
    }

    public function test_quem_esta_fora_recebe_404(): void
    {
        $task = $this->tarefa();

        $this->play($this->carla, $task)->assertNotFound();
        $this->actingAsJwt($this->carla)->postJson("/api/v1/tasks/{$task->id}/pause")->assertNotFound();
        $this->actingAsJwt($this->carla)->getJson("/api/v1/tasks/{$task->id}/work")->assertNotFound();
    }

    public function test_quem_sai_do_projeto_solta_o_bastao_e_o_tempo_fica(): void
    {
        $task = $this->tarefa();
        $this->play($this->bruno, $task)->assertOk();
        Carbon::setTestNow(now()->addMinutes(3));

        $membro = ProjectMember::where('user_id', $this->bruno->id)->sole();
        $this->actingAsJwt($this->bruno)->deleteJson("/api/v1/projects/{$this->projeto->id}/members/{$membro->id}")->assertNoContent();

        $this->assertNull(Baton::sole()->user_id);
        $this->assertSame(180, $task->fresh()->elapsed_time);
        $this->assertSame('paused', $task->fresh()->status);
    }

    public function test_proxima_etapa_recalcula_progresso_e_indice(): void
    {
        $task = $this->tarefa(4);

        $this->actingAsJwt($this->ana)->patchJson("/api/v1/subtasks/{$task->subtasks[2]->id}/tick")
            ->assertOk()
            // O índice é a quantidade de etapas feitas, não a posição da que foi marcada
            ->assertJsonPath('data.current_subtask_index', 1)
            ->assertJsonPath('data.progress', 25);

        // Etapa já feita: tocar de novo não muda nada
        $this->actingAsJwt($this->ana)->patchJson("/api/v1/subtasks/{$task->subtasks[2]->id}/tick")
            ->assertOk()
            ->assertJsonPath('data.current_subtask_index', 1);
    }

    /**
     * Simula outra pessoa agindo no meio do pedido: logo depois da leitura do
     * bastão pela chave, roda `$other`, como se outro pedido tivesse gravado
     * entre a leitura e a escrita.
     */
    private function interleave(callable $other): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $other) {
            if (! $done && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, '"batons"') && str_contains($query->sql, '"key"')) {
                $done = true;
                $other();
            }
        });
    }
}
