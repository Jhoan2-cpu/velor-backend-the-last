<?php

use App\Http\Controllers\Api\V1\AppBootstrapController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\FocusSessionController;
use App\Http\Controllers\Api\V1\FocusTaskController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/auth')->group(function (): void {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/refresh', [AuthController::class, 'refresh'])->middleware('throttle:refresh');
    Route::get('/google/redirect', [AuthController::class, 'googleRedirect']);
    Route::get('/google/callback', [AuthController::class, 'googleCallback']);

    Route::middleware('jwt.auth')->group(function (): void {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
    });
});

Route::prefix('v1')->middleware('jwt.auth')->group(function (): void {
    Route::get('/app/bootstrap', [AppBootstrapController::class, 'show']);

    Route::get('/focus/tasks', [FocusTaskController::class, 'index']);
    Route::post('/focus/tasks', [FocusTaskController::class, 'store']);
    Route::patch('/focus/tasks/{taskId}', [FocusTaskController::class, 'update']);
    Route::delete('/focus/tasks/{taskId}', [FocusTaskController::class, 'destroy']);

    Route::post('/tasks/reorder', [FocusTaskController::class, 'reorder']);

    Route::post('/focus-sessions/start', [FocusSessionController::class, 'start']);
    Route::post('/focus-sessions/pause', [FocusSessionController::class, 'pause']);
    Route::post('/focus-sessions/resume', [FocusSessionController::class, 'resume']);
    Route::post('/focus-sessions/stop', [FocusSessionController::class, 'stop']);
    Route::get('/focus-sessions/active', [FocusSessionController::class, 'active']);
    Route::get('/focus/daily-log', [FocusSessionController::class, 'dailyLog']);
});
