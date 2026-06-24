<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('objective_task', function (Blueprint $table) {
            $table->foreignUuid('objective_id')->constrained('objectives')->onDelete('cascade');
            $table->foreignUuid('task_id')->constrained('tasks')->onDelete('cascade');
            $table->primary(['objective_id', 'task_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('objective_task');
    }
};
