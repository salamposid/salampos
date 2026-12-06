<?php

use App\Modules\Tax\Http\Controllers\TaxCalculationController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Tax', 'status' => 'active']);
});

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::post('/calculate', [TaxCalculationController::class, 'calculate'])->middleware('feature:tax.basic_tax');
});
