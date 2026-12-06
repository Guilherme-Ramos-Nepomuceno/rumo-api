<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationsTest extends TestCase
{
    public function test_migrations_rodam_do_zero_na_ordem_padrao(): void
    {
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());

        $this->assertTrue(Schema::hasTable('tasks'));
        $this->assertTrue(Schema::hasTable('subtasks'));
        $this->assertTrue(Schema::hasTable('categories'));
        $this->assertTrue(Schema::hasTable('objectives'));
        $this->assertTrue(Schema::hasTable('habits'));
        $this->assertTrue(Schema::hasTable('habit_checkins'));
        $this->assertTrue(Schema::hasTable('automaticity_assessments'));
        $this->assertTrue(Schema::hasTable('energy_checkins'));
        $this->assertTrue(Schema::hasColumn('tasks', 'habit_id'));
    }

    public function test_datas_da_tarefa_sao_opcionais_no_schema_final(): void
    {
        Artisan::call('migrate', ['--force' => true]);

        $columns = collect(Schema::getColumns('tasks'))->keyBy('name');

        $this->assertTrue($columns['start_date']['nullable']);
        $this->assertTrue($columns['end_date']['nullable']);
    }

    public function test_rollback_completo_e_nova_migracao_funcionam(): void
    {
        Artisan::call('migrate', ['--force' => true]);

        $this->assertSame(0, Artisan::call('migrate:reset', ['--force' => true]), Artisan::output());
        $this->assertFalse(Schema::hasTable('tasks'));

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->assertTrue(Schema::hasTable('tasks'));
    }
}
