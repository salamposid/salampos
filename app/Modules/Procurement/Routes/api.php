<?php

use App\Modules\Procurement\Http\Controllers\ProcurementController;
use App\Modules\Procurement\Http\Controllers\QuickPurchaseController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Procurement', 'status' => 'active']);
});

Route::middleware(['auth:sanctum', 'tenant', 'role:owner,admin,supervisor'])->group(function () {
    Route::middleware('feature:procurement.suppliers')->group(function () {
        Route::get('/suppliers', [ProcurementController::class, 'suppliers']);
        Route::post('/suppliers', [ProcurementController::class, 'storeSupplier']);
        Route::get('/suppliers/{id}', [ProcurementController::class, 'showSupplier']);
        Route::put('/suppliers/{id}', [ProcurementController::class, 'updateSupplier']);
        Route::post('/suppliers/{id}/toggle-status', [ProcurementController::class, 'toggleSupplierStatus']);
        Route::delete('/suppliers/{id}', [ProcurementController::class, 'destroySupplier']);
    });

    Route::middleware('feature:procurement.purchase_order')->group(function () {
        Route::get('/orders', [ProcurementController::class, 'orders']);
        Route::post('/orders', [ProcurementController::class, 'createOrder']);
        Route::get('/orders/{id}', [ProcurementController::class, 'showOrder']);
        Route::post('/orders/{id}/approve', [ProcurementController::class, 'approveOrder'])->whereNumber('id');
        Route::post('/orders/{id}/cancel', [ProcurementController::class, 'cancelOrder'])->whereNumber('id');
    });

    Route::middleware('feature:procurement.goods_receipt')->group(function () {
        Route::get('/receipts', [ProcurementController::class, 'receipts']);
        Route::post('/receipts', [ProcurementController::class, 'receiveGoods']);
        Route::post('/receipts/{id}/landed-costs', [ProcurementController::class, 'recordLandedCost']);

        // Purchase Returns & Supplier Credit Notes (Phase 4)
        Route::get('/returns', [ProcurementController::class, 'returns']);
        Route::post('/returns', [ProcurementController::class, 'storeReturn']);
        Route::post('/returns/{id}/approve', [ProcurementController::class, 'approveReturn'])->whereNumber('id');
        Route::post('/returns/{id}/complete', [ProcurementController::class, 'completeReturn'])->whereNumber('id');
        Route::post('/returns/{id}/cancel', [ProcurementController::class, 'cancelReturn'])->whereNumber('id');
        Route::get('/credit-notes', [ProcurementController::class, 'creditNotes']);
        Route::post('/credit-notes/{id}/redeem', [ProcurementController::class, 'redeemCreditNote'])->whereNumber('id');
        Route::get('/credit-notes/{id}/redemptions', [ProcurementController::class, 'creditNoteRedemptions'])->whereNumber('id');
    });

    Route::middleware('feature:procurement.supplier_invoice')->group(function () {
        Route::get('/invoices', [ProcurementController::class, 'invoices']);
        Route::post('/invoices', [ProcurementController::class, 'storeInvoice']);
        Route::get('/invoices/{id}', [ProcurementController::class, 'showInvoice']);
    });

    Route::middleware('feature:procurement.quick_purchase')->group(function () {
        Route::get('/quick-purchases/form-options', [QuickPurchaseController::class, 'formOptions']);
        Route::get('/quick-purchases', [QuickPurchaseController::class, 'index']);
        Route::get('/quick-purchases/{id}', [QuickPurchaseController::class, 'show'])->whereNumber('id');
        Route::post('/quick-purchases', [QuickPurchaseController::class, 'store']);
    });
});
