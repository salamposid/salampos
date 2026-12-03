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

            // 1. Simpan Header Expense
            $expense = Expense::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'financial_account_id' => $account->id,
                'expense_number' => $expenseNumber,
                'expense_date' => $expenseDate,
                'total_amount' => $totalAmount,
                'payee_name' => $payeeName,
                'status' => 'paid',
                'notes' => $notes,
                'created_by_user_id' => $userId ?? 1,
                'approved_by_user_id' => $userId ?? 1,
            ]);

            // 2. Simpan Item-Item Beban
            foreach ($items as $it) {
                ExpenseItem::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'expense_id' => $expense->id,
                    'expense_category_id' => (int) $it['expense_category_id'],
                    'description' => $it['description'] ?? 'Biaya operasional',
                    'amount' => (float) $it['amount'],
                    'tax_amount' => 0.0,
                ]);
            }

            // 3. Potong Saldo Akun Kas/Bank
            $currentBal = (float) $account->current_balance;
            $newBal = $currentBal - $totalAmount;
            $account->update(['current_balance' => $newBal]);

            // 4. Tulis Universal Cash Book (financial_transactions)
            FinancialTransaction::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'financial_account_id' => $account->id,
                'transaction_number' => 'TX-' . $expenseNumber,
                'transaction_date' => now(),
                'direction' => 'out',
                'amount' => $totalAmount,
                'balance_after' => $newBal,
                'source_type' => 'expense',
                'source_id' => $expense->id,
                'notes' => "Pengeluaran Beban: " . ($payeeName ? "Ke {$payeeName} - " : "") . ($notes ?? 'Biaya operasional toko'),
                'created_by_user_id' => $userId ?? 1,
            ]);

            // 5. Automated Journal Posting (Double-Entry SAK EMKM)
            $expenseCoa = ChartOfAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('type', 'expense')
                ->first();

            $cashCoa = ChartOfAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $account->chart_of_account_id)
                ->first() ?? ChartOfAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('type', 'asset')
                ->where('account_name', 'like', '%Kas%')
                ->first();

            if ($expenseCoa && $cashCoa) {
                try {
                    $this->glService->postJournal(
                        tenantId: $tenantId,
                        lines: [
                            [
                                'account_id' => $expenseCoa->id,
                                'debit' => $totalAmount,
                                'credit' => 0.0,
                                'description' => "Beban operasional {$expenseNumber}",
                                'branch_id' => $branchId,
                            ],
                            [
                                'account_id' => $cashCoa->id,
                                'debit' => 0.0,
                                'credit' => $totalAmount,
                                'description' => "Pengeluaran dana dari {$account->account_name}",
                                'branch_id' => $branchId,
                            ],
                        ],
                        entryType: 'auto',
                        sourceType: 'expense',
                        sourceId: $expense->id,
                        referenceNumber: $expenseNumber,
                        description: "Pencatatan Beban {$expenseNumber}: {$payeeName}",
                        branchId: $branchId,
                        userId: $userId,
                        entryDate: $expenseDate
                    );
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Posting GL Expense Voucher failed: " . $e->getMessage());
                }
            }

            return $expense->load(['items.category', 'financialAccount']);
        });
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
