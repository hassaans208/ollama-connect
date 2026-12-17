<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OllamaController;
use Illuminate\Support\Facades\Route;

Route::post('auth/register', [AuthController::class, 'register']);
Route::post('auth/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout']);

    Route::get('models', [OllamaController::class, 'models']);
    Route::post('chat', [OllamaController::class, 'chat']);
    Route::get('sessions', [OllamaController::class, 'sessions']);
    Route::get('sessions/{id}', [OllamaController::class, 'sessionDetail']);
    Route::delete('sessions/{id}', [OllamaController::class, 'deleteSession']);
});
