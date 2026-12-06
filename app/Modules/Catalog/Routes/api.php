<?php

use App\Modules\Catalog\Http\Controllers\ProductCatalogController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Catalog', 'status' => 'active']);
});

Route::get('/products/{id}/image', [ProductCatalogController::class, 'showImage']);

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::get('/products', [ProductCatalogController::class, 'index'])->middleware('feature:catalog.products');
    Route::post('/products', [ProductCatalogController::class, 'store'])->middleware('feature:catalog.products');
    Route::get('/form-options', [ProductCatalogController::class, 'formOptions'])->middleware('feature:catalog.products');
    Route::post('/products/{id}/image', [ProductCatalogController::class, 'uploadImage'])->middleware('feature:catalog.product_images');
    Route::post('/branch-prices', [ProductCatalogController::class, 'saveBranchPrice'])->middleware('feature:catalog.branch_pricing');
    Route::get('/barcode/{code}', [ProductCatalogController::class, 'lookupBarcode'])->middleware('feature:catalog.variants_barcode');
    Route::post('/pricing/resolve', [ProductCatalogController::class, 'resolvePrice'])->middleware('feature:catalog.products');
});
