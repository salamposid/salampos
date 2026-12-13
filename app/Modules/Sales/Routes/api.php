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
    Route::post('/shifts/open', [PosCashierController::class, 'openShift'])->middleware('feature:pos.shift_management');
    Route::post('/shifts/cash-movement', [PosCashierController::class, 'cashMovement'])->middleware('feature:pos.shift_management');
    Route::post('/shifts/close', [PosCashierController::class, 'closeShift'])->middleware('feature:pos.shift_management');
    Route::get('/shifts/current', [PosCashierController::class, 'currentShift'])->middleware('feature:pos.shift_management');
    Route::get('/registers', [PosCashierController::class, 'registers'])->middleware('feature:pos.shift_management');
    Route::post('/checkout', [PosCashierController::class, 'checkout'])->middleware('feature:pos.cashier_checkout');
    Route::get('/history', [PosCashierController::class, 'history'])->middleware('feature:pos.sales_history');
    Route::post('/sales/{id}/void', [PosCashierController::class, 'voidSale'])
        ->whereNumber('id')
        ->middleware(['role:owner,admin,supervisor', 'feature:pos.sales_history']);
    Route::get('/payment-methods', [PosCashierController::class, 'paymentMethods'])->middleware('feature:pos.cashier_checkout');
    Route::get('/warehouses', [PosCashierController::class, 'warehouses'])->middleware('feature:pos.cashier_checkout');

    // F&B Resto Dine-In & Tables Layout
    Route::middleware('feature:pos.fnb_tables')->group(function () {
        Route::get('/tables', [RestaurantTableController::class, 'index']);
        Route::post('/tables/status', [RestaurantTableController::class, 'updateStatus']);
        Route::post('/tables/move', [RestaurantTableController::class, 'moveTable']);
    });

    // Retur Penjualan & Pengembalian Dana (Refund)
    Route::middleware('feature:pos.sales_return')->group(function () {
        Route::get('/returns/lookup', [SalesReturnController::class, 'lookup']);
        Route::post('/returns', [SalesReturnController::class, 'process']);
        Route::get('/returns', [SalesReturnController::class, 'index']);
    });

    // Multi-Level Approval Diskon & WhatsApp Gateway
    Route::post('/approval/check-discount', [DiscountApprovalController::class, 'check'])->middleware('feature:pos.discount_approval');
    Route::post('/approval/authorize', [DiscountApprovalController::class, 'authorizePin'])->middleware(['feature:pos.discount_approval', 'throttle:5,1']);
    Route::post('/whatsapp/receipt', [DiscountApprovalController::class, 'sendWhatsAppReceipt'])->middleware('feature:pos.whatsapp_receipt');
});
