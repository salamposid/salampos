<?php

namespace App\Modules\Finance\Application\Services;

use App\Modules\Finance\Domain\Models\ChartOfAccount;
use App\Modules\Finance\Domain\Models\Expense;
use App\Modules\Finance\Domain\Models\ExpenseCategory;
use App\Modules\Finance\Domain\Models\ExpenseItem;
use App\Modules\Finance\Domain\Models\FinancialAccount;
use App\Modules\Finance\Domain\Models\FinancialReconciliation;
use App\Modules\Finance\Domain\Models\FinancialTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ExpenseService
{
    public function __construct(
        protected GeneralLedgerService $glService
    ) {}

    /**
     * Memastikan kategori beban operasional default terdaftar
     */
    public function ensureDefaultCategories(int $tenantId): void
    {
        $defaults = [
            ['code' => 'EXP-LISTRIK', 'name' => 'Listrik, Air & Utilitas', 'description' => 'Tagihan PLN, PDAM, dan internet bulanan'],
            ['code' => 'EXP-GAJI', 'name' => 'Gaji & Upah Karyawan', 'description' => 'Gaji pokok kasir, staf gudang, dan lembur'],
            ['code' => 'EXP-SEWA', 'name' => 'Sewa Bangunan & Tempat Usaha', 'description' => 'Biaya sewa ruko / gerai toko bulanan/tahunan'],
            ['code' => 'EXP-ATK', 'name' => 'Perlengkapan Kasir & ATK', 'description' => 'Kertas thermal struk, pulpen, lakban, dan kantong kresek'],
            ['code' => 'EXP-TRANSPORT', 'name' => 'BBM & Transportasi Logistik', 'description' => 'Bensin motor kurir, tol, dan pengantaran barang'],
            ['code' => 'EXP-PERAWATAN', 'name' => 'Pemeliharaan & Kebersihan', 'description' => 'Alat pel, sabun cuci, servis AC, dan perbaikan perangkat'],
            ['code' => 'EXP-LAIN', 'name' => 'Beban Operasional Lain-Lain', 'description' => 'Pengeluaran operasional mendesak non-kategori'],
        ];

        foreach ($defaults as $item) {
            try {
                ExpenseCategory::withoutGlobalScopes()
                    ->withTrashed()
                    ->firstOrCreate(
                        ['tenant_id' => $tenantId, 'code' => $item['code']],
                        array_merge($item, ['is_active' => true])
                    );
            } catch (\Illuminate\Database\QueryException $e) {
                // Abaikan duplicate key jika terjadi race condition antar request paralel
                if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Catat Voucher Pengeluaran Kas (Expense Voucher)
     */
    public function createExpenseVoucher(
        int $tenantId,
        int $branchId,
        int $financialAccountId,
        string $expenseDate,
        array $items, // [ ['expense_category_id' => int, 'description' => string, 'amount' => float] ]
        ?string $payeeName = null,
        ?string $notes = null,
        ?int $userId = null
    ): Expense {
        if (empty($items)) {
            throw new RuntimeException("Rincian pos beban tidak boleh kosong.");
        }

        return DB::transaction(function () use (
            $tenantId,
            $branchId,
            $financialAccountId,
            $expenseDate,
            $items,
            $payeeName,
            $notes,
            $userId
        ) {
            $account = FinancialAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $financialAccountId)
                ->lockForUpdate()
                ->firstOrFail();

            $totalAmount = 0.0;
            foreach ($items as $it) {
                $totalAmount += (float) ($it['amount'] ?? 0);
            }

            if ($totalAmount <= 0) {
                throw new RuntimeException("Total nilai beban harus lebih dari 0.");
            }

            $expenseNumber = 'EXP-' . date('Ymd') . '-' . strtoupper(Str::random(6));

            // FIN-11: Evaluasi kebijakan approval voucher pengeluaran dari tenant_settings ('finance_settings')
            $policyRow = DB::table('tenant_settings')
                ->where('tenant_id', $tenantId)
                ->where('setting_key', 'finance_settings')
                ->value('setting_value');
            $policy = is_string($policyRow) ? json_decode($policyRow, true) : null;
            $requireApproval = is_array($policy) && !empty($policy['require_expense_approval']);
            $approvalThreshold = is_array($policy) ? (float) ($policy['expense_approval_threshold'] ?? 0.0) : 0.0;
            $needsApproval = $requireApproval && ($totalAmount >= $approvalThreshold);

            // 1. Simpan Header Expense
            $expense = Expense::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'financial_account_id' => $account->id,
                'expense_number' => $expenseNumber,
                'expense_date' => $expenseDate,
                'total_amount' => $totalAmount,
                'payee_name' => $payeeName,
                'status' => $needsApproval ? 'pending_approval' : 'paid',
                'notes' => $notes,
                'created_by_user_id' => $userId ?? 1,
                'approved_by_user_id' => $needsApproval ? null : ($userId ?? 1),
            ]);

            // 2. Simpan Item-Item Beban
            $savedItems = [];
            foreach ($items as $it) {
                $savedItems[] = ExpenseItem::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'expense_id' => $expense->id,
                    'expense_category_id' => (int) $it['expense_category_id'],
                    'description' => $it['description'] ?? 'Biaya operasional',
                    'amount' => (float) $it['amount'],
                    'tax_amount' => 0.0,
                ]);
            }

            if ($needsApproval) {
                return $expense->load(['items.category', 'financialAccount']);
            }

            $this->finalizeExpenseSettlement($expense, $account, $savedItems, $userId);

            return $expense->load(['items.category', 'financialAccount']);
        });
    }

    /**
     * Setujui dan bayarkan voucher pengeluaran yang berstatus pending_approval (FIN-11).
     */
    public function approveExpenseVoucher(int $tenantId, int $expenseId, int $approverUserId): Expense
    {
        return DB::transaction(function () use ($tenantId, $expenseId, $approverUserId) {
            $expense = Expense::withoutGlobalScopes()
                ->with('items')
                ->where('tenant_id', $tenantId)
                ->where('id', $expenseId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($expense->status !== 'pending_approval') {
                throw new RuntimeException("Voucher pengeluaran {$expense->expense_number} berstatus '{$expense->status}' dan tidak dapat disetujui.");
            }

            if ($expense->created_by_user_id && (int) $expense->created_by_user_id === $approverUserId) {
                $isOwnerOrSuper = DB::table('tenants')
                    ->where('id', $tenantId)
                    ->where('owner_user_id', $approverUserId)
                    ->exists()
                    || in_array(strtolower((string) DB::table('users')->where('id', $approverUserId)->value('role')), ['owner', 'super_admin'], true);

                if (!$isOwnerOrSuper) {
                    throw new RuntimeException('Pembuat voucher pengeluaran tidak diperbolehkan menyetujui vouchernya sendiri.');
                }
            }

            $account = FinancialAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $expense->financial_account_id)
                ->lockForUpdate()
                ->firstOrFail();

            $expense->update([
                'status' => 'paid',
                'approved_by_user_id' => $approverUserId,
            ]);

            $this->finalizeExpenseSettlement($expense, $account, $expense->items->all(), $approverUserId);

            return $expense->load(['items.category', 'financialAccount']);
        });
    }

    /**
     * Potong saldo kas/bank, catat mutasi buku kas, dan posting jurnal double-entry per kategori beban (FIN-10).
     */
    protected function finalizeExpenseSettlement(Expense $expense, FinancialAccount $account, array $savedItems, ?int $userId): void
    {
        $tenantId = (int) $expense->tenant_id;
        $branchId = (int) $expense->branch_id;
        $totalAmount = (float) $expense->total_amount;

        // 3. Potong Saldo Akun Kas/Bank
        $currentBal = (float) $account->current_balance;
        $newBal = $currentBal - $totalAmount;
        $account->update(['current_balance' => $newBal]);

        // 4. Tulis Universal Cash Book (financial_transactions)
        FinancialTransaction::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'financial_account_id' => $account->id,
            'transaction_number' => 'TX-' . $expense->expense_number,
            'transaction_date' => now(),
            'direction' => 'out',
            'amount' => $totalAmount,
            'balance_after' => $newBal,
            'source_type' => 'expense',
            'source_id' => $expense->id,
            'notes' => "Pengeluaran Beban: " . ($expense->payee_name ? "Ke {$expense->payee_name} - " : "") . ($expense->notes ?? 'Biaya operasional toko'),
            'created_by_user_id' => $userId ?? 1,
        ]);

        // 5. Automated Journal Posting (Double-Entry SAK EMKM) per kategori beban (FIN-10)
        $mappings = \App\Modules\Finance\Domain\Models\AccountMapping::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->pluck('account_id', 'event_type')
            ->toArray();

        $settlementCoaId = $this->glService->resolveSettlementCoaId($tenantId, $account->id, $mappings);
        if (!$settlementCoaId) {
            $settlementCoaId = (int) (ChartOfAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('type', 'asset')
                ->where('account_name', 'like', '%Kas%')
                ->value('id') ?? 0);
        }

        $debitByAccount = [];
        foreach ($savedItems as $item) {
            $catCoaId = $this->resolveExpenseCategoryCoaId($tenantId, (int) $item->expense_category_id, $mappings);
            if ($catCoaId <= 0) {
                throw new RuntimeException("Akun COA beban atau kas/bank belum lengkap untuk membukukan voucher pengeluaran.");
            }
            $debitByAccount[$catCoaId] = round(($debitByAccount[$catCoaId] ?? 0.0) + (float) $item->amount, 4);
        }

        if (empty($debitByAccount) || $settlementCoaId <= 0) {
            throw new RuntimeException("Akun COA beban atau kas/bank belum lengkap untuk membukukan voucher pengeluaran.");
        }

        $lines = [];
        foreach ($debitByAccount as $accId => $amt) {
            if ($amt > 0.0001) {
                $lines[] = [
                    'account_id' => (int) $accId,
                    'debit' => $amt,
                    'credit' => 0.0,
                    'description' => "Beban operasional {$expense->expense_number}",
                    'branch_id' => $branchId,
                ];
            }
        }
        $lines[] = [
            'account_id' => (int) $settlementCoaId,
            'debit' => 0.0,
            'credit' => $totalAmount,
            'description' => "Pengeluaran dana dari {$account->account_name}",
            'branch_id' => $branchId,
        ];

        $this->glService->postJournal(
            tenantId: $tenantId,
            lines: $lines,
            entryType: 'auto',
            sourceType: 'expense',
            sourceId: $expense->id,
            referenceNumber: $expense->expense_number,
            description: "Pencatatan Beban {$expense->expense_number}: {$expense->payee_name}",
            branchId: $branchId,
            userId: $userId,
            entryDate: $expense->expense_date ? $expense->expense_date->toDateString() : null
        );
    }

    /**
     * Resolusi COA beban berdasarkan kategori (AccountMapping 'expense_category:<kode>' -> operational_expense -> COA beban non-HPP).
     */
    protected function resolveExpenseCategoryCoaId(int $tenantId, int $expenseCategoryId, array $mappings): int
    {
        $categoryCode = ExpenseCategory::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $expenseCategoryId)
            ->value('code');

        if ($categoryCode) {
            $catKey = 'expense_category:' . strtolower((string) $categoryCode);
            if (!empty($mappings[$catKey])) {
                return (int) $mappings[$catKey];
            }
        }

        if (!empty($mappings['operational_expense'])) {
            return (int) $mappings['operational_expense'];
        }

        $nonCogsExpense = ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('type', 'expense')
            ->where('is_active', true)
            ->where('account_code', '!=', '5-1100')
            ->orderBy('account_code')
            ->value('id');

        if ($nonCogsExpense) {
            return (int) $nonCogsExpense;
        }

        return (int) (ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('type', 'expense')
            ->where('is_active', true)
            ->value('id') ?? 0);
    }

    /**
     * Buat Sesi Rekonsiliasi Bank Otomatis
     */
    public function createBankReconciliation(
        int $tenantId,
        int $financialAccountId,
        string $statementDate,
        float $statementBalance,
        ?string $notes = null,
        ?int $userId = null
    ): FinancialReconciliation {
        return DB::transaction(function () use (
            $tenantId,
            $financialAccountId,
            $statementDate,
            $statementBalance,
            $notes,
            $userId
        ) {
            $account = FinancialAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $financialAccountId)
                ->firstOrFail();

            $bookBalance = (float) $account->current_balance;
            $difference = round($statementBalance - $bookBalance, 4);

            $recNumber = 'REC-' . date('Ymd') . '-' . strtoupper(Str::random(6));

            return FinancialReconciliation::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'financial_account_id' => $account->id,
                'reconciliation_number' => $recNumber,
                'statement_date' => $statementDate,
                'statement_balance' => $statementBalance,
                'book_balance' => $bookBalance,
                'difference' => $difference,
                'status' => abs($difference) < 0.0001 ? 'reconciled' : 'draft',
                'notes' => $notes,
                'reconciled_by_user_id' => $userId ?? 1,
            ]);
        });
    }
}
