<?php

namespace Tests\Feature;

use App\Models\ProjectMember;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A migração das contas prontas para time (ADR-026): quem criou cada projeto vira dono dele. */
class ContasProntasParaTimeMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_07_140000_contas_prontas_para_time.php');
    }

    public function test_quem_criou_cada_projeto_vira_dono(): void
    {
        $migration = $this->migration();
        $migration->down();
        $this->assertFalse(Schema::hasTable('project_members'));

        $ana = User::factory()->create();
        $bruno = User::factory()->create();
        $projects = [];
        foreach ([$ana, $ana, $bruno] as $user) {
            $id = (string) Str::uuid();
            DB::table('projects')->insert(['id' => $id, 'user_id' => $user->id, 'title' => 'P', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            $projects[$id] = $user->id;
        }

        $migration->up();

        $this->assertSame(3, ProjectMember::count());
        foreach ($projects as $projectId => $userId) {
            $this->assertSame(ProjectMember::OWNER, ProjectMember::where('project_id', $projectId)->where('user_id', $userId)->value('role'));
        }
        $this->assertTrue(Schema::hasTable('email_codes'));
        $this->assertTrue(Schema::hasTable('notices'));
    }
}
