<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pesos e limiares do modelo de carga, por usuário. Sem linha = padrão global (App\Stamina\StaminaSettings::DEFAULTS)
        Schema::create('stamina_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users')->onDelete('cascade');
            $table->decimal('weight_mental', 4, 2)->default(0.70);
            $table->decimal('weight_physical', 4, 2)->default(0.20);
            $table->decimal('zone_folga_max', 4, 2)->default(0.60);
            $table->decimal('zone_sobrecarga_min', 4, 2)->default(0.85);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stamina_settings');
    }
};
