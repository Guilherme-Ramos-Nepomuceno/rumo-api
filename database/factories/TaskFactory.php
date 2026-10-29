<?php

namespace Database\Factories;

use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    public function definition(): array
    {
        $start = fake()->dateTimeBetween('-1 week', '+1 week');

        return [
            'user_id' => User::factory(),
            'category_id' => null,
            'title' => fake()->sentence(3),
            'description' => fake()->optional()->sentence(),
            'status' => 'pending',
            'expected_difficulty' => 'medium',
            'expected_satisfaction' => 3,
            'progress' => 0,
            'order' => 0,
            'start_date' => $start,
            'end_date' => (clone $start)->modify('+1 day'),
            'estimated_time' => 3600,
            'elapsed_time' => 0,
            'is_periodic' => false,
            'periodic_value' => null,
            'periodic_unit' => null,
            'current_subtask_index' => 0,
            'completed_at' => null,
        ];
    }

    public function completed(): static
    {
        return $this->state(fn () => [
            'status' => 'completed',
            'progress' => 100,
            'completed_at' => now(),
            'actual_difficulty' => 'easy',
            'actual_satisfaction' => 4,
        ]);
    }

    /**
     * Tarefa periódica: repete a cada $value $unit (days|weeks|months).
     */
    public function periodic(int $value = 1, string $unit = 'days'): static
    {
        return $this->state(fn () => [
            'is_periodic' => true,
            'periodic_value' => $value,
            'periodic_unit' => $unit,
        ]);
    }
}
