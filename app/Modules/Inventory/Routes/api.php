<?php

use App\Modules\Inventory\Http\Controllers\InventoryController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Inventory', 'status' => 'active']);
});

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::get('/balances', [InventoryController::class, 'balances'])->middleware('feature:inventory.stock_balance');
    Route::get('/transactions', [InventoryController::class, 'transactions'])->middleware('feature:inventory.stock_balance');
    Route::get('/warehouses', [InventoryController::class, 'warehouses'])->middleware('feature:inventory.stock_balance');

    Route::middleware('feature:inventory.multi_warehouse')->group(function () {
        Route::get('/branch-warehouses', [InventoryController::class, 'branchWarehouses']);
    });

    Route::middleware('feature:inventory.stock_transfer')->group(function () {
        Route::get('/transfers', [InventoryController::class, 'transfers']);
        Route::get('/transfers/{id}', [InventoryController::class, 'showTransfer']);
    });

    Route::middleware('feature:inventory.reorder_point')->group(function () {
        Route::get('/alerts/low-stock', [InventoryController::class, 'lowStockAlerts']);
    });

    Route::middleware('feature:inventory.stock_opname')->group(function () {
        Route::get('/stock-counts', [InventoryController::class, 'stockCountSessions']);
        Route::get('/stock-counts/{id}', [InventoryController::class, 'showStockCountSession']);
    });

    // Mutasi & manajemen inventori hanya untuk Owner, Admin, dan Supervisor
    Route::middleware('role:owner,admin,supervisor')->group(function () {
        Route::post('/adjust', [InventoryController::class, 'adjust'])->middleware('feature:inventory.stock_adjustment');

        Route::post('/warehouses', [InventoryController::class, 'createWarehouse'])->middleware('feature:inventory.stock_balance');
        Route::put('/warehouses/{id}', [InventoryController::class, 'updateWarehouse'])->middleware('feature:inventory.stock_balance');
        Route::delete('/warehouses/{id}', [InventoryController::class, 'deleteWarehouse'])->whereNumber('id')->middleware('feature:inventory.stock_balance');

        Route::middleware('feature:inventory.multi_warehouse')->group(function () {
            Route::post('/branch-warehouses', [InventoryController::class, 'attachBranchWarehouse']);
            Route::put('/branch-warehouses/{id}', [InventoryController::class, 'updateBranchWarehouse']);
            Route::delete('/branch-warehouses/{id}', [InventoryController::class, 'detachBranchWarehouse']);
        });

        Route::middleware('feature:inventory.stock_transfer')->group(function () {
            Route::post('/transfers', [InventoryController::class, 'createTransfer']);
            Route::post('/transfers/{id}/approve', [InventoryController::class, 'approveTransfer']);
            Route::post('/transfers/{id}/ship', [InventoryController::class, 'shipTransfer']);
            Route::post('/transfers/{id}/receive', [InventoryController::class, 'receiveTransfer']);
            Route::post('/transfers/{id}/cancel', [InventoryController::class, 'cancelTransfer']);
        });

        Route::middleware('feature:inventory.reorder_point')->group(function () {
            Route::post('/balances/set-reorder-point', [InventoryController::class, 'setReorderPoint']);
        });

        Route::middleware('feature:inventory.stock_opname')->group(function () {
            Route::post('/stock-counts', [InventoryController::class, 'createStockCountSession']);
            Route::put('/stock-counts/{id}/items', [InventoryController::class, 'updateStockCountItems']);
            Route::post('/stock-counts/{id}/adjust', [InventoryController::class, 'adjustStockCountSession']);
        });
    });
});
