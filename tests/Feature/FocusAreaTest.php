<?php

namespace Tests\Feature;

use App\FocusAreas\FocusAreaCatalog;
use App\Models\Category;
use App\Models\Counter;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Áreas de foco (ADR-009, PRD-001 fase 3). */
class FocusAreaTest extends TestCase
{
    use RefreshDatabase;

    private User $nova;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Estudo', 'Trabalho', 'Pessoal', 'Saúde', Category::FALLBACK_LABEL] as $label) {
            Category::create(['label' => $label, 'icon' => 'tag', 'color' => '#6B7280', 'is_system' => true, 'user_id' => null]);
        }
        $this->nova = User::factory()->create(['onboarded_at' => null]);
    }

    private function labels(User $user): array
    {
        $res = $this->actingAsJwt($user)->getJson('/api/v1/categories')->assertOk();

        return collect($res->json('data'))->pluck('label')->sort()->values()->all();
    }

    public function test_conta_nova_ainda_nao_escolheu_e_ve_tudo(): void
    {
        $this->actingAsJwt($this->nova)
            ->getJson('/api/v1/focus-areas')
            ->assertOk()
            ->assertJsonPath('onboarded', false)
            ->assertJsonPath('areas', [])
            ->assertJsonPath('active', ['general'])
            // Cinco áreas: "Criar hábitos" e "Largar um hábito" viraram "Hábitos" (PRD-004, fase 6)
            ->assertJsonCount(5, 'catalog')
            ->assertJsonMissingPath('modules')
            ->assertJsonMissingPath('catalog.0.modules')
            ->assertJsonMissingPath('catalog.0.home');
    }

    public function test_escolher_saude_cria_as_categorias_e_marca_a_escolha(): void
    {
        $this->actingAsJwt($this->nova)
            ->putJson('/api/v1/focus-areas', ['areas' => ['health'], 'skip_categories' => ['Sono']])
            ->assertOk()
            ->assertJsonPath('onboarded', true)
            ->assertJsonPath('areas', ['health'])
            ->assertJsonPath('created_categories', ['Treino', 'Alimentação']);

        $treino = Category::where('user_id', $this->nova->id)->where('label', 'Treino')->first();
        $this->assertSame('physical', $treino->quadrant);
        $this->assertSame('Dumbbell', $treino->icon);
        // Água não é categoria: é um contador no Início, ainda sem meta (ADR-013)
        $agua = Counter::where('user_id', $this->nova->id)->sole();
        $this->assertSame(['water', 'Água', true, null], [$agua->kind, $agua->label, $agua->enabled, $agua->daily_goal]);
    }

    public function test_saude_ve_so_as_categorias_do_sistema_da_area_e_outros(): void
    {
        $this->actingAsJwt($this->nova)->putJson('/api/v1/focus-areas', ['areas' => ['health']])->assertOk();

        $this->assertSame(
            ['Alimentação', 'Outros', 'Saúde', 'Sono', 'Treino'],
            $this->labels($this->nova->fresh()),
        );
    }

    public function test_categoria_do_sistema_com_tarefa_continua_visivel(): void
    {
        $this->actingAsJwt($this->nova)->putJson('/api/v1/focus-areas', ['areas' => ['health']])->assertOk();
        $trabalho = Category::where('is_system', true)->where('label', 'Trabalho')->first();
        Task::factory()->create(['user_id' => $this->nova->id, 'category_id' => $trabalho->id]);

        $this->assertContains('Trabalho', $this->labels($this->nova->fresh()));
    }

    public function test_adicionar_area_nao_duplica_e_remover_nao_apaga(): void
    {
        $this->actingAsJwt($this->nova)->putJson('/api/v1/focus-areas', ['areas' => ['health']])->assertOk();
        // Categoria com o mesmo nome, escrita de outro jeito, já existe
        Category::create(['user_id' => $this->nova->id, 'label' => 'projetos', 'icon' => 'Folder', 'color' => '#000']);

        $this->actingAsJwt($this->nova)
            ->putJson('/api/v1/focus-areas', ['areas' => ['health', 'work']])
            ->assertOk()
            ->assertJsonPath('created_categories', ['Reuniões', 'Administrativo']);

        $antes = Category::where('user_id', $this->nova->id)->count();
        $this->actingAsJwt($this->nova)
            ->putJson('/api/v1/focus-areas', ['areas' => ['work']])
            ->assertOk()
            ->assertJsonPath('created_categories', []);
        $this->assertSame($antes, Category::where('user_id', $this->nova->id)->count());
    }

    public function test_remover_a_area_desliga_o_contador_e_voltar_liga_de_novo_sem_perder_a_configuracao(): void
    {
        $this->actingAsJwt($this->nova)->putJson('/api/v1/focus-areas', ['areas' => ['health', 'study']])->assertOk();
        $this->assertSame(['reading', 'water'], Counter::where('user_id', $this->nova->id)->orderBy('kind')->pluck('kind')->all());

        $agua = Counter::where('user_id', $this->nova->id)->where('kind', 'water')->sole();
        $agua->update(['measure' => 'ml', 'step' => 500, 'daily_goal' => 4000]);

        $this->actingAsJwt($this->nova)->putJson('/api/v1/focus-areas', ['areas' => ['study']])->assertOk();
        $this->assertFalse($agua->fresh()->enabled);

        $this->actingAsJwt($this->nova)->putJson('/api/v1/focus-areas', ['areas' => ['study', 'health']])->assertOk();
        $agua->refresh();
        $this->assertTrue($agua->enabled);
        $this->assertSame(4000, $agua->daily_goal);
        $this->assertSame(2, Counter::where('user_id', $this->nova->id)->count());
    }

    public function test_catalogo_diz_os_contadores_de_cada_area(): void
    {
        $catalog = collect($this->actingAsJwt($this->nova)->getJson('/api/v1/focus-areas')->json('catalog'))->keyBy('key');

        $this->assertSame(['Água'], $catalog['health']['counters']);
        $this->assertSame(['Leitura'], $catalog['study']['counters']);
        $this->assertSame([], $catalog['work']['counters']);
    }

    public function test_pular_vale_geral(): void
    {
        $this->actingAsJwt($this->nova)
            ->putJson('/api/v1/focus-areas', ['areas' => ['general']])
            ->assertOk()
            ->assertJsonPath('created_categories', []);

        $this->assertContains('Pessoal', $this->labels($this->nova->fresh()));
    }

    public function test_area_invalida_repetida_ou_vazia_e_recusada(): void
    {
        $this->actingAsJwt($this->nova)->putJson('/api/v1/focus-areas', ['areas' => ['fitness']])->assertUnprocessable();
        $this->actingAsJwt($this->nova)->putJson('/api/v1/focus-areas', ['areas' => ['work', 'work']])->assertUnprocessable();
        $this->actingAsJwt($this->nova)->putJson('/api/v1/focus-areas', ['areas' => []])->assertUnprocessable();
    }

    public function test_conta_que_ja_existia_entra_como_geral_sem_a_primeira_tela(): void
    {
        $antiga = User::factory()->create(['onboarded_at' => now()]);

        $this->actingAsJwt($antiga)
            ->getJson('/api/v1/focus-areas')
            ->assertOk()
            ->assertJsonPath('onboarded', true)
            ->assertJsonPath('active', ['general']);
    }

    public function test_campos_por_area_nao_sao_mais_aceitos_e_o_gravado_fica(): void
    {
        // PRD-004, fase 6: o formulário é o mesmo para qualquer área
        $criada = $this->actingAsJwt($this->nova)
            ->postJson('/api/v1/tasks', [
                'title' => 'Relatório mensal',
                'start_date' => '2026-11-23',
                'end_date' => '2026-11-23',
                'deliverable' => 'PDF com os números',
                'recipient_email' => 'não é e-mail',
                'tags' => ['Cálculo'],
                'subtasks' => [['title' => 'Supino', 'estimated_time' => 0, 'sets' => 3, 'load' => '20 kg']],
            ])
            ->assertCreated()
            ->assertJsonPath('data.deliverable', null)
            ->assertJsonPath('data.recipient_email', null)
            ->assertJsonPath('data.subtasks.0.sets', null)
            ->json('data');

        // Tarefa antiga com os campos: editar sem eles não apaga o que já estava gravado
        $task = Task::findOrFail($criada['id']);
        $task->forceFill(['deliverable' => 'PDF', 'tags' => ['Inglês']])->save();
        $task->subtasks()->first()->forceFill(['sets' => 3])->save();

        $this->actingAsJwt($this->nova)
            ->putJson("/api/v1/tasks/{$task->id}", [
                'title' => 'Relatório de dezembro',
                'deliverable' => null,
                'subtasks' => [['id' => $criada['subtasks'][0]['id'], 'title' => 'Supino', 'estimated_time' => 0]],
            ])
            ->assertOk()
            ->assertJsonPath('data.deliverable', 'PDF')
            ->assertJsonPath('data.tags', ['Inglês'])
            ->assertJsonPath('data.subtasks.0.sets', 3);
    }

    public function test_categorias_a_criar_comparam_sem_acento(): void
    {
        $this->assertSame([], array_column(FocusAreaCatalog::categoriesToCreate(['health'], ['agua', 'TREINO', 'Alimentacao', 'sono']), 'label'));
    }

    public function test_areas_de_habito_viram_uma_so_na_migracao(): void
    {
        $migration = require database_path('migrations/2026_12_03_130000_junta_areas_de_habito.php');
        $quem = User::factory()->create();
        DB::table('users')->where('id', $quem->id)->update(['focus_areas' => json_encode(['quit_habit', 'work', 'build_habits'])]);

        $migration->up();

        $this->assertSame(['habits', 'work'], $quem->fresh()->focus_areas);
        $this->actingAsJwt($this->nova)->putJson('/api/v1/focus-areas', ['areas' => ['quit_habit']])->assertUnprocessable();
    }
}
