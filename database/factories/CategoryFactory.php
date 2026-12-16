<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'label' => fake()->unique()->word(),
            'icon' => 'tag',
            'color' => fake()->hexColor(),
            'is_system' => false,
        ];
    }

    /**
     * Categoria do sistema (sem dono, visível para todos).
     */
    public function system(): static
    {
        return $this->state(fn () => [
            'user_id' => null,
            'is_system' => true,
        ]);
    }
}
