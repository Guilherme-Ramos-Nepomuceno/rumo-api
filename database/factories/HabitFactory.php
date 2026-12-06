<?php

namespace Database\Factories;

use App\Models\Habit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Hábito ativo, sem funil (PRD-004, fase 4).
 *
 * @extends Factory<Habit>
 */
class HabitFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'title' => fake()->sentence(3),
            'start_date' => now()->toDateString(),
        ];
    }

    public function paused(): static
    {
        return $this->state(fn () => ['paused_at' => now()]);
    }
}
