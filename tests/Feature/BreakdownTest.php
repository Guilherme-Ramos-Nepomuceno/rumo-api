<?php

namespace Tests\Feature;

use App\Llm\BreakdownClient;
use App\Models\Category;
use App\Models\LlmSetting;
use App\Models\LlmUsage;
use App\Models\Task;
use App\Models\User;
use App\Tasks\BreakdownService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BreakdownTest extends TestCase
{
    use RefreshDatabase;

    private User $eu;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00', config('app.user_timezone')));
        $this->eu = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function comChave(string $model = 'claude-haiku-5-5', string $key = 'sk-teste-123'): void
    {
        LlmSetting::create([
            'user_id' => $this->eu->id,
            'provider' => 'anthropic',
            'model' => $model,
            'api_key_encrypted' => Crypt::encryptString($key),
        ]);
    }

    private function respostaDoModelo(array $items): array
    {
        return [
            'content' => [['type' => 'tool_use', 'name' => BreakdownClient::TOOL_NAME, 'input' => ['items' => $items]]],
            'usage' => ['input_tokens' => 120, 'output_tokens' => 80],
        ];
    }

    public function test_sem_chave_usa_templates_da_categoria(): void
    {
        $treino = Category::create(['user_id' => $this->eu->id, 'label' => 'Treino']);

        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/tasks/breakdown', ['title' => 'Treinar', 'category_id' => $treino->id])
            ->assertOk()
            ->assertJsonPath('source', 'template')
            ->assertJsonPath('limit_reached', false)
            ->assertJsonPath('items.0.title', 'Aquecer por 5 minutos');
    }

    public function test_estimativa_pert_e_aplicada_por_item(): void
    {
        $response = $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/tasks/breakdown', ['title' => 'Estudar'])
            ->assertOk();

        // Primeiro item do template genérico: (3 + 4×5 + 10) / 6 = 5,5 → 6
        $this->assertSame(6, $response->json('items.0.estimate_minutes'));
        $this->assertFalse($response->json('items.0.needs_review'));
    }

    public function test_subtarefa_acima_de_25_minutos_vai_para_revisao_sem_ser_descartada(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->respostaDoModelo([
            ['title' => 'Montar o cenário', 'done_criteria' => 'Cenário pronto', 'minutes_optimistic' => 20, 'minutes_likely' => 30, 'minutes_pessimistic' => 50],
        ]))]);
        $this->comChave();

        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/tasks/breakdown', ['title' => 'Gravar vídeo'])
            ->assertOk()
            ->assertJsonPath('source', 'llm')
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.needs_review', true);
    }

    public function test_llm_registra_uso_e_a_chave_nao_aparece_na_resposta(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->respostaDoModelo([
            ['title' => 'Abrir o arquivo', 'done_criteria' => 'Arquivo aberto no editor', 'minutes_optimistic' => 2, 'minutes_likely' => 3, 'minutes_pessimistic' => 5],
        ]))]);
        $this->comChave('claude-sonnet-5-5', 'sk-secreta-999');

        $response = $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/tasks/breakdown', ['title' => 'Revisar'])
            ->assertOk()
            ->assertJsonPath('source', 'llm');

        $this->assertStringNotContainsString('sk-secreta-999', $response->getContent());

        Http::assertSent(fn ($request) => $request->hasHeader('x-api-key', 'sk-secreta-999')
            && $request['model'] === 'claude-sonnet-5-5'
            && $request['tool_choice']['name'] === BreakdownClient::TOOL_NAME);

        $this->assertSame(1, LlmUsage::where('user_id', $this->eu->id)->count());
        $this->assertSame(120, LlmUsage::first()->input_tokens);
    }

    public function test_falha_do_provedor_cai_nos_templates(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'boom'], 500)]);
        $this->comChave();

        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/tasks/breakdown', ['title' => 'Estudar'])
            ->assertOk()
            ->assertJsonPath('source', 'template');
    }

    public function test_limite_diario_do_llm_usa_templates_e_avisa(): void
    {
        config(['rumo.llm.daily_limit' => 1]);
        Http::fake(['api.anthropic.com/*' => Http::response($this->respostaDoModelo([
            ['title' => 'Passo único', 'done_criteria' => 'Feito', 'minutes_optimistic' => 2, 'minutes_likely' => 3, 'minutes_pessimistic' => 4],
        ]))]);
        $this->comChave();

        $this->actingAsJwt($this->eu)->postJson('/api/v1/tasks/breakdown', ['title' => 'Primeira'])->assertJsonPath('source', 'llm');

        $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/tasks/breakdown', ['title' => 'Segunda'])
            ->assertOk()
            ->assertJsonPath('source', 'template')
            ->assertJsonPath('limit_reached', true);

        Http::assertSentCount(1);
    }

    public function test_historico_de_tarefas_corrige_a_estimativa(): void
    {
        $categoria = Category::create(['user_id' => $this->eu->id, 'label' => 'Estudo']);

        // Sempre levam o dobro do estimado: fator 2,0
        foreach ([10, 20, 30] as $estimado) {
            Task::factory()->create([
                'user_id' => $this->eu->id, 'category_id' => $categoria->id, 'status' => 'completed',
                'estimated_time' => $estimado, 'elapsed_time' => $estimado * 2, 'completed_at' => now(),
            ]);
        }

        $hint = app(BreakdownService::class)->estimationHint($this->eu, $categoria->id);

        $this->assertSame(3, $hint['sample_size']);
        $this->assertEqualsWithDelta(2.0, $hint['factor'], 0.0001);

        $response = $this->actingAsJwt($this->eu)
            ->postJson('/api/v1/tasks/breakdown', ['title' => 'Ler', 'category_id' => $categoria->id])
            ->assertOk();

        // Primeiro item do template de Estudo: PERT (10 + 4×15 + 25)/6 = 15,8 × 2 → 32
        $this->assertSame(32, $response->json('items.0.estimate_minutes'));
    }

    public function test_chave_e_modelo_so_aceitam_modelos_da_lista_e_nunca_voltam(): void
    {
        $this->actingAsJwt($this->eu)
            ->putJson('/api/v1/settings/llm', ['provider' => 'anthropic', 'model' => 'modelo-inventado', 'api_key' => 'sk-x'])
            ->assertUnprocessable();

        $this->actingAsJwt($this->eu)
            ->putJson('/api/v1/settings/llm', ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key' => 'sk-minha-chave'])
            ->assertOk()
            ->assertJsonPath('has_key', true)
            ->assertJsonPath('model', 'claude-opus-5-5')
            ->assertJsonMissingPath('api_key')
            ->assertJsonMissingPath('api_key_encrypted');

        $this->assertStringNotContainsString('sk-minha-chave', LlmSetting::first()->api_key_encrypted);

        $this->actingAsJwt($this->eu)
            ->getJson('/api/v1/settings/llm')
            ->assertOk()
            ->assertJsonPath('has_key', true)
            ->assertJsonMissingPath('api_key_encrypted');
    }

    public function test_atualizar_sem_chave_mantem_a_atual_e_chave_vazia_remove(): void
    {
        $this->actingAsJwt($this->eu)->putJson('/api/v1/settings/llm', ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'api_key' => 'sk-1'])->assertOk();

        $this->actingAsJwt($this->eu)->putJson('/api/v1/settings/llm', ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'])
            ->assertJsonPath('has_key', true);

        $this->actingAsJwt($this->eu)->putJson('/api/v1/settings/llm', ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'api_key' => ''])
            ->assertJsonPath('has_key', false);
    }
}
