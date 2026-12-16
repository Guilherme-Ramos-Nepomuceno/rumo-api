<?php

namespace Tests\Unit\Policies;

use App\Models\Task;
use App\Models\User;
use App\Policies\TaskPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class TaskPolicyTest extends TestCase
{
    use RefreshDatabase;

    private TaskPolicy $policy;

    private User $dono;

    private User $outro;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = new TaskPolicy;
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
        $this->assertTrue($this->policy->view($this->dono, $this->task)->allowed());
        $this->assertTrue($this->policy->update($this->dono, $this->task)->allowed());
        $this->assertTrue($this->policy->delete($this->dono, $this->task)->allowed());
    }

    /** Quem está fora recebe 404, não 403: a API não confirma que a tarefa existe (ADR-026). */
    public function test_outro_usuario_nao_pode_ver_editar_nem_excluir(): void
    {
        foreach (['view', 'update', 'delete'] as $ability) {
            $response = $this->policy->{$ability}($this->outro, $this->task);
            $this->assertTrue($response->denied(), $ability);
            $this->assertSame(404, $response->status(), $ability);
        }
    }

    public function test_gate_aplica_as_mesmas_regras(): void
    {
        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertTrue(Gate::forUser($this->dono)->allows($ability, $this->task), $ability);
            $this->assertTrue(Gate::forUser($this->outro)->denies($ability, $this->task), $ability);
        }
    }
}
