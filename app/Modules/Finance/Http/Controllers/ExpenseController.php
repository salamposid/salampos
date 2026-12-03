<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Finance\Application\Services\ExpenseService;
use App\Modules\Finance\Domain\Models\Expense;
use App\Modules\Finance\Domain\Models\ExpenseCategory;
use App\Modules\Finance\Domain\Models\FinancialReconciliation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseController extends Controller
{
    public function __construct(
        protected ExpenseService $expenseService
    ) {}

    /**
     * Daftar Biaya Operasional / Expense Vouchers
     * GET /api/v2/finance/expenses
     */
    public function expenses(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 1);
        $search = $request->query('q');

        $query = Expense::withoutGlobalScopes()
            ->with(['items.category', 'financialAccount', 'user'])
            ->where('tenant_id', $tenantId)
            ->latest('id');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('expense_number', 'like', "%{$search}%")
                    ->orWhere('payee_name', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        $expenses = $query->paginate(20);

        return ApiResponse::success($expenses, 'Daftar voucher pengeluaran biaya operasional.');
    }

    /**
     * Catat Biaya Operasional Baru
     * POST /api/v2/finance/expenses
     */
    public function storeExpense(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 1);
        $branchId = (int) ($request->header('X-Branch-ID') ?? $user?->branch_id ?? 1);

        $validated = $request->validate([
            'financial_account_id' => 'required|integer',
            'expense_date' => 'required|date',
            'payee_name' => 'nullable|string|max:150',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.expense_category_id' => 'required|integer',
            'items.*.description' => 'required|string|max:255',
            'items.*.amount' => 'required|numeric|min:0.01',
        ]);

        $expense = $this->expenseService->createExpenseVoucher(
            tenantId: $tenantId,
            branchId: $branchId,
            financialAccountId: (int) $validated['financial_account_id'],
            expenseDate: $validated['expense_date'],
            items: $validated['items'],
            payeeName: $validated['payee_name'] ?? null,
            notes: $validated['notes'] ?? null,
            userId: $user?->id
        );

        return ApiResponse::success($expense, 'Voucher beban berhasil dibukukan dan kas/bank telah terpotong.', 201);
    }

    /**
     * Master Kategori Biaya Operasional
     * GET /api/v2/finance/expense-categories
     */
    public function categories(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 1);

        $this->expenseService->ensureDefaultCategories($tenantId);

        $categories = ExpenseCategory::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get();

        return ApiResponse::success($categories, 'Daftar kategori beban operasional.');
    }

    /**
     * Daftar Sesi Rekonsiliasi Bank
     * GET /api/v2/finance/reconciliations
     */
    public function reconciliations(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 1);

        $recs = FinancialReconciliation::withoutGlobalScopes()
            ->with(['account', 'user'])
            ->where('tenant_id', $tenantId)
            ->latest('id')
            ->paginate(20);

        return ApiResponse::success($recs, 'Daftar sesi rekonsiliasi bank.');
    }

    /**
     * Catat Sesi Rekonsiliasi Bank Baru
     * POST /api/v2/finance/reconciliations
     */
    public function storeReconciliation(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 1);

        $validated = $request->validate([
            'financial_account_id' => 'required|integer',
            'statement_date' => 'required|date',
            'statement_balance' => 'required|numeric',
            'notes' => 'nullable|string',
        ]);

        $rec = $this->expenseService->createBankReconciliation(
            tenantId: $tenantId,
            financialAccountId: (int) $validated['financial_account_id'],
            statementDate: $validated['statement_date'],
            statementBalance: (float) $validated['statement_balance'],
            notes: $validated['notes'] ?? null,
            userId: $user?->id
        );

        return ApiResponse::success($rec, 'Rekonsiliasi bank berhasil disimpan.', 201);
    }
}
