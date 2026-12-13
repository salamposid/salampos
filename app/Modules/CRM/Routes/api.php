<?php

use App\Modules\CRM\Http\Controllers\CustomerController;
use App\Modules\CRM\Http\Controllers\CustomerRecipientController;
use App\Modules\CRM\Http\Controllers\PublicResellerRegistrationController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'CRM', 'status' => 'active']);
});

// Tautan Pendaftaran Mandiri Calon Reseller (Publik per Slug Toko)
Route::get('/public/reseller-register/{slug}', [PublicResellerRegistrationController::class, 'showStoreInfo']);
Route::post('/public/reseller-register/{slug}', [PublicResellerRegistrationController::class, 'submit'])->middleware('throttle:5,1');

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::get('/settings', [CustomerController::class, 'getSettings'])->middleware('feature:crm.customers');
    Route::put('/settings', [CustomerController::class, 'updateSettings'])->middleware(['role:owner,admin,supervisor', 'feature:crm.customers']);
    Route::get('/reseller-registration-link', [CustomerController::class, 'resellerRegistrationLink'])->middleware('feature:crm.reseller_management');

    Route::get('/customers/search', [CustomerController::class, 'search'])->middleware('feature:crm.customers');
    Route::post('/customers/credit/check', [CustomerController::class, 'checkCredit'])->middleware('feature:crm.credit_limit');
    Route::get('/customers', [CustomerController::class, 'index'])->middleware('feature:crm.customers');
    Route::post('/customers', [CustomerController::class, 'store'])->middleware('feature:crm.customers');
    Route::put('/customers/{id}', [CustomerController::class, 'update'])->middleware('feature:crm.customers');
    Route::delete('/customers/{id}', [CustomerController::class, 'destroy'])->middleware(['role:owner,admin,supervisor', 'feature:crm.customers']);
    Route::post('/customers/{id}/restore', [CustomerController::class, 'restore'])->middleware(['role:owner,admin,supervisor', 'feature:crm.customers']);
    Route::post('/customers/{id}/approve-reseller', [CustomerController::class, 'approveReseller'])->middleware(['role:owner,admin,supervisor', 'feature:crm.reseller_management']);
    Route::post('/customers/{id}/reject-reseller', [CustomerController::class, 'rejectReseller'])->middleware(['role:owner,admin,supervisor', 'feature:crm.reseller_management']);
    Route::get('/customers/{id}/kyc-photo/{type}', [CustomerController::class, 'kycPhoto'])->middleware(['role:owner,admin,supervisor', 'feature:crm.reseller_management']);
    Route::get('/customers/{id}/loyalty', [CustomerController::class, 'loyaltyInfo'])->middleware('feature:crm.loyalty');

    // Penggabungan Pelanggan Ganda (Customer Merge)
    Route::middleware('feature:crm.customer_merge')->group(function () {
        Route::post('/customers/merge', [CustomerController::class, 'merge'])->middleware('role:owner,admin,supervisor');
        Route::get('/customers/merge-history', [CustomerController::class, 'mergeHistory']);
        Route::get('/customers/{id}/merge-history', [CustomerController::class, 'mergeHistory']);
    });

    // Daftar Penerima Barang (Jasa Titip / Reseller)
    Route::get('/recipients', [CustomerRecipientController::class, 'index'])->middleware('feature:crm.delivery_recipients');
    Route::get('/customers/{id}/recipients', [CustomerRecipientController::class, 'index'])->middleware('feature:crm.delivery_recipients');
    Route::post('/recipients', [CustomerRecipientController::class, 'store'])->middleware('feature:crm.delivery_recipients');
    Route::delete('/recipients/{id}', [CustomerRecipientController::class, 'destroy'])->middleware('feature:crm.delivery_recipients');
});
