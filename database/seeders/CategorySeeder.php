<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $defaultCategories = [
            ['label' => 'Estudo', 'icon' => 'book', 'color' => '#3B82F6', 'is_system' => true],
            ['label' => 'Trabalho', 'icon' => 'briefcase', 'color' => '#10B981', 'is_system' => true],
            ['label' => 'Pessoal', 'icon' => 'user', 'color' => '#F59E0B', 'is_system' => true],
            ['label' => 'Saúde', 'icon' => 'heart', 'color' => '#EF4444', 'is_system' => true],
        ];

        foreach ($defaultCategories as $category) {
            Category::updateOrCreate(['label' => $category['label']], $category);
        }
    }
}
