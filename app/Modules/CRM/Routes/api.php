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
Route::post('/public/reseller-register/{slug}', [PublicResellerRegistrationController::class, 'submit']);

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::get('/settings', [CustomerController::class, 'getSettings']);
    Route::put('/settings', [CustomerController::class, 'updateSettings']);
    Route::get('/reseller-registration-link', [CustomerController::class, 'resellerRegistrationLink']);

    Route::get('/customers/search', [CustomerController::class, 'search']);
    Route::post('/customers/credit/check', [CustomerController::class, 'checkCredit']);
    Route::get('/customers', [CustomerController::class, 'index']);
    Route::post('/customers', [CustomerController::class, 'store']);
    Route::put('/customers/{id}', [CustomerController::class, 'update']);
    Route::delete('/customers/{id}', [CustomerController::class, 'destroy']);
    Route::post('/customers/{id}/restore', [CustomerController::class, 'restore']);
    Route::post('/customers/{id}/approve-reseller', [CustomerController::class, 'approveReseller']);
    Route::post('/customers/{id}/reject-reseller', [CustomerController::class, 'rejectReseller']);
    Route::get('/customers/{id}/kyc-photo/{type}', [CustomerController::class, 'kycPhoto']);
    Route::get('/customers/{id}/loyalty', [CustomerController::class, 'loyaltyInfo']);
    
    // Penggabungan Pelanggan Ganda (Customer Merge)
    Route::post('/customers/merge', [CustomerController::class, 'merge']);
    Route::get('/customers/merge-history', [CustomerController::class, 'mergeHistory']);
    Route::get('/customers/{id}/merge-history', [CustomerController::class, 'mergeHistory']);

    // Daftar Penerima Barang (Jasa Titip / Reseller)
    // Daftar Penerima Barang (Jasa Titip / Reseller)
    Route::get('/recipients', [CustomerRecipientController::class, 'index']);
    // Daftar penerima per pelanggan
    Route::get('/customers/{id}/recipients', [CustomerRecipientController::class, 'index']);
    Route::post('/recipients', [CustomerRecipientController::class, 'store']);
    Route::delete('/recipients/{id}', [CustomerRecipientController::class, 'destroy']);
});
