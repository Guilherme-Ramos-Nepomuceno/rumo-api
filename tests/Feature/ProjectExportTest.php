<?php

namespace Tests\Feature;

use App\Export\ProjectReport;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkSession;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use ZipArchive;

/**
 * Exportar o projeto (ADR-029): Word e Markdown com o mesmo conteúdo, e só
 * o que quem exporta pode ver.
 */
class ProjectExportTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    private User $bruno;

    private User $carla;

    private Project $projeto;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-08 13:00:00', 'UTC'));
        $this->ana = User::factory()->create(['name' => 'Ana', 'rate_difficulty' => true]);
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'rate_difficulty' => false]);
        $this->carla = User::factory()->create(['name' => 'Carla']);
        $this->projeto = Project::factory()->for($this->ana)->create([
            'title' => 'Reforma da cozinha',
            'description' => 'Bancada, pia e piso.',
            'target_date' => '2026-12-10',
        ]);
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $this->bruno->id]);

        $feita = $this->tarefa('Orçar a bancada', 'completed', ['actual_difficulty' => 'hard', 'completed_at' => now()->subDay()]);
        Subtask::factory()->for($feita)->create(['title' => 'Medir a pia', 'order' => 0, 'completed' => true, 'elapsed_time' => 1200, 'difficulty' => 'hard']);
        Subtask::factory()->for($feita)->create(['title' => 'Pedir três orçamentos', 'order' => 1, 'completed' => true, 'elapsed_time' => 0]);
        $this->sessao($feita, $this->ana, 3600);
        $this->sessao($feita, $this->bruno, 1800);

        $this->tarefa('Escolher o piso', 'pending', ['assignee_id' => $this->bruno->id, 'end_date' => '2026-12-09']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function tarefa(string $title, string $status, array $extra = []): Task
    {
        return Task::factory()->create([
            'user_id' => $this->ana->id,
            'project_id' => $this->projeto->id,
            'category_id' => null,
            'title' => $title,
            'status' => $status,
            'tracks_time' => true,
            'elapsed_time' => 0,
            'active_started_at' => null,
            'completed_at' => null,
            ...$extra,
        ]);
    }

    private function sessao(Task $task, User $user, int $seconds): void
    {
        WorkSession::create([
            'task_id' => $task->id,
            'user_id' => $user->id,
            'started_at' => now()->subSeconds($seconds + 7200),
            'ended_at' => now()->subSeconds(7200),
        ]);
    }

    private function export(User $user, string $format, bool $conversation = false): TestResponse
    {
        return $this->actingAsJwt($user)
            ->withHeader('X-Timezone', 'America/Sao_Paulo')
            ->get("/api/v1/projects/{$this->projeto->id}/export?format={$format}&conversation=".($conversation ? 1 : 0));
    }

    private function markdown(User $user, bool $conversation = false): string
    {
        return $this->export($user, 'md', $conversation)->assertOk()->getContent();
    }

    public function test_markdown_tem_capa_resumo_tarefas_por_situacao_e_marcos(): void
    {
        $response = $this->export($this->ana, 'md')->assertOk();
        $this->assertStringStartsWith('text/markdown', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="rumo-reforma-da-cozinha-2026-12-08.md"', $response->headers->get('Content-Disposition'));

        $md = $response->getContent();
        $this->assertStringContainsString("# Reforma da cozinha\n", $md);
        $this->assertStringContainsString('_Pessoas: Ana (dono), Bruno_', $md);
        // Duas etapas feitas e uma tarefa sem etapas por fazer: 2 de 3 partes
        $this->assertStringContainsString('- Progresso: 67%', $md);
        $this->assertStringContainsString('- 1 de 2 tarefas concluídas, 1 abertas', $md);
        // Prazo é dia sem hora: o fuso não o joga para o dia anterior
        $this->assertStringContainsString('- Prazo: 10/12/2026', $md);
        $this->assertStringContainsString("### A fazer (1)\n\n- Escolher o piso\n  - Com Bruno · prazo 09/12/2026", $md);
        $this->assertStringContainsString('### Concluídas (1)', $md);
        $this->assertStringContainsString('  - [x] Medir a pia (20min, difícil)', $md);
        $this->assertStringContainsString('  - Quem trabalhou: Ana 1h 00min, Bruno 30min', $md);
        $this->assertStringContainsString('## Marcos', $md);
        $this->assertStringContainsString('Concluída: Orçar a bancada', $md);
        $this->assertStringNotContainsString('Anexo: conversa', $md);
    }

    public function test_soma_por_pessoa_no_projeto_e_so_de_quem_exporta(): void
    {
        $this->assertStringContainsString('- Seu tempo no projeto: 1h 00min', $this->markdown($this->ana));
        $this->assertStringContainsString('- Seu tempo no projeto: 30min', $this->markdown($this->bruno));
        $this->assertStringContainsString('- Tempo gasto: 1h 30min', $this->markdown($this->bruno));
    }

    public function test_dificuldade_so_vai_para_quem_anota_a_dificuldade(): void
    {
        $md = $this->markdown($this->bruno);
        $this->assertStringNotContainsString('difícil', $md);
        $this->assertStringContainsString('  - [x] Medir a pia (20min)', $md);
    }

    public function test_word_e_um_docx_valido_com_o_texto_escapado(): void
    {
        $this->projeto->update(['title' => 'Cozinha <A&B> "nova"']);

        $response = $this->export($this->ana, 'docx')->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $response->headers->get('Content-Type'));

        $path = tempnam(sys_get_temp_dir(), 'teste-docx-');
        file_put_contents($path, $response->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        foreach (['[Content_Types].xml', '_rels/.rels', 'word/document.xml', 'word/styles.xml', 'word/_rels/document.xml.rels', 'docProps/core.xml'] as $part) {
            $xml = $zip->getFromName($part);
            $this->assertNotFalse($xml, $part);
            $this->assertTrue((new DOMDocument)->loadXML($xml), $part);
        }
        $document = $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($path);

        $this->assertStringContainsString('Cozinha &lt;A&amp;B&gt; &quot;nova&quot;', $document);
        $this->assertStringContainsString('Orçar a bancada', $document);
    }

    public function test_conversa_anexa_respeita_o_historico_de_quem_exporta(): void
    {
        Message::create(['project_id' => $this->projeto->id, 'user_id' => $this->ana->id, 'kind' => 'message', 'body' => 'Combinado antes', 'decided_at' => now(), 'decided_by' => $this->ana->id]);
        Carbon::setTestNow(now()->addHour());
        ProjectMember::create(['project_id' => $this->projeto->id, 'user_id' => $this->carla->id, 'sees_messages_since' => now()]);
        Carbon::setTestNow(now()->addMinute());
        Message::create(['project_id' => $this->projeto->id, 'user_id' => $this->ana->id, 'kind' => 'message', 'body' => 'Bem-vinda']);

        $carla = $this->markdown($this->carla, true);
        $this->assertStringContainsString('## Anexo: conversa', $carla);
        $this->assertStringContainsString('Ana: Bem-vinda', $carla);
        $this->assertStringNotContainsString('Combinado antes', $carla);

        $ana = $this->markdown($this->ana, true);
        $this->assertStringContainsString("## Decisões\n\n- Combinado antes — Ana, 08/12/2026", $ana);
        $this->assertStringContainsString('Ana: Combinado antes (decisão)', $ana);
    }

    public function test_texto_de_quem_escreveu_nao_vira_marcacao_no_markdown(): void
    {
        Message::create(['project_id' => $this->projeto->id, 'user_id' => $this->ana->id, 'kind' => 'message', 'body' => "# título falso\n<script>x</script>", 'decided_at' => now()]);

        $md = $this->markdown($this->ana);
        $this->assertStringContainsString('- \# título falso', $md);
        $this->assertStringContainsString('&lt;script>x&lt;/script>', $md);
        $this->assertStringNotContainsString('<script>', $md);
    }

    public function test_quem_esta_fora_recebe_404_e_formato_invalido_422(): void
    {
        $this->export($this->carla, 'md')->assertNotFound();
        $this->actingAsJwt($this->ana)->getJson("/api/v1/projects/{$this->projeto->id}/export?format=pdf")->assertUnprocessable();
    }

    public function test_exportacao_da_conta_leva_as_mensagens_da_pessoa(): void
    {
        Message::create(['project_id' => $this->projeto->id, 'user_id' => $this->bruno->id, 'kind' => 'message', 'body' => 'Minha']);
        Message::create(['project_id' => $this->projeto->id, 'user_id' => $this->bruno->id, 'kind' => 'message', 'body' => null, 'deleted_at' => now()]);
        Message::create(['project_id' => $this->projeto->id, 'user_id' => $this->ana->id, 'kind' => 'message', 'body' => 'Da Ana']);

        $messages = $this->actingAsJwt($this->bruno)->getJson('/api/v1/account/export')->assertOk()->json('messages');
        $this->assertCount(2, $messages);
        $this->assertSame(['Minha', null], array_column($messages, 'body'));
    }

    public function test_duracao_legivel(): void
    {
        $this->assertSame('menos de 1 min', ProjectReport::duration(59));
        $this->assertSame('45min', ProjectReport::duration(45 * 60));
        $this->assertSame('2h 05min', ProjectReport::duration(2 * 3600 + 5 * 60));
    }
}
