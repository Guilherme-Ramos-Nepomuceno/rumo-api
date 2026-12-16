<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('habit_checkins', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('habit_id')->constrained('habits')->onDelete('cascade');
            $table->date('date'); // dia do usuário, não UTC
            $table->enum('version', ['min', 'std', 'full', 'skip']);
            $table->unsignedTinyInteger('expected_satisfaction')->nullable(); // 1-5
            $table->unsignedTinyInteger('actual_satisfaction')->nullable(); // 1-5
            $table->timestamps();

            $table->unique(['habit_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('habit_checkins');
    }
};
