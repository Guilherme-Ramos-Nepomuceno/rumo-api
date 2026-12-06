<?php

namespace Tests\Feature;

use App\Llm\BreakdownClient;
use App\Models\LlmSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LlmProvidersTest extends TestCase
{
    use RefreshDatabase;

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
