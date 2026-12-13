<?php

use App\Core\Api\ApiResponse;
use App\Modules\Sales\Http\Controllers\PosOfflineSyncController;
use App\Modules\SaaS\Http\Controllers\AuthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SalamPOS 2.0 Global API Routes
|--------------------------------------------------------------------------
| Seluruh endpoint REST API v1 dan v2 didaftarkan di sini.
*/

Route::get('/ping', function () {
    return ApiResponse::success([
        'app' => 'SalamPOS',
        'version' => '2.0.0',
        'server_time' => now()->toIso8601String(),
    ], 'SalamPOS API is operational');
});

Route::get('/login', function () {
    return ApiResponse::error(
        title: 'Otentikasi Diperlukan',
        message: 'Token otentikasi Sanctum belum disertakan atau telah kadaluarsa.',
        statusCode: 401,
        errorCode: 'ERR_UNAUTHENTICATED'
    );
})->name('login');

// v2 API Endpoints
Route::prefix('v2')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/auth/register-tenant', [AuthController::class, 'registerTenant'])->middleware('throttle:10,1');
    Route::post('/auth/exchange-impersonate-ticket', [AuthController::class, 'exchangeImpersonateTicket'])->middleware('throttle:10,1');
    Route::get('/auth/avatar/{id}', [AuthController::class, 'showAvatar'])
        ->whereNumber('id')
        ->name('api.v2.auth.avatar');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::put('/auth/me', [AuthController::class, 'updateProfile']);
        Route::post('/auth/me/avatar', [AuthController::class, 'uploadAvatar']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/impersonate-ticket', [AuthController::class, 'createImpersonateTicket']);

        // POS Offline Batch Sync Engine
        Route::post('/pos/sync/batch', [PosOfflineSyncController::class, 'syncBatch'])->middleware('tenant');
    });
});

// v1 API Endpoints (Backward compatibility)
Route::prefix('v1')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::get('/auth/avatar/{id}', [AuthController::class, 'showAvatar'])
        ->whereNumber('id')
        ->name('api.v1.auth.avatar');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::put('/auth/me', [AuthController::class, 'updateProfile']);
        Route::post('/auth/me/avatar', [AuthController::class, 'uploadAvatar']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        // POS Offline Batch Sync Engine
        Route::post('/pos/sync/batch', [PosOfflineSyncController::class, 'syncBatch'])->middleware('tenant');
    });
});
