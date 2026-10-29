<?php

namespace Tests\Unit\Policies;

use App\Models\Category;
use App\Models\User;
use App\Policies\CategoryPolicy;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\RefreshDatabaseInDependencyOrder;
use Tests\TestCase;

class CategoryPolicyTest extends TestCase
{
    use RefreshDatabaseInDependencyOrder;

    private CategoryPolicy $policy;

    private User $dono;

    private User $outro;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = new CategoryPolicy();
        $this->dono = User::factory()->create();
        $this->outro = User::factory()->create();
    }

    public function test_gate_usa_a_category_policy(): void
    {
        $this->assertInstanceOf(CategoryPolicy::class, Gate::getPolicyFor(Category::class));
    }

    public function test_dono_pode_ver_editar_e_excluir_sua_categoria(): void
    {
        $category = Category::factory()->for($this->dono)->create();

        $this->assertTrue($this->policy->view($this->dono, $category));
        $this->assertTrue($this->policy->update($this->dono, $category));
        $this->assertTrue($this->policy->delete($this->dono, $category));
    }

    public function test_outro_usuario_nao_pode_ver_editar_nem_excluir(): void
    {
        $category = Category::factory()->for($this->dono)->create();

        $this->assertFalse($this->policy->view($this->outro, $category));
        $this->assertFalse($this->policy->update($this->outro, $category));
        $this->assertFalse($this->policy->delete($this->outro, $category));
    }

    public function test_categoria_do_sistema_e_visivel_mas_imutavel_para_todos(): void
    {
        $system = Category::factory()->system()->create();

        foreach ([$this->dono, $this->outro] as $user) {
            $this->assertTrue($this->policy->view($user, $system));
            $this->assertFalse($this->policy->update($user, $system));
            $this->assertFalse($this->policy->delete($user, $system));
        }
    }

    public function test_categoria_marcada_como_sistema_nao_pode_ser_alterada_nem_pelo_dono(): void
    {
        $category = Category::factory()->for($this->dono)->create(['is_system' => true]);

        $this->assertTrue($this->policy->view($this->dono, $category));
        $this->assertFalse($this->policy->update($this->dono, $category));
        $this->assertFalse($this->policy->delete($this->dono, $category));
    }
}
