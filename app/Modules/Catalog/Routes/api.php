<?php

use App\Modules\Catalog\Http\Controllers\ProductCatalogController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Catalog', 'status' => 'active']);
});

Route::get('/products/{id}/image', [ProductCatalogController::class, 'showImage']);

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::get('/products', [ProductCatalogController::class, 'index']);
    Route::post('/products', [ProductCatalogController::class, 'store']);
    Route::get('/form-options', [ProductCatalogController::class, 'formOptions']);
    Route::post('/products/{id}/image', [ProductCatalogController::class, 'uploadImage']);
    Route::post('/branch-prices', [ProductCatalogController::class, 'saveBranchPrice']);
    Route::get('/barcode/{code}', [ProductCatalogController::class, 'lookupBarcode']);
    Route::post('/pricing/resolve', [ProductCatalogController::class, 'resolvePrice']);
});
