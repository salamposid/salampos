<?php

namespace App\Modules\Finance\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Modules\Finance\Domain\Models\AccountingPeriod;
use App\Modules\Finance\Domain\Models\AccountMapping;
use App\Modules\Finance\Domain\Models\ChartOfAccount;
use App\Modules\Finance\Domain\Models\FinancialAccount;
use App\Modules\Finance\Domain\Models\FinancialTransaction;
use App\Modules\Finance\Domain\Models\JournalEntry;
use App\Modules\Finance\Domain\Models\JournalEntryLine;
use App\Modules\Sales\Domain\Models\Sale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class GeneralLedgerService
{
    public function __construct(
        protected OutboxService $outboxService
    ) {}

    /**
     * Posting Jurnal Double-Entry Umum (General Ledger)
     *
     * @param int $tenantId
     * @param array $lines [ ['account_id' => int, 'debit' => float, 'credit' => float, 'description' => ?string, 'branch_id' => ?int] ]
     * @param string $entryType auto, manual, closing, adjusting
     * @param string|null $sourceType sale, purchase, expense, payment, payroll
     * @param int|null $sourceId
     * @param string|null $referenceNumber
     * @param string|null $description
     * @param int|null $branchId
     * @param int|null $userId
     * @param string|null $entryDate YYYY-MM-DD
     * @return JournalEntry
     */
    public function postJournal(
        int $tenantId,
        array $lines,
        string $entryType = 'auto',
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $referenceNumber = null,
        ?string $description = null,
        ?int $branchId = null,
        ?int $userId = null,
        ?string $entryDate = null
    ): JournalEntry {
        if (empty($lines)) {
            throw new InvalidArgumentException("Baris jurnal tidak boleh kosong.");
        }

        $date = $entryDate ? Carbon::parse($entryDate) : Carbon::today();

        // 1. Validasi Baris & Keseimbangan Double-Entry (Debit == Credit)
        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $accountIds = [];
        $branchIds = $branchId ? [(int) $branchId] : [];
        foreach ($lines as $line) {
            $debit = (float) ($line['debit'] ?? 0.0);
            $credit = (float) ($line['credit'] ?? 0.0);

            if ($debit < 0 || $credit < 0) {
                throw new InvalidArgumentException("Nilai debit atau kredit pada baris jurnal tidak boleh negatif.");
            }
            if ($debit > 0.0001 && $credit > 0.0001) {
                throw new InvalidArgumentException("Satu baris jurnal tidak boleh memiliki nilai debit dan kredit sekaligus.");
            }
            if ($debit <= 0.0001 && $credit <= 0.0001) {
                throw new InvalidArgumentException("Baris jurnal tidak boleh bernilai nol pada debit dan kredit sekaligus.");
            }

            $accountIds[] = (int) ($line['account_id'] ?? 0);
            if (!empty($line['branch_id'])) {
                $branchIds[] = (int) $line['branch_id'];
            }

            $totalDebit += $debit;
            $totalCredit += $credit;
        }

        $difference = abs(round($totalDebit - $totalCredit, 4));
        if ($difference > 0.0001) {
            throw new RuntimeException(
                sprintf("Jurnal tidak seimbang! Total Debit: %.2f vs Total Kredit: %.2f (Selisih: %.2f)", $totalDebit, $totalCredit, $difference)
            );
        }

        return DB::transaction(function () use (
            $tenantId,
            $lines,
            $entryType,
            $sourceType,
            $sourceId,
            $referenceNumber,
            $description,
            $branchId,
            $userId,
            $date,
            $totalDebit,
            $totalCredit,
            $accountIds,
            $branchIds
        ) {
            // 1b. Idempotency Check berdasarkan sumber transaksi (cegah jurnal ganda)
            if ($sourceType !== null && $sourceId !== null) {
                $existing = JournalEntry::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('source_type', $sourceType)
                    ->where('source_id', $sourceId)
                    ->where('status', 'posted')
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return $existing->load('lines.account');
                }
            }

            // 1c. Validasi kepemilikan tenant & status aktif seluruh akun COA serta cabang
            $uniqueAccountIds = array_values(array_unique($accountIds));
            $validAccountsCount = ChartOfAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereIn('id', $uniqueAccountIds)
                ->count();

            if ($validAccountsCount !== count($uniqueAccountIds)) {
                throw new RuntimeException("Terdapat akun COA yang tidak valid, tidak aktif, atau bukan milik tenant #{$tenantId}.");
            }

            $uniqueBranchIds = array_values(array_unique(array_filter($branchIds)));
            if (!empty($uniqueBranchIds)) {
                $validBranchesCount = \Illuminate\Support\Facades\DB::table('branches')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $uniqueBranchIds)
                    ->count();

                if ($validBranchesCount !== count($uniqueBranchIds)) {
                    throw new RuntimeException("Terdapat cabang jurnal yang bukan milik tenant #{$tenantId}.");
                }
            }

            // 2. Evaluasi Periode Akuntansi
            $period = AccountingPeriod::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('start_date', '<=', $date->toDateString())
                ->where('end_date', '>=', $date->toDateString())
                ->first();

            if ($period && in_array($period->status, ['closed', 'locked'], true)) {
                throw new RuntimeException("Periode akuntansi '{$period->period_name}' sudah berstatus {$period->status}. Posting ditolak.");
            }

            if (!$period) {
                $monthStart = $date->copy()->startOfMonth()->toDateString();
                $monthEnd = $date->copy()->endOfMonth()->toDateString();
                $overlaps = AccountingPeriod::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('start_date', '<=', $monthEnd)
                    ->where('end_date', '>=', $monthStart)
                    ->exists();

                // Hanya auto-open untuk bulan berjalan agar tanggal lampau/masa depan tanpa periode tetap ditolak
                if ($overlaps || !$date->isSameMonth(Carbon::today())) {
                    throw new RuntimeException("Tidak ada periode akuntansi terbuka untuk tanggal {$date->toDateString()}.");
                }

                $period = AccountingPeriod::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'period_name' => 'Periode ' . $date->format('M Y'),
                    'start_date' => $monthStart,
                    'end_date' => $monthEnd,
                    'status' => 'open',
                ]);
            }

            // 3. Generate Nomor Jurnal secara atomik
            $dateStr = $date->format('Ymd');
            $prefix = sprintf('JRN-%s-%02d-', $dateStr, $branchId ?? 0);
            $lastNumber = JournalEntry::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('entry_number', 'like', $prefix . '%')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->value('entry_number');
            $nextSeq = $lastNumber ? ((int) substr((string) $lastNumber, strlen($prefix)) + 1) : 1;
            $entryNumber = $prefix . sprintf('%05d', $nextSeq);

            // 4. Buat Header Jurnal (JournalEntry) — dengan recovery duplicate-key untuk request konkuren (FIN-02)
            try {
                $entry = JournalEntry::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'accounting_period_id' => $period ? $period->id : null,
                    'entry_number' => $entryNumber,
                    'entry_date' => $date->toDateString(),
                    'entry_type' => $entryType,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'reference_number' => $referenceNumber,
                    'description' => $description,
                    'total_debit' => $totalDebit,
                    'total_credit' => $totalCredit,
                    'status' => 'posted',
                    'created_by_user_id' => $userId,
                ]);
            } catch (\Illuminate\Database\QueryException $e) {
                if ($sourceType !== null && $sourceId !== null) {
                    $existing = JournalEntry::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->where('source_type', $sourceType)
                        ->where('source_id', $sourceId)
                        ->first();
                    if ($existing) {
                        return $existing->load('lines.account');
                    }
                }
                throw $e;
            }

            // 5. Buat Baris Jurnal (JournalEntryLine)
            foreach ($lines as $line) {
                JournalEntryLine::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'journal_entry_id' => $entry->id,
                    'account_id' => (int) $line['account_id'],
                    'branch_id' => $line['branch_id'] ?? $branchId,
                    'debit' => (float) ($line['debit'] ?? 0.0),
                    'credit' => (float) ($line['credit'] ?? 0.0),
                    'description' => $line['description'] ?? $description,
                ]);
            }

            // 6. Tulis Domain Event ke Transactional Outbox
            $envelope = EventEnvelope::create(
                eventType: 'finance.journal_entry.posted',
                aggregateType: 'JournalEntry',
                aggregateId: $entry->id,
                tenantId: $tenantId,
                branchId: $branchId,
                data: [
                    'journal_entry_id' => $entry->id,
                    'entry_number' => $entryNumber,
                    'entry_date' => $date->toDateString(),
                    'total_debit' => $totalDebit,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'reference_number' => $referenceNumber,
                ]
            );
            $this->outboxService->record($envelope);

            return $entry->load('lines.account');
        });
    }

    /**
     * Auto-Journaling untuk Transaksi Penjualan Kasir POS / Online
     * Menghasilkan jurnal pendapatan, pajak, kas/piutang, serta penjurnalan HPP persediaan (Perpetual System)
     */
    public function createSaleJournal(Sale $sale, ?float $cogsOverride = null): JournalEntry
    {
        $tenantId = $sale->tenant_id;
        $branchId = $sale->branch_id;

        // Ambil mapping akun
        $mappings = AccountMapping::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->pluck('account_id', 'event_type')
            ->toArray();

        $revenueAccId = $mappings['sales_revenue'] ?? null;
        $cogsAccId = $mappings['inventory_cogs'] ?? null;
        $invAccId = $mappings['inventory_asset'] ?? null;
        $taxAccId = $mappings['tax_payable'] ?? null;
        $cashAccId = $mappings['cash_account'] ?? null;
        $receivableAccId = $mappings['accounts_receivable'] ?? null;

        if (!$revenueAccId || !$cogsAccId || !$invAccId) {
            throw new RuntimeException("Pemetaan akun standar (Account Mapping) belum lengkap untuk tenant #{$tenantId}.");
        }

        // Hitung total COA HPP dari item penjualan jika tidak di-override
        $totalCogs = $cogsOverride;
        if ($totalCogs === null) {
            $totalCogs = 0.0;
            foreach ($sale->items as $item) {
                $totalCogs += ((float) $item->quantity * (float) $item->unit_cost);
            }
        }

        $lines = [];

        // 1. Pengakuan Kas & Piutang (Debit dipisah proporsional agar tidak terjadi pengakuan ganda)
        $grandTotal = round((float) $sale->grand_total, 4);
        $roundingAmount = round((float) ($sale->rounding_amount ?? 0.0), 4);
        $taxAmount = round((float) ($sale->tax_amount ?? 0.0), 4);
        $paidAmount = min($grandTotal, max(0.0, round((float) $sale->paid_amount, 4)));
        $unpaidAmount = max(0.0, round($grandTotal - $paidAmount, 4));
        $bankAccId = $mappings['bank_account'] ?? null;
        $settlementAccId = $cashAccId ?: $bankAccId;

        if ($paidAmount > 0.0001 && $settlementAccId) {
            $lines[] = [
                'account_id' => $settlementAccId,
                'debit' => $paidAmount,
                'credit' => 0.0,
                'description' => "Penerimaan Kas/Bank Penjualan {$sale->invoice_number}",
            ];
        }

        if ($unpaidAmount > 0.0001 && $receivableAccId) {
            $lines[] = [
                'account_id' => $receivableAccId,
                'debit' => $unpaidAmount,
                'credit' => 0.0,
                'description' => "Piutang Penjualan Tempo {$sale->invoice_number}",
            ];
        } elseif ($paidAmount <= 0.0001 && $grandTotal > 0.0001) {
            $fallbackAccount = $receivableAccId ?: $settlementAccId;
            $lines[] = [
                'account_id' => $fallbackAccount,
                'debit' => $grandTotal,
                'credit' => 0.0,
                'description' => "Piutang Penjualan {$sale->invoice_number}",
            ];
        }

        // 2. Pengakuan Utang Pajak PPN jika ada (Kredit)
        $postedTax = ($taxAmount > 0.0001 && $taxAccId) ? $taxAmount : 0.0;
        if ($postedTax > 0.0001) {
            $lines[] = [
                'account_id' => $taxAccId,
                'debit' => 0.0,
                'credit' => $postedTax,
                'description' => "PPN Keluaran {$sale->invoice_number}",
            ];
        }

        // 3. Pengakuan Pendapatan Bersih (Kredit) — konsisten terhadap grand_total, pajak, dan pembulatan
        $netRevenue = round($grandTotal - $roundingAmount - $postedTax, 4);
        if ($netRevenue > 0.0001) {
            $lines[] = [
                'account_id' => $revenueAccId,
                'debit' => 0.0,
                'credit' => $netRevenue,
                'description' => "Pendapatan Penjualan {$sale->invoice_number}",
            ];
        }

        // 4. Penjurnalan Selisih Pembulatan Kasir (Pembulatan positif = Kredit, negatif = Debit)
        if (abs($roundingAmount) > 0.0001) {
            $roundingAccId = $this->resolveRoundingAccountId($tenantId, $mappings);
            if ($roundingAmount > 0) {
                $lines[] = [
                    'account_id' => $roundingAccId,
                    'debit' => 0.0,
                    'credit' => $roundingAmount,
                    'description' => "Selisih Pembulatan Positif {$sale->invoice_number}",
                ];
            } else {
                $lines[] = [
                    'account_id' => $roundingAccId,
                    'debit' => abs($roundingAmount),
                    'credit' => 0.0,
                    'description' => "Selisih Pembulatan Negatif {$sale->invoice_number}",
                ];
            }
        }

        // 4. Pengakuan Beban Pokok Penjualan (HPP) & Penurunan Persediaan (Perpetual Inventory)
        if ($totalCogs > 0) {
            // Debit: HPP
            $lines[] = [
                'account_id' => $cogsAccId,
                'debit' => $totalCogs,
                'credit' => 0.0,
                'description' => "Beban Pokok Penjualan (HPP) {$sale->invoice_number}",
            ];

            // Kredit: Persediaan Barang Dagang
            $lines[] = [
                'account_id' => $invAccId,
                'debit' => 0.0,
                'credit' => $totalCogs,
                'description' => "Penurunan Persediaan Barang Dagang {$sale->invoice_number}",
            ];
        }

        return $this->postJournal(
            tenantId: $tenantId,
            lines: $lines,
            entryType: 'auto',
            sourceType: 'sale',
            sourceId: $sale->id,
            referenceNumber: $sale->invoice_number,
            description: "Jurnal Otomatis Penjualan {$sale->invoice_number}",
            branchId: $branchId,
            userId: $sale->user_id,
            entryDate: $sale->sale_date ? $sale->sale_date->toDateString() : null
        );
    }

    /**
     * Catat Mutasi Kas/Bank di Buku Besar Kas Terpadu (Universal Cash Book Ledger)
     */
    public function recordFinancialTransaction(
        int $tenantId,
        int $financialAccountId,
        string $direction, // 'in' atau 'out'
        float $amount,
        string $sourceType,
        ?int $sourceId = null,
        ?int $paymentId = null,
        ?string $notes = null,
        ?int $userId = null
    ): FinancialTransaction {
        if ($amount <= 0) {
            throw new InvalidArgumentException("Nominal mutasi kas/bank harus lebih dari 0.");
        }

        if (!in_array($direction, ['in', 'out'], true)) {
            throw new InvalidArgumentException("Arah transaksi tidak valid: {$direction}. Harus 'in' atau 'out'.");
        }

        return DB::transaction(function () use (
            $tenantId,
            $financialAccountId,
            $direction,
            $amount,
            $sourceType,
            $sourceId,
            $paymentId,
            $notes,
            $userId
        ) {
            $account = FinancialAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $financialAccountId)
                ->lockForUpdate()
                ->firstOrFail();

            $currentBalance = (float) $account->current_balance;
            $newBalance = ($direction === 'in')
                ? $currentBalance + $amount
                : $currentBalance - $amount;

            $account->current_balance = $newBalance;
            $account->save();

            $dateStr = Carbon::now()->format('Ymd');
            $countToday = FinancialTransaction::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereDate('created_at', Carbon::today())
                ->count() + 1;

            $trxNumber = sprintf('FTX-%s-%04d', $dateStr, $countToday);

            return FinancialTransaction::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'financial_account_id' => $financialAccountId,
                'transaction_number' => $trxNumber,
                'transaction_date' => Carbon::now(),
                'direction' => $direction,
                'amount' => $amount,
                'balance_after' => $newBalance,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'payment_id' => $paymentId,
                'idempotency_key' => (string) Str::uuid(),
                'notes' => $notes,
                'created_by_user_id' => $userId,
            ]);
        });
    }

    /**
     * Resolusi COA Kas/Bank yang konsisten dengan tipe FinancialAccount fisik yang dipilih (FIN-07).
     */
    public function resolveSettlementCoaId(int $tenantId, int $financialAccountId, ?array $mappings = null): ?int
    {
        $mappings = $mappings ?? AccountMapping::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->pluck('account_id', 'event_type')
            ->toArray();

        $finAccount = FinancialAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $financialAccountId)
            ->first(['id', 'account_type']);

        if ($finAccount && in_array($finAccount->account_type, ['bank', 'ewallet', 'clearing'], true)) {
            $bankId = $mappings['bank_account'] ?? null;
            if ($bankId) {
                return (int) $bankId;
            }
        }

        $cashId = $mappings['cash_account'] ?? $mappings['bank_account'] ?? null;
        return $cashId ? (int) $cashId : null;
    }

    /**
     * Resolusi akun Selisih Pembulatan Kasir (4-2100) dari AccountMapping atau auto-inisialisasi untuk tenant lama.
     */
    protected function resolveRoundingAccountId(int $tenantId, array $mappings): int
    {
        if (!empty($mappings['rounding_variance'])) {
            return (int) $mappings['rounding_variance'];
        }

        $coa = ChartOfAccount::withoutGlobalScopes()->firstOrCreate(
            [
                'tenant_id' => $tenantId,
                'account_code' => '4-2100',
            ],
            [
                'account_name' => 'Selisih Pembulatan Kasir',
                'type' => 'revenue',
                'normal_balance' => 'credit',
                'is_system' => true,
                'is_active' => true,
            ]
        );

        AccountMapping::withoutGlobalScopes()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'event_type' => 'rounding_variance',
            ],
            [
                'account_id' => $coa->id,
                'description' => 'Pemetaan otomatis rounding_variance ke Selisih Pembulatan Kasir',
            ]
        );

        return (int) $coa->id;
    }
}
