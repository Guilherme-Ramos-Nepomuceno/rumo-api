<?php

namespace Tests\Feature;

use App\Llm\BreakdownClient;
use App\Llm\ProviderModels;
use App\Models\LlmSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class LlmProvidersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * ADR-022: a chave da pessoa nunca vai na URL do Gemini. A URL aparece em
     * mensagens de erro (o cURL a põe inteira no erro de rede) e, por elas, no log.
     */
    public function test_chave_do_gemini_vai_no_cabecalho_e_nunca_na_url(): void
    {
        Http::fake(fn (Request $request) => str_ends_with($request->url(), ':generateContent')
            ? Http::response(['candidates' => [['content' => ['parts' => [['functionCall' => [
                'name' => BreakdownClient::TOOL_NAME,
                'args' => ['items' => [['title' => 'Abrir', 'done_criteria' => 'Aberto', 'minutes_optimistic' => 1, 'minutes_likely' => 2, 'minutes_pessimistic' => 3]]],
            ]]]]]]], 200)
            : Http::response(['models' => []], 200));

        $client = app(BreakdownClient::class);
        $client->breakdown('gem-secreta', 'gemini-2.5-flash', ['title' => 'Tarefa'], 'gemini');
        $client->listModels('gem-secreta', 'gemini');

        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'gem-secreta'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/models/gemini-2.5-flash:generateContent')
            && $request->hasHeader('x-goog-api-key', 'gem-secreta'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1beta/models')
            && $request->hasHeader('x-goog-api-key', 'gem-secreta'));
    }

    /**
     * ADR-022: falha do provedor vai para o log só com o tipo do erro e o status,
     * nunca com a mensagem, que pode trazer a URL e a chave.
     */
    public function test_falha_do_provedor_vai_para_o_log_sem_a_mensagem(): void
    {
        Cache::flush();
        $user = User::factory()->create();
        LlmSetting::create([
            'user_id' => $user->id,
            'provider' => 'gemini',
            'model' => 'gemini-2.5-flash',
            'api_key_encrypted' => Crypt::encryptString('gem-secreta'),
        ]);
        Log::spy();
        Http::fake(['*' => Http::failedConnection('cURL error 28: timed out for https://exemplo.com/models?key=gem-secreta')]);

        app(ProviderModels::class)->refresh((string) $user->id, 'gemini', 'gem-secreta');
        $this->actingAsJwt($user)
            ->postJson('/api/v1/tasks/breakdown', ['title' => 'Estudar'])
            ->assertOk()
            ->assertJsonPath('source', 'template');

        foreach (['llm models fallback', 'breakdown fallback'] as $mensagem) {
            Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $message === $mensagem
                && $context['error'] === ConnectionException::class
                && !str_contains((string) json_encode($context), 'gem-secreta'))->once();
        }
    }

    public function test_gemini_and_openai_clients_parse_structured_breakdown(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'functionCall' => [
                                'name' => 'submit_breakdown',
                                'args' => [
                                    'items' => [[
                                        'title' => 'Abrir arquivo',
                                        'done_criteria' => 'Arquivo aberto',
                                        'minutes_optimistic' => 5,
                                        'minutes_likely' => 10,
                                        'minutes_pessimistic' => 15,
                                    ]],
                                ],
                            ],
                        ]],
                    ],
                ]],
                'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 20],
            ], 200),
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'tool_calls' => [[
                            'function' => [
                                'name' => 'submit_breakdown',
                                'arguments' => json_encode([
                                    'items' => [[
                                        'title' => 'Escrever rascunho',
                                        'done_criteria' => 'Rascunho salvo',
                                        'minutes_optimistic' => 10,
                                        'minutes_likely' => 15,
                                        'minutes_pessimistic' => 20,
                                    ]],
                                ]),
                            ],
                        ]],
                    ],
                ]],
                'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 24],
            ], 200),
        ]);

        $client = app(BreakdownClient::class);

        $gemini = $client->breakdown('gem-key', 'gemini-2.5-flash', ['title' => 'Tarefa'], 'gemini');
        $this->assertSame('Abrir arquivo', $gemini['items'][0]['title']);
        $this->assertSame(10, $gemini['input_tokens']);

        $openai = $client->breakdown('oai-key', 'gpt-4o-mini', ['title' => 'Tarefa'], 'openai');
        $this->assertSame('Escrever rascunho', $openai['items'][0]['title']);
        $this->assertSame(24, $openai['output_tokens']);
    }

    public function test_saving_key_fetches_and_caches_dynamic_models_and_falls_back_on_error(): void
    {
        Cache::flush();
        $user = User::factory()->create();

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models*' => Http::response([
                'models' => [
                    ['name' => 'models/gemini-2.5-flash-exp', 'supportedGenerationMethods' => ['generateContent']],
                    ['name' => 'models/embedding-001', 'supportedGenerationMethods' => ['embedContent']],
                ],
            ], 200),
        ]);

        $res = $this->actingAsJwt($user)->putJson('/api/v1/settings/llm', [
            'provider' => 'gemini',
            'model'    => 'gemini-2.5-flash-exp',
            'api_key'  => 'my-gem-key',
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('provider', 'gemini')
            ->assertJsonPath('model', 'gemini-2.5-flash-exp')
            ->assertJsonPath('providers.gemini.models.0', 'gemini-2.5-flash-exp');

        // Fallback para a lista fixa quando a busca falha
        Http::fake([
            'https://api.openai.com/v1/models' => Http::response([], 500),
        ]);

        $fallback = $this->actingAsJwt($user)->putJson('/api/v1/settings/llm', [
            'provider' => 'openai',
            'model'    => 'gpt-4o-mini',
            'api_key'  => 'my-oai-key',
        ]);

        $fallback->assertStatus(200)
            ->assertJsonPath('provider', 'openai')
            ->assertJsonPath('providers.openai.models.0', 'gpt-4o-mini');
    }
}
