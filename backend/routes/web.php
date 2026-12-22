<?php

use App\Http\Controllers\AttemptController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\QuestController;
use Illuminate\Support\Facades\Route;

// Keep route IDs within a range representable by PHP int and a signed database BIGINT.
foreach (['quest', 'attempt', 'task', 'taskId'] as $parameter) {
    Route::pattern($parameter, '[1-9][0-9]{0,17}');
}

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
        Route::get('/quests/{quest}', [QuestController::class, 'show']);
        Route::post('/quests/{quest}/attempt', [AttemptController::class, 'start']);
        Route::get('/attempts/{attempt}', [AttemptController::class, 'show']);
        Route::put('/attempts/{attempt}/answers/{taskId}', [AttemptController::class, 'answer']);
        Route::post('/attempts/{attempt}/finish', [AttemptController::class, 'finish']);
        Route::put('/attempts/{attempt}/review', [AttemptController::class, 'review']);
        Route::get('/tasks/{task}/media', [QuestController::class, 'media']);
    });
});
