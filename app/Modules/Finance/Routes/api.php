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
    Route::middleware('feature:accounting.general_ledger')->group(function () {
        Route::get('/coa', [AccountingController::class, 'getCoa']);
        Route::post('/coa/setup-standard', [AccountingController::class, 'setupStandardCoa']);
        Route::post('/journals', [AccountingController::class, 'postManualJournal']);
        Route::get('/journals', [AccountingController::class, 'getJournalEntries']);
        Route::get('/reports/trial-balance', [AccountingController::class, 'getTrialBalance']);
        Route::get('/reports/tax-rounding-summary', [AccountingController::class, 'getTaxAndRoundingSummary']);
        Route::post('/periods/close', [AccountingController::class, 'closePeriod'])->middleware('role:owner,admin');
    });

    // Financial Reports
    Route::get('/reports/profit-and-loss', [AccountingController::class, 'getProfitAndLoss'])->middleware('feature:accounting.profit_loss');
    Route::get('/reports/balance-sheet', [AccountingController::class, 'getBalanceSheet'])->middleware('feature:accounting.balance_sheet');

    // Accounts Receivable (AR) & Accounts Payable (AP)
    Route::middleware('feature:accounting.receivables_payables')->group(function () {
        Route::get('/receivables', [ReceivablePayableController::class, 'getReceivables']);
        Route::post('/receivables/{id}/collect', [ReceivablePayableController::class, 'collectReceivable']);
        Route::get('/payables', [ReceivablePayableController::class, 'getPayables']);
        Route::post('/payables/{id}/settle', [ReceivablePayableController::class, 'settlePayable']);
    });

    // Cash/Bank Financial Accounts & Universal Ledger
    Route::middleware('feature:accounting.cash_accounts')->group(function () {
        Route::get('/accounts', [ReceivablePayableController::class, 'getFinancialAccounts']);
        Route::get('/transactions', [ReceivablePayableController::class, 'getFinancialTransactions']);
    });

    // Expense Vouchers & Bank Reconciliations
    Route::middleware('feature:accounting.expenses')->group(function () {
        Route::get('/expenses', [ExpenseController::class, 'expenses']);
        Route::post('/expenses', [ExpenseController::class, 'storeExpense']);
        Route::post('/expenses/{id}/approve', [ExpenseController::class, 'approveExpense'])->whereNumber('id');
        Route::post('/expenses/{id}/reject', [ExpenseController::class, 'rejectExpense'])->whereNumber('id');
        Route::get('/expense-categories', [ExpenseController::class, 'categories']);
    });

    Route::middleware('feature:accounting.bank_reconciliation')->group(function () {
        Route::get('/reconciliations', [ExpenseController::class, 'reconciliations']);
        Route::post('/reconciliations', [ExpenseController::class, 'storeReconciliation']);
    });
});
