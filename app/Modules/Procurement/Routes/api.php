<?php

use App\Modules\Procurement\Http\Controllers\ProcurementController;
use App\Modules\Procurement\Http\Controllers\QuickPurchaseController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Procurement', 'status' => 'active']);
});

Route::middleware(['auth:sanctum', 'tenant', 'role:owner,admin,supervisor'])->group(function () {
    Route::get('/suppliers', [ProcurementController::class, 'suppliers']);
    Route::post('/suppliers', [ProcurementController::class, 'storeSupplier']);
    Route::get('/suppliers/{id}', [ProcurementController::class, 'showSupplier']);
    Route::put('/suppliers/{id}', [ProcurementController::class, 'updateSupplier']);
    Route::post('/suppliers/{id}/toggle-status', [ProcurementController::class, 'toggleSupplierStatus']);
    Route::delete('/suppliers/{id}', [ProcurementController::class, 'destroySupplier']);
    Route::get('/orders', [ProcurementController::class, 'orders']);
    Route::post('/orders', [ProcurementController::class, 'createOrder']);
    Route::get('/orders/{id}', [ProcurementController::class, 'showOrder']);
    Route::get('/receipts', [ProcurementController::class, 'receipts']);
    Route::post('/receipts', [ProcurementController::class, 'receiveGoods']);
    Route::post('/receipts/{id}/landed-costs', [ProcurementController::class, 'recordLandedCost']);

    Route::get('/invoices', [ProcurementController::class, 'invoices']);
    Route::post('/invoices', [ProcurementController::class, 'storeInvoice']);
    Route::get('/invoices/{id}', [ProcurementController::class, 'showInvoice']);

    Route::get('/quick-purchases/form-options', [QuickPurchaseController::class, 'formOptions']);
    Route::get('/quick-purchases', [QuickPurchaseController::class, 'index']);
    Route::get('/quick-purchases/{id}', [QuickPurchaseController::class, 'show'])->whereNumber('id');
    Route::post('/quick-purchases', [QuickPurchaseController::class, 'store']);
});
