<?php

use App\Models\Category;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            // Físico, mental, social ou recuperação: dá a cor e agrupa as categorias
            $table->string('quadrant', 16)->nullable();
        });

        // Categorias que já existem ganham um palpite. As marcadas como
        // recuperação ficam em recuperação; um palpite de recuperação também
        // marca is_recovery, para o quadrante e a Estamina dizerem o mesmo.
        DB::table('categories')->orderBy('id')->chunk(200, function ($rows) {
            foreach ($rows as $row) {
                $quadrant = $row->is_recovery ? 'recovery' : Category::guessQuadrant($row->label, $row->icon);
                DB::table('categories')->where('id', $row->id)->update([
                    'quadrant' => $quadrant,
                    'is_recovery' => $quadrant === 'recovery',
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('quadrant');
        });
    }
};
