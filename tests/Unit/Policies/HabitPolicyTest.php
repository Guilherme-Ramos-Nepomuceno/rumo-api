<?php

namespace Tests\Unit\Policies;

use App\Models\Habit;
use App\Models\User;
use App\Policies\HabitPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class HabitPolicyTest extends TestCase
{
    use RefreshDatabase;

    private HabitPolicy $policy;

    private User $dono;

    private User $outro;

    private Habit $habit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = new HabitPolicy;
        $this->dono = User::factory()->create();
        $this->outro = User::factory()->create();
        $this->habit = Habit::factory()->for($this->dono)->create();
    }

    public function test_gate_usa_a_habit_policy(): void
    {
        $this->assertInstanceOf(HabitPolicy::class, Gate::getPolicyFor(Habit::class));
    }

    public function test_dono_pode_ver_editar_e_excluir(): void
    {
        $this->assertTrue($this->policy->view($this->dono, $this->habit));
        $this->assertTrue($this->policy->update($this->dono, $this->habit));
        $this->assertTrue($this->policy->delete($this->dono, $this->habit));
    }

    public function test_outro_usuario_nao_pode_nada(): void
    {
        $this->assertFalse($this->policy->view($this->outro, $this->habit));
        $this->assertFalse($this->policy->update($this->outro, $this->habit));
        $this->assertFalse($this->policy->delete($this->outro, $this->habit));
    }
}
