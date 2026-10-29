<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->onDelete('cascade');
            $table->string('label');
            $table->string('icon')->nullable();
            $table->string('color')->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        Schema::create('tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->onDelete('cascade');
            $table->foreignUuid('category_id')->nullable()->constrained('categories')->onDelete('set null');
            $table->string('title');
            $table->text('description')->nullable();
            $table->enum('status', ['pending', 'in-progress', 'paused', 'completed'])->default('pending');
            $table->enum('importance', [
                'urgent-important', 
                'not-urgent-important', 
                'urgent-not-important', 
                'not-urgent-not-important'
            ])->default('not-urgent-not-important');
            $table->enum('expected_difficulty', ['very-easy', 'easy', 'medium', 'hard', 'very-hard'])->nullable();
            $table->enum('actual_difficulty', ['very-easy', 'easy', 'medium', 'hard', 'very-hard'])->nullable();
            $table->integer('expected_satisfaction')->nullable();
            $table->integer('actual_satisfaction')->nullable();
            $table->integer('progress')->default(0);
            $table->integer('order')->default(0);
            // nullable: mesmo schema final de 2024_01_01_000001_make_task_dates_nullable
            $table->dateTime('start_date')->nullable();
            $table->dateTime('end_date')->nullable();
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->integer('estimated_time')->default(0); // em segundos
            $table->integer('elapsed_time')->default(0); // em segundos
            $table->boolean('is_periodic')->default(false);
            $table->integer('periodic_value')->nullable();
            $table->enum('periodic_unit', ['days', 'weeks', 'months'])->nullable();
            $table->integer('current_subtask_index')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('subtasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('task_id')->constrained('tasks')->onDelete('cascade');
            $table->string('title');
            $table->integer('estimated_time')->default(0);
            $table->integer('elapsed_time')->default(0);
            $table->boolean('completed')->default(false);
            $table->integer('order')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('task_tags', function (Blueprint $table) {
            $table->foreignUuid('task_id')->constrained('tasks')->onDelete('cascade');
            $table->string('tag_name');
            $table->primary(['task_id', 'tag_name']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_tags');
        Schema::dropIfExists('subtasks');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('categories');
    }
};
