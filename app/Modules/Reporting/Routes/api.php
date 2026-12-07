<?php

use App\Modules\Reporting\Http\Controllers\AnalyticsDashboardController;
use App\Modules\Reporting\Http\Controllers\TenantReportsController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Reporting', 'status' => 'active']);
});

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::get('/center', [TenantReportsController::class, 'center'])->middleware('feature:reporting.sales_summary');

    Route::middleware('role:owner,admin,supervisor')->group(function () {
        Route::get('/dashboard', [AnalyticsDashboardController::class, 'getDashboard'])->middleware('feature:reporting.sales_summary');
        Route::get('/sales/daily', [AnalyticsDashboardController::class, 'getDailySales'])->middleware('feature:reporting.sales_summary');
        Route::get('/products/daily', [AnalyticsDashboardController::class, 'getDailyProducts'])->middleware('feature:reporting.sales_summary');
        Route::post('/refresh', [AnalyticsDashboardController::class, 'triggerAggregation'])->middleware('feature:reporting.executive_bi');
        Route::get('/export/stream', [AnalyticsDashboardController::class, 'streamExport'])->middleware('feature:reporting.csv_export');
        Route::get('/export/history', [AnalyticsDashboardController::class, 'exportHistory'])->middleware('feature:reporting.csv_export');

        Route::get('/daily-summary/preview', [AnalyticsDashboardController::class, 'getDailySummaryPreview'])->middleware('feature:reporting.scheduled_summary');
        Route::post('/daily-summary/send', [AnalyticsDashboardController::class, 'sendDailySummary'])->middleware('feature:reporting.scheduled_summary');
        Route::get('/schedules', [AnalyticsDashboardController::class, 'getSchedules'])->middleware('feature:reporting.scheduled_summary');
    });
});
