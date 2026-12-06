<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Remove task_tags table (concept abandoned)
        Schema::dropIfExists('task_tags');

        // Remove importance column from tasks (concept abandoned)
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('importance');
        });
    }

    public function down(): void
    {
        Schema::create('task_tags', function (Blueprint $table) {
            $table->foreignUuid('task_id')->constrained('tasks')->onDelete('cascade');
            $table->string('tag_name');
            $table->primary(['task_id', 'tag_name']);
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->enum('importance', [
                'urgent-important',
                'not-urgent-important',
                'urgent-not-important',
                'not-urgent-not-important',
            ])->default('not-urgent-not-important')->after('status');
        });
    }
};
