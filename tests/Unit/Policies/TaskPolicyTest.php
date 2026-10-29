<?php

namespace Tests\Unit\Policies;

use App\Models\Task;
use App\Models\User;
use App\Policies\TaskPolicy;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\RefreshDatabaseInDependencyOrder;
use Tests\TestCase;

class TaskPolicyTest extends TestCase
{
    use RefreshDatabaseInDependencyOrder;

    private TaskPolicy $policy;

    private User $dono;

    private User $outro;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = new TaskPolicy();
        $this->dono = User::factory()->create();
        $this->outro = User::factory()->create();
        $this->task = Task::factory()->for($this->dono)->create();
    }

    public function test_gate_usa_a_task_policy(): void
    {
        $this->assertInstanceOf(TaskPolicy::class, Gate::getPolicyFor(Task::class));
    }

    public function test_dono_pode_ver_editar_e_excluir(): void
    {
        $this->assertTrue($this->policy->view($this->dono, $this->task));
        $this->assertTrue($this->policy->update($this->dono, $this->task));
        $this->assertTrue($this->policy->delete($this->dono, $this->task));
    }

    public function test_outro_usuario_nao_pode_ver_editar_nem_excluir(): void
    {
        $this->assertFalse($this->policy->view($this->outro, $this->task));
        $this->assertFalse($this->policy->update($this->outro, $this->task));
        $this->assertFalse($this->policy->delete($this->outro, $this->task));
    }

    public function test_gate_aplica_as_mesmas_regras(): void
    {
        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertTrue(Gate::forUser($this->dono)->allows($ability, $this->task), $ability);
            $this->assertTrue(Gate::forUser($this->outro)->denies($ability, $this->task), $ability);
        }
    }
}
