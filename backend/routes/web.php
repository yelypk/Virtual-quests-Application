<?php

use App\Http\Controllers\AttemptController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\QuestController;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Http\Middleware\NoStoreApiResponses;
use App\Models\Attempt;
use App\Models\Quest;
use App\Security\AuthenticatedSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Keep route IDs within a range representable by PHP int and a signed database BIGINT.
foreach (['quest', 'attempt', 'task', 'taskId'] as $parameter) {
    Route::pattern($parameter, '[1-9][0-9]{0,17}');
}

// Same-origin React SPA: web middleware provides session cookies and CSRF.
Route::prefix('api/v1')->middleware(NoStoreApiResponses::class)->group(function () {
    Route::get('/csrf', function (Request $request) {
        // The endpoint remains public so an expired user can establish a fresh guest
        // session and obtain a token for their next login.
        if ($request->user() && AuthenticatedSession::expired($request)) {
            AuthenticatedSession::end($request);
        }

        return response()->json(['token' => csrf_token()])->header('Cache-Control', 'no-store');
    });
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:auth-register');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');

    Route::middleware(['auth', EnforceSessionLifetime::class])->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/me', [AuthController::class, 'update'])->middleware('throttle:media-write');
        Route::get('/me/avatar', [AuthController::class, 'avatar']);
        Route::get('/me/attempts', [AttemptController::class, 'history'])->can('viewAny', Attempt::class);
        Route::get('/quests', [QuestController::class, 'index'])->can('viewAny', Quest::class);
        Route::post('/quests', [QuestController::class, 'store'])->can('create', Quest::class)->middleware('throttle:media-write');
        Route::get('/quests/{quest}', [QuestController::class, 'show'])->can('view', 'quest');
        Route::post('/quests/{quest}/attempt', [AttemptController::class, 'start'])->can('startAttempt', 'quest');
        Route::get('/attempts/{attempt}', [AttemptController::class, 'show'])->can('view', 'attempt');
        Route::put('/attempts/{attempt}/answers/{taskId}', [AttemptController::class, 'answer'])->can('answer', 'attempt');
        Route::post('/attempts/{attempt}/finish', [AttemptController::class, 'finish'])->can('finish', 'attempt');
        Route::put('/attempts/{attempt}/review', [AttemptController::class, 'review'])->can('review', 'attempt');
        Route::get('/tasks/{task}/media', [QuestController::class, 'media'])->can('viewMedia', 'task');
    });
});
