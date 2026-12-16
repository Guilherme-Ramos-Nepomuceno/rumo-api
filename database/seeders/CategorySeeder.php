<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * Roda a cada start do container: só procura entre as categorias do
     * sistema, para nunca transformar uma categoria de usuário com o mesmo
     * nome em categoria do sistema.
     */
    public function run(): void
    {
        $defaultCategories = [
            ['label' => 'Estudo', 'icon' => 'book', 'color' => '#3B82F6'],
            ['label' => 'Trabalho', 'icon' => 'briefcase', 'color' => '#10B981'],
            ['label' => 'Pessoal', 'icon' => 'user', 'color' => '#F59E0B'],
            ['label' => 'Saúde', 'icon' => 'heart', 'color' => '#EF4444'],
            // Destino das tarefas quando o usuário exclui a categoria delas
            ['label' => Category::FALLBACK_LABEL, 'icon' => 'tag', 'color' => '#6B7280'],
        ];

        foreach ($defaultCategories as $category) {
            Category::firstOrCreate(
                ['label' => $category['label'], 'is_system' => true, 'user_id' => null],
                $category
            );
        }
    }
}
