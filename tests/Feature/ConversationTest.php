<?php

namespace Tests\Feature;

use App\Conversation\Conversations;
use App\Models\Message;
use App\Models\Notice;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A conversa ancorada no trabalho (ADR-028). A regra que mais pesa: quem
 * entrou "só a partir de agora" não recebe, em nenhuma rota, mensagem de
 * antes de entrar.
 */
class ConversationTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    private User $bruno;

    private User $carla;

    private User $estranho;

    private Project $projeto;

    private Task $tarefa;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-08 13:00:00', 'UTC'));
        $this->ana = User::factory()->create(['name' => 'Ana']);
        $this->bruno = User::factory()->create(['name' => 'Bruno']);
        $this->carla = User::factory()->create(['name' => 'Carla']);
        $this->estranho = User::factory()->create(['name' => 'Davi']);
        $this->projeto = Project::factory()->for($this->ana)->create(['title' => 'Reforma da cozinha']);
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $this->bruno->id]);
        $this->tarefa = Task::factory()->create([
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function later(int $seconds = 1): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
    }

    private function say(User $user, string $body, array $extra = []): TestResponse
    {
        $this->later();

        return $this->actingAsJwt($user)->postJson("/api/v1/projects/{$this->projeto->id}/messages", ['body' => $body, ...$extra]);
    }

    private function feed(User $user, string $query = ''): TestResponse
    {
        return $this->actingAsJwt($user)->getJson("/api/v1/projects/{$this->projeto->id}/messages{$query}");
    }

    /** A Carla entra agora, "só a partir de agora". */
    private function carlaEntraSoDeAgora(): void
    {
        $this->later();
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $this->carla->id, 'sees_messages_since' => now()]);
    }

    public function test_membro_escreve_e_o_outro_le(): void
    {
        $this->say($this->ana, 'Vamos de granito?')
            ->assertCreated()
            ->assertJsonPath('data.author.name', 'Ana')
            ->assertJsonPath('data.is_me', true)
            ->assertJsonPath('data.kind', 'message');

        $this->feed($this->bruno)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.body', 'Vamos de granito?')
            ->assertJsonPath('data.0.is_me', false)
            ->assertJsonPath('has_more', false);
    }

    public function test_quem_esta_fora_recebe_404_em_toda_rota(): void
    {
        $id = $this->say($this->ana, 'Oi')->json('data.id');
        $as = $this->actingAsJwt($this->estranho);

        $as->getJson("/api/v1/projects/{$this->projeto->id}/messages")->assertNotFound();
        $as->postJson("/api/v1/projects/{$this->projeto->id}/messages", ['body' => 'Oi'])->assertNotFound();
        $as->postJson("/api/v1/projects/{$this->projeto->id}/messages/read")->assertNotFound();
        $as->getJson("/api/v1/projects/{$this->projeto->id}/decisions")->assertNotFound();
        $as->getJson("/api/v1/tasks/{$this->tarefa->id}/messages")->assertNotFound();
        $as->postJson("/api/v1/tasks/{$this->tarefa->id}/messages/read")->assertNotFound();
        $as->patchJson("/api/v1/messages/{$id}", ['body' => 'Mudei'])->assertNotFound();
        $as->deleteJson("/api/v1/messages/{$id}")->assertNotFound();
        $as->putJson("/api/v1/messages/{$id}/decision", ['decision' => true])->assertNotFound();
        $as->postJson("/api/v1/messages/{$id}/task")->assertNotFound();

        $this->assertSame('Oi', Message::find($id)->body);
    }

    public function test_quem_entrou_so_de_agora_nao_recebe_nada_de_antes_em_nenhuma_rota(): void
    {
        $antiga = $this->say($this->ana, 'Combinado antes', ['task_id' => $this->tarefa->id])->json('data.id');
        $this->actingAsJwt($this->bruno)->putJson("/api/v1/messages/{$antiga}/decision", ['decision' => true])->assertOk();
        $this->carlaEntraSoDeAgora();
        $nova = $this->say($this->ana, 'Bem-vinda, Carla')->json('data.id');

        // Página, conversa da tarefa e decisões
        $this->assertSame([$nova], collect($this->feed($this->carla)->assertOk()->json('data'))->pluck('id')->all());
        $this->actingAsJwt($this->carla)->getJson("/api/v1/tasks/{$this->tarefa->id}/messages")->assertOk()->assertJsonCount(0, 'data');
        $this->actingAsJwt($this->carla)->getJson("/api/v1/projects/{$this->projeto->id}/decisions")->assertOk()->assertJsonCount(0, 'data');

        // A antiga editada depois que ela entrou continua fora da busca do que mudou
        $cursor = now()->subMinute()->toIso8601String();
        $this->later();
        $this->actingAsJwt($this->ana)->patchJson("/api/v1/messages/{$antiga}", ['body' => 'Combinado antes, editado'])->assertOk();
        $this->assertNotContains($antiga, collect($this->feed($this->carla, '?since='.urlencode($cursor))->json('data'))->pluck('id')->all());

        // Paginar a partir dela, e mexer nela, é 404
        $this->feed($this->carla, "?before={$antiga}")->assertNotFound();
        $this->actingAsJwt($this->carla)->putJson("/api/v1/messages/{$antiga}/decision", ['decision' => false])->assertNotFound();
        $this->actingAsJwt($this->carla)->postJson("/api/v1/messages/{$antiga}/task")->assertNotFound();

        // Não conta como nova
        $this->actingAsJwt($this->carla)->getJson('/api/v1/projects')->assertOk()->assertJsonPath('data.0.unread_messages', 1);
    }

    public function test_abrir_o_historico_mostra_o_que_era_de_antes(): void
    {
        $this->say($this->ana, 'Combinado antes');
        $this->carlaEntraSoDeAgora();
        $this->feed($this->carla)->assertJsonCount(0, 'data');

        ProjectMember::where('user_id', $this->carla->id)->update(['sees_messages_since' => null]);
        $this->feed($this->carla)->assertJsonCount(1, 'data');
    }

    public function test_mencao_avisa_so_quem_e_do_projeto_e_so_uma_vez(): void
    {
        $id = $this->say($this->ana, '@Bruno mede a pia?', ['mentions' => [$this->bruno->id, $this->estranho->id, $this->ana->id]])
            ->assertCreated()
            ->assertJsonPath('data.mentions.0.name', 'Bruno')
            ->assertJsonCount(1, 'data.mentions')
            ->json('data.id');

        $this->assertSame(1, Notice::where('user_id', $this->bruno->id)->where('kind', 'mencao')->count());
        $this->assertSame(0, Notice::where('user_id', $this->estranho->id)->count());
        $this->assertSame('/projetos/'.$this->projeto->id, Notice::where('kind', 'mencao')->value('link'));

        // Editar mantendo o Bruno não avisa de novo
        $this->actingAsJwt($this->ana)->patchJson("/api/v1/messages/{$id}", ['body' => '@Bruno mede a pia hoje?', 'mentions' => [$this->bruno->id]])
            ->assertOk()
            ->assertJsonPath('data.edited', true);
        $this->assertSame(1, Notice::where('user_id', $this->bruno->id)->where('kind', 'mencao')->count());
    }

    public function test_tarefa_marcada_vira_cartao_com_a_situacao_de_agora(): void
    {
        $outro = Project::factory()->for($this->ana)->create();
        $deFora = Task::factory()->create(['user_id' => $this->ana->id, 'project_id' => $outro->id, 'category_id' => null]);

        $this->say($this->ana, 'Olha #Orçar a bancada', ['tasks' => [$this->tarefa->id, $deFora->id]])->assertCreated();
        $this->tarefa->update(['status' => 'completed']);

        $this->feed($this->bruno)
            ->assertJsonCount(1, 'data.0.task_cards')
            ->assertJsonPath('data.0.task_cards.0.title', 'Orçar a bancada')
            ->assertJsonPath('data.0.task_cards.0.status', 'completed');
    }

    public function test_so_quem_escreveu_edita_e_apaga_e_apagada_perde_o_texto(): void
    {
        $id = $this->say($this->ana, 'Vamos de granito')->json('data.id');
        $this->actingAsJwt($this->bruno)->putJson("/api/v1/messages/{$id}/decision", ['decision' => true])->assertOk()->assertJsonPath('data.decision', true);

        $this->actingAsJwt($this->bruno)->patchJson("/api/v1/messages/{$id}", ['body' => 'Mármore'])->assertForbidden();
        $this->actingAsJwt($this->bruno)->deleteJson("/api/v1/messages/{$id}")->assertForbidden();

        $this->actingAsJwt($this->ana)->deleteJson("/api/v1/messages/{$id}")
            ->assertOk()
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.body', null)
            ->assertJsonPath('data.decision', false);
        $this->assertNull(Message::find($id)->body);
        $this->actingAsJwt($this->ana)->patchJson("/api/v1/messages/{$id}", ['body' => 'De volta'])->assertForbidden();
    }

    public function test_qualquer_membro_marca_decisao_e_ela_vai_para_a_lista(): void
    {
        $id = $this->say($this->ana, 'Vamos de granito')->json('data.id');
        $this->say($this->ana, 'Outra coisa');

        $this->actingAsJwt($this->bruno)->putJson("/api/v1/messages/{$id}/decision", ['decision' => true])
            ->assertOk()
            ->assertJsonPath('data.decided_by', 'Bruno');

        $this->actingAsJwt($this->ana)->getJson("/api/v1/projects/{$this->projeto->id}/decisions")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.body', 'Vamos de granito');

        $this->actingAsJwt($this->ana)->putJson("/api/v1/messages/{$id}/decision", ['decision' => false])->assertOk();
        $this->actingAsJwt($this->ana)->getJson("/api/v1/projects/{$this->projeto->id}/decisions")->assertJsonCount(0, 'data');
    }

    public function test_mensagem_vira_tarefa_com_um_toque_e_tocar_de_novo_devolve_a_mesma(): void
    {
        $id = $this->say($this->ana, "Comprar o rejunte cinza\nNa loja da esquina, 2 sacos")->json('data.id');

        $task = $this->actingAsJwt($this->bruno)->postJson("/api/v1/messages/{$id}/task")
            ->assertCreated()
            ->assertJsonPath('data.title', 'Comprar o rejunte cinza')
            ->assertJsonPath('data.description', "Comprar o rejunte cinza\nNa loja da esquina, 2 sacos")
            ->assertJsonPath('data.project_id', $this->projeto->id)
            ->assertJsonPath('data.source_message_id', $id)
            ->assertJsonPath('data.status', 'pending')
            ->json('data.id');

        $this->actingAsJwt($this->ana)->postJson("/api/v1/messages/{$id}/task")->assertOk()->assertJsonPath('data.id', $task);
        $this->feed($this->ana)->assertJsonPath('data.0.spawned_task.id', $task);
        $this->assertSame(1, Task::where('source_message_id', $id)->count());
    }

    public function test_o_trabalho_entra_na_conversa_do_projeto_com_mais_gente(): void
    {
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/tasks/{$this->tarefa->id}/play")->assertOk();
        $this->later(60);
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/tasks/{$this->tarefa->id}/pause")->assertOk();
        $this->later();
        // Voltar ao próprio bastão guardado não vira linha
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/tasks/{$this->tarefa->id}/play")->assertOk();
        $this->later();
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/tasks/{$this->tarefa->id}/pause", ['release' => true, 'note' => 'falta medir a pia'])->assertOk();
        $this->later();
        $this->actingAsJwt($this->ana)->postJson("/api/v1/tasks/{$this->tarefa->id}/complete", ['actual_difficulty' => 'hard'])->assertOk();

        $events = collect($this->actingAsJwt($this->ana)->getJson("/api/v1/tasks/{$this->tarefa->id}/messages")->assertOk()->json('data'));
        $this->assertSame([
            'Bruno: pegou o bastão de Orçar a bancada',
            'Bruno: liberou Orçar a bancada. Onde parou: falta medir a pia',
            'Ana: concluiu Orçar a bancada, achou difícil',
        ], $events->map(fn ($m) => $m['author']['name'].': '.$m['body'])->all());
        $this->assertTrue($events->every(fn ($m) => $m['kind'] === 'event'));

        // Linha de trabalho não conta como mensagem nova
        $this->actingAsJwt($this->ana)->getJson('/api/v1/projects')->assertJsonPath('data.0.unread_messages', 0);
    }

    public function test_projeto_so_de_uma_pessoa_nao_ganha_linha_de_trabalho(): void
    {
        $solo = Project::factory()->for($this->ana)->create();
        $task = Task::factory()->create(['user_id' => $this->ana->id, 'project_id' => $solo->id, 'category_id' => null, 'status' => 'pending', 'tracks_time' => true, 'completed_at' => null]);

        $this->actingAsJwt($this->ana)->postJson("/api/v1/tasks/{$task->id}/play")->assertOk();
        $this->actingAsJwt($this->ana)->postJson("/api/v1/tasks/{$task->id}/complete")->assertOk();

        $this->assertSame(0, Message::count());
    }

    public function test_enviar_aceitar_e_recusar_entram_na_conversa(): void
    {
        $this->actingAsJwt($this->ana)->postJson("/api/v1/tasks/{$this->tarefa->id}/deliveries", ['to_user_id' => $this->bruno->id])->assertCreated();
        $delivery = DB::table('task_deliveries')->value('id');
        $this->later();
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/deliveries/{$delivery}/decline", ['reason' => 'sem tempo esta semana'])->assertNoContent();

        $this->assertSame(
            ['mandou Orçar a bancada para Bruno', 'recusou Orçar a bancada: sem tempo esta semana'],
            Message::orderBy('created_at')->pluck('body')->all(),
        );
    }

    public function test_nao_lidas_contam_mensagens_dos_outros_ate_abrir_a_conversa(): void
    {
        $this->say($this->ana, 'Uma');
        $this->say($this->ana, 'Duas', ['task_id' => $this->tarefa->id]);
        $this->say($this->bruno, 'Minha não conta');

        $this->actingAsJwt($this->bruno)->getJson('/api/v1/projects')->assertJsonPath('data.0.unread_messages', 2);
        $this->actingAsJwt($this->bruno)->getJson("/api/v1/projects/{$this->projeto->id}")->assertJsonPath('data.unread_messages', 2);

        // Ler a conversa da tarefa tira só a mensagem da tarefa
        $this->later();
        $this->actingAsJwt($this->bruno)->postJson("/api/v1/tasks/{$this->tarefa->id}/messages/read")->assertNoContent();
        $this->actingAsJwt($this->bruno)->getJson('/api/v1/projects')->assertJsonPath('data.0.unread_messages', 1);

        $this->actingAsJwt($this->bruno)->postJson("/api/v1/projects/{$this->projeto->id}/messages/read")->assertNoContent();
        $this->actingAsJwt($this->bruno)->getJson('/api/v1/projects')->assertJsonPath('data.0.unread_messages', 0);

        $this->say($this->ana, 'Três');
        $this->actingAsJwt($this->bruno)->getJson('/api/v1/projects')->assertJsonPath('data.0.unread_messages', 1);
    }

    public function test_a_busca_do_que_mudou_traz_nova_editada_e_apagada(): void
    {
        $a = $this->say($this->ana, 'Primeira')->json('data.id');
        $b = $this->say($this->ana, 'Segunda')->json('data.id');
        $this->later(30);
        $cursor = $this->feed($this->bruno)->json('cursor');
        $this->later(30);

        $this->actingAsJwt($this->ana)->patchJson("/api/v1/messages/{$a}", ['body' => 'Primeira, editada'])->assertOk();
        $this->later();
        $this->actingAsJwt($this->ana)->deleteJson("/api/v1/messages/{$b}")->assertOk();
        $c = $this->say($this->bruno, 'Terceira')->json('data.id');

        $changed = collect($this->feed($this->bruno, '?since='.urlencode($cursor))->assertOk()->json('data'))->keyBy('id');
        $this->assertSame([$a, $b, $c], $changed->keys()->all());
        $this->assertSame('Primeira, editada', $changed[$a]['body']);
        $this->assertTrue($changed[$b]['deleted']);
    }

    public function test_conversa_com_mil_mensagens_abre_por_paginas_com_poucas_consultas(): void
    {
        $base = Carbon::parse('2026-11-01 08:00:00', 'UTC');
        $rows = [];
        foreach (range(1, 1000) as $i) {
            $at = $base->copy()->addMinutes($i)->format('Y-m-d H:i:s.u');
            $rows[] = [
                'id' => (string) Str::uuid(),
                'project_id' => $this->projeto->id,
                'user_id' => $i % 2 ? $this->ana->id : $this->bruno->id,
                'kind' => 'message',
                'body' => "Mensagem {$i}",
                'created_at' => $at,
                'updated_at' => $at,
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('messages')->insert($chunk);
        }

        DB::enableQueryLog();
        $first = $this->feed($this->bruno)->assertOk()->assertJsonPath('has_more', true);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(20, $queries);
        $page = collect($first->json('data'));
        $this->assertCount(50, $page);
        $this->assertSame('Mensagem 951', $page->first()['body']);
        $this->assertSame('Mensagem 1000', $page->last()['body']);

        $older = collect($this->feed($this->bruno, '?before='.$page->first()['id'])->assertOk()->json('data'));
        $this->assertSame('Mensagem 901', $older->first()['body']);
        $this->assertSame('Mensagem 950', $older->last()['body']);
    }

    public function test_mensagem_vazia_ou_longa_demais_volta_422(): void
    {
        $this->say($this->ana, '')->assertUnprocessable();
        $this->say($this->ana, str_repeat('a', Message::MAX + 1))->assertUnprocessable();
        $outro = Project::factory()->for($this->ana)->create();
        $deFora = Task::factory()->create(['user_id' => $this->ana->id, 'project_id' => $outro->id, 'category_id' => null]);
        $this->say($this->ana, 'Oi', ['task_id' => $deFora->id])->assertUnprocessable();
    }

    public function test_titulo_da_tarefa_vem_da_primeira_linha_e_corta_no_espaco(): void
    {
        $this->assertSame('Comprar rejunte', Conversations::titleFrom("\n  Comprar   rejunte \n resto"));
        $longo = str_repeat('palavra ', 30);
        $titulo = Conversations::titleFrom($longo);
        $this->assertLessThanOrEqual(120, mb_strlen($titulo));
        $this->assertStringEndsWith(' palavra…', $titulo);
    }
}
