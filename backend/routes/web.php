<?php

use App\Http\Controllers\AttemptController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\QuestController;
use Illuminate\Support\Facades\Route;

// Same-origin React SPA: web middleware provides session cookies and CSRF.
Route::prefix('api/v1')->group(function () {
    Route::get('/csrf', fn () => response()->json(['token' => csrf_token()])->header('Cache-Control', 'no-store'));
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware('auth')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/me', [AuthController::class, 'update']);
        Route::get('/me/avatar', [AuthController::class, 'avatar']);
        Route::get('/me/attempts', [AttemptController::class, 'history']);
        Route::get('/quests', [QuestController::class, 'index']);
        Route::post('/quests', [QuestController::class, 'store']);
        Route::get('/quests/{quest}', [QuestController::class, 'show'])->whereNumber('quest');
        Route::post('/quests/{quest}/attempt', [AttemptController::class, 'start'])->whereNumber('quest');
        Route::get('/attempts/{attempt}', [AttemptController::class, 'show'])->whereNumber('attempt');
        Route::put('/attempts/{attempt}/answers/{taskId}', [AttemptController::class, 'answer'])->whereNumber(['attempt', 'taskId']);
        Route::post('/attempts/{attempt}/finish', [AttemptController::class, 'finish'])->whereNumber('attempt');
        Route::put('/attempts/{attempt}/review', [AttemptController::class, 'review'])->whereNumber('attempt');
        Route::get('/tasks/{task}/media', [QuestController::class, 'media'])->whereNumber('task');
    });
});
