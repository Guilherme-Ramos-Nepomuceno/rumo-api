<?php

namespace Database\Seeders;

use App\Models\User;
use Database\Seeders\Demo\BuildHabitsDemo;
use Database\Seeders\Demo\DemoBuilder;
use Database\Seeders\Demo\GeneralDemo;
use Database\Seeders\Demo\HealthDemo;
use Database\Seeders\Demo\StudyDemo;
use Database\Seeders\Demo\WorkDemo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Pessoas de demonstração com dados prontos: uma com a área Geral e uma por área de foco.
 *
 *   docker exec rumo-api-app-1 php artisan db:seed --class=DemoSeeder
 *
 * Rodar de novo apaga e recria só estas pessoas (pelo e-mail), com as datas
 * relativas ao dia de hoje. Não roda no start do container (docker/entrypoint.sh).
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'Rumo@Demo2026';

    /** e-mail => [perfil, nome, áreas] */
    public const PEOPLE = [
        'geral@rumo.test'    => [GeneralDemo::class, 'Demo Geral', ['general']],
        'saude@rumo.test'    => [HealthDemo::class, 'Demo Saúde', ['health']],
        'trabalho@rumo.test' => [WorkDemo::class, 'Demo Trabalho', ['work']],
        'estudo@rumo.test'   => [StudyDemo::class, 'Demo Estudo', ['study']],
        'habitos@rumo.test'  => [BuildHabitsDemo::class, 'Demo Hábitos', ['habits']],
    ];

    public function run(): void
    {
        if (app()->isProduction() && ! $this->command->confirm('Ambiente de produção. Criar as pessoas de demonstração mesmo assim?', false)) {
            return;
        }

        // As categorias do sistema precisam existir antes
        $this->call(CategorySeeder::class);

        foreach (self::PEOPLE as $email => [$profile, $name, $areas]) {
            DB::transaction(function () use ($email, $profile, $name, $areas) {
                User::where('email', $email)->delete();
                (new $profile)(DemoBuilder::person($name, $email, self::PASSWORD, $areas));
            });
            $this->command?->line("  {$email}  ({$name})");
        }

        $this->command?->info('Senha de todas: '.self::PASSWORD);
    }
}
