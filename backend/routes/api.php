<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MeController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/health', HealthController::class)->name('health');

    Route::prefix('auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register')->name('auth.register');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('auth.login');
        Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum')->name('auth.logout');
    });

    Route::middleware('auth:sanctum')->prefix('me')->group(function () {
        Route::get('/', [MeController::class, 'show'])->name('me.show');
        Route::put('/profile', [MeController::class, 'updateProfile'])->name('me.profile.update');
        Route::put('/password', [MeController::class, 'updatePassword'])->middleware('throttle:password')->name('me.password.update');
    });
});
