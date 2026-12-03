<?php

use App\Modules\Inventory\Http\Controllers\InventoryController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Inventory', 'status' => 'active']);
});

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::get('/balances', [InventoryController::class, 'balances']);
    Route::post('/adjust', [InventoryController::class, 'adjust']);
    Route::get('/transactions', [InventoryController::class, 'transactions']);
    
    // Multi-Warehouse & Transfer
    Route::get('/warehouses', [InventoryController::class, 'warehouses']);
    Route::post('/warehouses', [InventoryController::class, 'createWarehouse']);
    Route::put('/warehouses/{id}', [InventoryController::class, 'updateWarehouse']);
    Route::get('/transfers', [InventoryController::class, 'transfers']);
    Route::post('/transfers', [InventoryController::class, 'createTransfer']);
    
    // Auto-Reorder Point & Low Stock Alerts
    Route::get('/alerts/low-stock', [InventoryController::class, 'lowStockAlerts']);
    Route::post('/balances/set-reorder-point', [InventoryController::class, 'setReorderPoint']);

    // Manajemen Stok Opname (Stock Count & Variance Adjustment)
    Route::get('/stock-counts', [InventoryController::class, 'stockCountSessions']);
    Route::post('/stock-counts', [InventoryController::class, 'createStockCountSession']);
    Route::get('/stock-counts/{id}', [InventoryController::class, 'showStockCountSession']);
    Route::put('/stock-counts/{id}/items', [InventoryController::class, 'updateStockCountItems']);
    Route::post('/stock-counts/{id}/adjust', [InventoryController::class, 'adjustStockCountSession']);
});
