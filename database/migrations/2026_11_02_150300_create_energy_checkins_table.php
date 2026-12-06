<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('energy_checkins', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->onDelete('cascade');
            $table->date('date'); // dia do usuário, não UTC
            $table->enum('period', ['am', 'pm']);
            $table->unsignedTinyInteger('physical'); // 1-5
            $table->unsignedTinyInteger('mental'); // 1-5
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'date', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('energy_checkins');
    }
};
