<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\ObjectiveController;
use App\Http\Controllers\Api\V1\SubtaskController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\StatsController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    
    // Auth Routes — limitadas por IP contra força bruta e criação de contas em massa
    // (limitadores definidos no AppServiceProvider)
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

    // Protected Routes
    Route::middleware(['jwt.auth'])->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/logout-all', [AuthController::class, 'logoutAll']);

        // Conta: o que pede a senha atual tem limite próprio, contra adivinhação
        // da senha a partir de uma sessão roubada
        Route::get('/account/export', [AccountController::class, 'export']);
        Route::middleware('throttle:account')->group(function () {
            Route::patch('/account', [AccountController::class, 'update']);
            Route::put('/account/password', [AccountController::class, 'updatePassword']);
            Route::delete('/account', [AccountController::class, 'destroy']);
        });

        // Tasks
        Route::get('/tasks', [TaskController::class, 'index']);
        Route::get('/tasks/history', [TaskController::class, 'history']);
        Route::post('/tasks', [TaskController::class, 'store']);
        Route::delete('/tasks', [TaskController::class, 'clear']);
        Route::get('/tasks/{task}', [TaskController::class, 'show']);
        Route::put('/tasks/{task}', [TaskController::class, 'update']);
        Route::delete('/tasks/{task}', [TaskController::class, 'destroy']);
        
        Route::patch('/tasks/reorder', [TaskController::class, 'reorder']);
        Route::post('/tasks/{task}/complete', [TaskController::class, 'complete']);
        
        // Stats
        Route::get('/stats/activity', [StatsController::class, 'activity']);
        Route::get('/stats/performance', [StatsController::class, 'performance']);
        Route::get('/stats/estimation-patterns', [StatsController::class, 'estimationPatterns']);
        Route::get('/stats/weekly-review', [StatsController::class, 'weeklyReview']);

        // Subtasks
        Route::patch('/subtasks/{subtask}/tick', [SubtaskController::class, 'tick']);

        // Categories
        // Objectives
        Route::apiResource('objectives', ObjectiveController::class);
        Route::post('/objectives/{objective}/tasks/{task}', [ObjectiveController::class, 'attachTask']);
        Route::delete('/objectives/{objective}/tasks/{task}', [ObjectiveController::class, 'detachTask']);

        Route::get('/categories', [CategoryController::class, 'index']);
        Route::post('/categories', [CategoryController::class, 'store']);
        Route::patch('/categories/{category}', [CategoryController::class, 'update']);
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);
    });
});
