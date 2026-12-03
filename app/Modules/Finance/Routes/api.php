<?php

use App\Modules\Finance\Http\Controllers\AccountingController;
use App\Modules\Finance\Http\Controllers\ExpenseController;
use App\Modules\Finance\Http\Controllers\ReceivablePayableController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Finance', 'status' => 'active']);
});

Route::middleware(['auth:sanctum', 'tenant', 'role:owner,admin,supervisor'])->group(function () {
    // Chart of Accounts & General Ledger
    Route::get('/coa', [AccountingController::class, 'getCoa']);
    Route::post('/coa/setup-standard', [AccountingController::class, 'setupStandardCoa']);
    Route::post('/journals', [AccountingController::class, 'postManualJournal']);
    Route::get('/journals', [AccountingController::class, 'getJournalEntries']);

    // Financial Reports
    Route::get('/reports/profit-and-loss', [AccountingController::class, 'getProfitAndLoss']);
    Route::get('/reports/balance-sheet', [AccountingController::class, 'getBalanceSheet']);
    Route::get('/reports/trial-balance', [AccountingController::class, 'getTrialBalance']);
    Route::get('/reports/tax-rounding-summary', [AccountingController::class, 'getTaxAndRoundingSummary']);

    // Accounts Receivable (AR) & Accounts Payable (AP)
    Route::get('/receivables', [ReceivablePayableController::class, 'getReceivables']);
    Route::post('/receivables/{id}/collect', [ReceivablePayableController::class, 'collectReceivable']);
    Route::get('/payables', [ReceivablePayableController::class, 'getPayables']);
    Route::post('/payables/{id}/settle', [ReceivablePayableController::class, 'settlePayable']);

    // Cash/Bank Financial Accounts & Universal Ledger
    Route::get('/accounts', [ReceivablePayableController::class, 'getFinancialAccounts']);
    Route::get('/transactions', [ReceivablePayableController::class, 'getFinancialTransactions']);

    // Expense Vouchers & Bank Reconciliations
    Route::get('/expenses', [ExpenseController::class, 'expenses']);
    Route::post('/expenses', [ExpenseController::class, 'storeExpense']);
    Route::get('/expense-categories', [ExpenseController::class, 'categories']);
    Route::get('/reconciliations', [ExpenseController::class, 'reconciliations']);
    Route::post('/reconciliations', [ExpenseController::class, 'storeReconciliation']);
});
