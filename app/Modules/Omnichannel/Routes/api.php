<?php

use App\Modules\Omnichannel\Http\Controllers\OmnichannelOrderController;
use App\Modules\Omnichannel\Http\Controllers\OmnichannelStorefrontController;
use App\Modules\Omnichannel\Http\Controllers\PublicStorefrontController;
use App\Modules\Omnichannel\Http\Controllers\ShippingController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Omnichannel', 'status' => 'active']);
});

// Rute Publik Storefront Toko Online (tanpa login POS)
Route::get('/public/store/{slug}', [PublicStorefrontController::class, 'show']);
Route::post('/public/store/{slug}/checkout', [PublicStorefrontController::class, 'checkout'])->middleware('throttle:20,1');
Route::get('/public/store/{slug}/orders/{orderNumber}', [PublicStorefrontController::class, 'trackOrder'])->middleware('throttle:30,1');
Route::get('/public/store/{slug}/track/{trackingNumber}', [PublicStorefrontController::class, 'trackByWaybill'])->middleware('throttle:30,1');
Route::post('/public/store/{slug}/orders/{orderNumber}/payment-proof', [PublicStorefrontController::class, 'uploadPaymentProof'])->middleware('throttle:15,1');

// Webhook Marketplace (Shopee, Tokopedia, TikTok Shop, WhatsApp)
Route::post('/webhooks/{channelCode}', [OmnichannelOrderController::class, 'handleWebhook'])->middleware('throttle:60,1');

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::middleware('feature:omnichannel.order_queue')->group(function () {
        Route::get('/orders', [OmnichannelOrderController::class, 'orders']);
        Route::get('/cashier-queue', [OmnichannelOrderController::class, 'cashierQueue']);
        Route::post('/orders', [OmnichannelOrderController::class, 'createOrder']);
        Route::post('/orders/{id}/confirm', [OmnichannelOrderController::class, 'confirmOrder']);
        Route::post('/orders/{id}/cancel', [OmnichannelOrderController::class, 'cancelOrder']);
        Route::post('/orders/{id}/status', [OmnichannelOrderController::class, 'updateOrderStatus']);
        Route::get('/orders/{id}/payment-proofs', [OmnichannelOrderController::class, 'listPaymentProofs']);
        Route::post('/orders/{id}/payment-proofs/{proofId}/approve', [OmnichannelOrderController::class, 'approvePaymentProof']);
        Route::post('/orders/{id}/payment-proofs/{proofId}/reject', [OmnichannelOrderController::class, 'rejectPaymentProof']);
        Route::get('/orders/{id}/payment-proofs/{proofId}/file', [OmnichannelOrderController::class, 'downloadPaymentProof']);
    });

    Route::middleware('feature:omnichannel.marketplace_sync')->group(function () {
        Route::post('/simulate-marketplace-order', [OmnichannelOrderController::class, 'simulateMarketplaceOrder'])->middleware('role:owner,admin,supervisor');
        Route::get('/channels', [OmnichannelOrderController::class, 'channels']);
        Route::post('/channels', [OmnichannelOrderController::class, 'createChannel'])->middleware('role:owner,admin,supervisor');
        Route::post('/channels/{id}/toggle', [OmnichannelOrderController::class, 'toggleChannel'])->middleware('role:owner,admin,supervisor');
        Route::post('/channels/{id}/rules', [OmnichannelOrderController::class, 'updateChannelRules'])->middleware('role:owner,admin,supervisor');
        Route::get('/channels/{id}/sku-mappings', [OmnichannelOrderController::class, 'getChannelSkuMappings']);
        Route::post('/channels/{id}/sku-mappings', [OmnichannelOrderController::class, 'saveChannelSkuMapping'])->middleware('role:owner,admin,supervisor');
        Route::delete('/channels/{id}/sku-mappings', [OmnichannelOrderController::class, 'deleteChannelSkuMapping'])->middleware('role:owner,admin,supervisor');
        Route::delete('/channels/{id}', [OmnichannelOrderController::class, 'deleteChannel'])->middleware('role:owner,admin,supervisor');
        Route::get('/accounts', [OmnichannelOrderController::class, 'accounts'])->middleware('role:owner,admin,supervisor');
        Route::post('/accounts', [OmnichannelOrderController::class, 'saveAccount'])->middleware('role:owner,admin,supervisor');
        Route::post('/accounts/{id}/toggle', [OmnichannelOrderController::class, 'toggleAccount'])->middleware('role:owner,admin,supervisor');
        Route::delete('/accounts/{id}', [OmnichannelOrderController::class, 'deleteAccount'])->middleware('role:owner,admin,supervisor');
        Route::get('/sync-logs', [OmnichannelOrderController::class, 'syncLogs']);
        Route::post('/sync', [OmnichannelOrderController::class, 'syncChannels'])->middleware('role:owner,admin,supervisor');
    });

    Route::middleware('feature:omnichannel.online_store')->group(function () {
        Route::get('/store', [OmnichannelStorefrontController::class, 'getStore']);
        Route::post('/store', [OmnichannelStorefrontController::class, 'updateStore'])->middleware('role:owner,admin,supervisor');
        Route::get('/store/templates', [OmnichannelStorefrontController::class, 'getStoreTemplates']);
        Route::post('/store/templates/select', [OmnichannelStorefrontController::class, 'selectStoreTemplate'])->middleware('role:owner,admin,supervisor');
        Route::put('/store/templates/customization', [OmnichannelStorefrontController::class, 'updateStoreTemplateCustomization'])->middleware('role:owner,admin,supervisor');
        Route::post('/store/templates/preview', [OmnichannelStorefrontController::class, 'previewStoreTemplate'])->middleware('role:owner,admin,supervisor');
        Route::get('/webstore-catalog', [OmnichannelStorefrontController::class, 'getWebstoreCatalog']);
        Route::post('/webstore-catalog', [OmnichannelStorefrontController::class, 'saveWebstoreCatalog'])->middleware('role:owner,admin,supervisor');
        Route::get('/settings', [OmnichannelOrderController::class, 'getSettings']);
        Route::post('/settings', [OmnichannelOrderController::class, 'updateSettings'])->middleware('role:owner,admin,supervisor');
        Route::post('/settings/qris-image', [OmnichannelOrderController::class, 'uploadQrisImage'])->middleware('role:owner,admin,supervisor');

        // Shipping CRUD (Kurir & Tarif Pengiriman)
        Route::get('/shipping/providers', [ShippingController::class, 'indexProviders']);
        Route::post('/shipping/providers', [ShippingController::class, 'storeProvider'])->middleware('role:owner,admin,supervisor');
        Route::put('/shipping/providers/{id}', [ShippingController::class, 'updateProvider'])->whereNumber('id')->middleware('role:owner,admin,supervisor');
        Route::delete('/shipping/providers/{id}', [ShippingController::class, 'destroyProvider'])->whereNumber('id')->middleware('role:owner,admin,supervisor');
        Route::get('/shipping/rates', [ShippingController::class, 'indexRates']);
        Route::post('/shipping/rates', [ShippingController::class, 'storeRate'])->middleware('role:owner,admin,supervisor');
        Route::put('/shipping/rates/{id}', [ShippingController::class, 'updateRate'])->whereNumber('id')->middleware('role:owner,admin,supervisor');
        Route::delete('/shipping/rates/{id}', [ShippingController::class, 'destroyRate'])->whereNumber('id')->middleware('role:owner,admin,supervisor');
    });
});
