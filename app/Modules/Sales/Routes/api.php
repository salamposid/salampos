<?php

use App\Modules\Sales\Http\Controllers\DiscountApprovalController;
use App\Modules\Sales\Http\Controllers\PosCashierController;
use App\Modules\Sales\Http\Controllers\RestaurantTableController;
use App\Modules\Sales\Http\Controllers\SalesReturnController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Sales', 'status' => 'active']);
});

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::post('/shifts/open', [PosCashierController::class, 'openShift']);
    Route::post('/shifts/cash-movement', [PosCashierController::class, 'cashMovement']);
    Route::post('/shifts/close', [PosCashierController::class, 'closeShift']);
    Route::get('/shifts/current', [PosCashierController::class, 'currentShift']);
    Route::post('/checkout', [PosCashierController::class, 'checkout']);
    Route::get('/history', [PosCashierController::class, 'history']);
    Route::get('/payment-methods', [PosCashierController::class, 'paymentMethods']);
    Route::get('/warehouses', [PosCashierController::class, 'warehouses']);

    // F&B Resto Dine-In & Tables Layout
    Route::get('/tables', [RestaurantTableController::class, 'index']);
    Route::post('/tables/status', [RestaurantTableController::class, 'updateStatus']);
    Route::post('/tables/move', [RestaurantTableController::class, 'moveTable']);

    // Retur Penjualan & Pengembalian Dana (Refund)
    Route::get('/returns/lookup', [SalesReturnController::class, 'lookup']);
    Route::post('/returns', [SalesReturnController::class, 'process']);
    Route::get('/returns', [SalesReturnController::class, 'index']);

    // Multi-Level Approval Diskon & WhatsApp Gateway
    Route::post('/approval/check-discount', [DiscountApprovalController::class, 'check']);
    Route::post('/approval/authorize', [DiscountApprovalController::class, 'authorizePin']);
    Route::post('/whatsapp/receipt', [DiscountApprovalController::class, 'sendWhatsAppReceipt']);
});
