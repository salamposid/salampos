<?php

use App\Modules\Catalog\Http\Controllers\ImportExportController;
use App\Modules\Catalog\Http\Controllers\PriceListController;
use App\Modules\Catalog\Http\Controllers\ProductCatalogController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Catalog', 'status' => 'active']);
});

Route::get('/products/{id}/image', [ProductCatalogController::class, 'showImage']);

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::get('/products', [ProductCatalogController::class, 'index'])->middleware('feature:catalog.products');
    Route::get('/products/{id}', [ProductCatalogController::class, 'show'])->whereNumber('id')->middleware('feature:catalog.products');
    Route::get('/products/{id}/unit-conversions', [ProductCatalogController::class, 'indexUnitConversions'])->whereNumber('id')->middleware('feature:catalog.products');
    Route::get('/form-options', [ProductCatalogController::class, 'formOptions'])->middleware('feature:catalog.products');
    Route::get('/barcode/{code}', [ProductCatalogController::class, 'lookupBarcode'])->middleware('feature:catalog.variants_barcode');
    Route::post('/pricing/resolve', [ProductCatalogController::class, 'resolvePrice'])->middleware('feature:catalog.products');

    Route::middleware('role:owner,admin,supervisor')->group(function () {
        Route::post('/products', [ProductCatalogController::class, 'store'])->middleware('feature:catalog.products');
        Route::put('/products/{id}', [ProductCatalogController::class, 'update'])->whereNumber('id')->middleware('feature:catalog.products');
        Route::patch('/products/{id}/status', [ProductCatalogController::class, 'toggleStatus'])->whereNumber('id')->middleware('feature:catalog.products');
        Route::delete('/products/{id}', [ProductCatalogController::class, 'destroy'])->whereNumber('id')->middleware('feature:catalog.products');
        Route::post('/products/{id}/variants', [ProductCatalogController::class, 'storeVariant'])->whereNumber('id')->middleware('feature:catalog.products');
        Route::put('/products/{id}/variants/{variantId}', [ProductCatalogController::class, 'updateVariant'])->whereNumber(['id', 'variantId'])->middleware('feature:catalog.products');
        Route::delete('/products/{id}/variants/{variantId}', [ProductCatalogController::class, 'destroyVariant'])->whereNumber(['id', 'variantId'])->middleware('feature:catalog.products');
        Route::post('/products/{id}/unit-conversions', [ProductCatalogController::class, 'storeUnitConversion'])->whereNumber('id')->middleware('feature:catalog.multi_unit');
        Route::delete('/products/{id}/unit-conversions/{conversionId}', [ProductCatalogController::class, 'destroyUnitConversion'])->whereNumber(['id', 'conversionId'])->middleware('feature:catalog.multi_unit');
        Route::post('/products/{id}/image', [ProductCatalogController::class, 'uploadImage'])->middleware('feature:catalog.product_images');
        Route::post('/branch-prices', [ProductCatalogController::class, 'saveBranchPrice'])->middleware('feature:catalog.branch_pricing');

        // Customer Price Lists CRUD (Phase 4)
        Route::get('/price-lists', [PriceListController::class, 'index'])->middleware('feature:catalog.products');
        Route::get('/price-lists/{id}', [PriceListController::class, 'show'])->whereNumber('id')->middleware('feature:catalog.products');
        Route::post('/price-lists', [PriceListController::class, 'store'])->middleware('feature:catalog.tiered_pricing');
        Route::put('/price-lists/{id}', [PriceListController::class, 'update'])->whereNumber('id')->middleware('feature:catalog.tiered_pricing');
        Route::delete('/price-lists/{id}', [PriceListController::class, 'destroy'])->whereNumber('id')->middleware('feature:catalog.tiered_pricing');
        Route::post('/price-lists/{id}/items', [PriceListController::class, 'upsertItem'])->whereNumber('id')->middleware('feature:catalog.tiered_pricing');
        Route::delete('/price-lists/{id}/items/{itemId}', [PriceListController::class, 'removeItem'])->whereNumber(['id', 'itemId'])->middleware('feature:catalog.tiered_pricing');
        Route::post('/price-lists/{id}/assignments', [PriceListController::class, 'assign'])->whereNumber('id')->middleware('feature:catalog.tiered_pricing');
        Route::delete('/price-lists/{id}/assignments/{assignmentId}', [PriceListController::class, 'unassign'])->whereNumber(['id', 'assignmentId'])->middleware('feature:catalog.tiered_pricing');

        // Unified Import / Export (Phase 4)
        Route::get('/import-export/{entity}/template', [ImportExportController::class, 'template']);
        Route::get('/import-export/{entity}/export', [ImportExportController::class, 'export']);
        Route::post('/import-export/{entity}/preview', [ImportExportController::class, 'preview']);
        Route::post('/import-export/{entity}/execute', [ImportExportController::class, 'execute']);
    });
});
