<?php

namespace App\Modules\Finance\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Core\Support\DocumentSequence;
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

            // 3. Generate Nomor Jurnal secara atomik (aman pada baris kosong awal hari & paralel)
            $dateStr = $date->format('Ymd');
            $prefix = sprintf('JRN-%s-%02d-', $dateStr, $branchId ?? 0);
            $entryNumber = \App\Core\Support\DocumentSequence::next($tenantId, 'journal_entries', 'entry_number', $prefix, 5);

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

        // Ambil mapping akun (auto-inisialisasi SAK EMKM standar jika tenant baru belum memilikinya)
        $mappings = AccountMapping::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->pluck('account_id', 'event_type')
            ->toArray();

        $needsExtraMapping = (
            ((float) ($sale->store_credit_amount ?? 0) > 0.0001 && empty($mappings['customer_store_credit']))
            || ((float) ($sale->marketplace_fee_amount ?? 0) > 0.0001 && empty($mappings['marketplace_fee_expense']))
            || ((float) ($sale->tax_withheld_amount ?? 0) > 0.0001 && empty($mappings['marketplace_withheld_tax']))
        );

        if (empty($mappings['sales_revenue']) || empty($mappings['inventory_cogs']) || empty($mappings['inventory_asset']) || $needsExtraMapping) {
            $mappings = $this->ensureDefaultAccountMappings($tenantId);
        }

        $revenueAccId = $mappings['sales_revenue'] ?? null;
        $cogsAccId = $mappings['inventory_cogs'] ?? null;
        $invAccId = $mappings['inventory_asset'] ?? null;
        $taxAccId = $mappings['tax_payable'] ?? null;
        $cashAccId = $mappings['cash_account'] ?? null;
        $receivableAccId = $mappings['accounts_receivable'] ?? null;

        if (!$revenueAccId || !$cogsAccId || !$invAccId) {
            throw new RuntimeException("Pemetaan akun standar (Account Mapping) belum lengkap untuk tenant #{$tenantId}.");
        }

        // Hitung total COA HPP dari item penjualan (konversi ke satuan dasar jika multi-unit, di-preload sekaligus agar bebas N+1)
        $totalCogs = $cogsOverride;
        if ($totalCogs === null) {
            $totalCogs = 0.0;
            $variantIds = $sale->items->pluck('product_variant_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $baseUnitByVariant = !empty($variantIds)
                ? DB::table('product_variants')
                    ->where('tenant_id', $sale->tenant_id)
                    ->whereIn('id', $variantIds)
                    ->pluck('base_unit_id', 'id')
                : collect();
            $conversionsMap = !empty($variantIds)
                ? DB::table('product_unit_conversions')
                    ->where('tenant_id', $sale->tenant_id)
                    ->whereIn('product_variant_id', $variantIds)
                    ->get(['product_variant_id', 'unit_id', 'conversion_factor'])
                    ->keyBy(fn ($c) => ((int) $c->product_variant_id) . ':' . ((int) $c->unit_id))
                : collect();

            foreach ($sale->items as $item) {
                $baseQty = (float) $item->quantity;
                $unitId = (int) ($item->unit_id ?? 0);
                if ($unitId > 0) {
                    $baseUnitId = (int) ($baseUnitByVariant->get((int) $item->product_variant_id) ?? 0);
                    if ($baseUnitId > 0 && $unitId !== $baseUnitId) {
                        $conv = (float) ($conversionsMap->get(((int) $item->product_variant_id) . ':' . $unitId)?->conversion_factor ?? 0);
                        if ($conv > 0) {
                            $baseQty = round($baseQty * $conv, 6);
                        }
                    }
                }
                $totalCogs += ($baseQty * (float) $item->unit_cost);
            }
        }

        $lines = [];

        // 1. Pengakuan Kas & Piutang (Debit dipisah proporsional agar tidak terjadi pengakuan ganda)
        $grandTotal = round((float) $sale->grand_total, 4);
        $roundingAmount = round((float) ($sale->rounding_amount ?? 0.0), 4);
        $taxAmount = round((float) ($sale->tax_amount ?? 0.0), 4);
        $paidAmount = min($grandTotal, max(0.0, round((float) $sale->paid_amount, 4)));
        $unpaidAmount = max(0.0, round($grandTotal - $paidAmount, 4));
        $storeCreditUsed = min($paidAmount, max(0.0, round((float) ($sale->store_credit_amount ?? 0.0), 4)));
        $marketplaceFee = max(0.0, round((float) ($sale->marketplace_fee_amount ?? 0.0), 4));
        $taxWithheld = max(0.0, round((float) ($sale->tax_withheld_amount ?? 0.0), 4));
        $cashOrBankPaid = max(0.0, round($paidAmount - $storeCreditUsed - $marketplaceFee - $taxWithheld, 4));
        $bankAccId = $mappings['bank_account'] ?? null;
        $settlementAccId = $cashAccId ?: $bankAccId;
        $storeCreditAccId = $mappings['customer_store_credit'] ?? null;
        $mpFeeAccId = $mappings['marketplace_fee_expense'] ?? null;
        $mpTaxAccId = $mappings['marketplace_withheld_tax'] ?? null;

        if ($cashOrBankPaid > 0.0001 && $settlementAccId) {
            $lines[] = [
                'account_id' => $settlementAccId,
                'debit' => $cashOrBankPaid,
                'credit' => 0.0,
                'description' => "Penerimaan Kas/Bank Penjualan {$sale->invoice_number}",
            ];
        }

        if ($storeCreditUsed > 0.0001 && $storeCreditAccId) {
            $lines[] = [
                'account_id' => $storeCreditAccId,
                'debit' => $storeCreditUsed,
                'credit' => 0.0,
                'description' => "Redeem Store Credit Pelanggan {$sale->invoice_number}",
            ];
        }

        if ($marketplaceFee > 0.0001 && $mpFeeAccId) {
            $lines[] = [
                'account_id' => $mpFeeAccId,
                'debit' => $marketplaceFee,
                'credit' => 0.0,
                'description' => "Beban Komisi Marketplace {$sale->invoice_number}",
            ];
        }

        if ($taxWithheld > 0.0001 && $mpTaxAccId) {
            $lines[] = [
                'account_id' => $mpTaxAccId,
                'debit' => $taxWithheld,
                'credit' => 0.0,
                'description' => "Pajak Dipungut Marketplace {$sale->invoice_number}",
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
            $ftxPrefix = "FTX-{$dateStr}-";
            $trxNumber = DocumentSequence::next($tenantId, 'financial_transactions', 'transaction_number', $ftxPrefix, 4);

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

    /**
     * Pastikan COA standar SAK EMKM dan AccountMapping inti tersedia untuk tenant.
     *
     * @return array<string, int>
     */
    public function ensureDefaultAccountMappings(int $tenantId): array
    {
        $standardAccounts = [
            'cash_account' => ['1-1100', 'Kas Utama', 'asset', 'debit'],
            'bank_account' => ['1-1200', 'Bank Operasional', 'asset', 'debit'],
            'accounts_receivable' => ['1-1300', 'Piutang Usaha', 'asset', 'debit'],
            'inventory_asset' => ['1-1400', 'Persediaan Barang Dagang', 'asset', 'debit'],
            'supplier_credit_note' => ['1-1500', 'Klaim / Kredit Pemasok (Supplier Credit Note)', 'asset', 'debit'],
            'marketplace_withheld_tax' => ['1-1600', 'Pajak Dipungut Marketplace (Withheld Tax)', 'asset', 'debit'],
            'accounts_payable' => ['2-1100', 'Utang Usaha', 'liability', 'credit'],
            'tax_payable' => ['2-1200', 'Utang PPN Keluaran', 'liability', 'credit'],
            'grni' => ['2-1300', 'Barang Diterima Belum Difakturkan (GRNI)', 'liability', 'credit'],
            'customer_store_credit' => ['2-1400', 'Deposit / Store Credit Pelanggan', 'liability', 'credit'],
            'retained_earnings' => ['3-1200', 'Laba Ditahan', 'equity', 'credit'],
            'sales_revenue' => ['4-1100', 'Pendapatan Penjualan', 'revenue', 'credit'],
            'sales_return' => ['4-1200', 'Retur Penjualan', 'revenue', 'debit'],
            'inventory_cogs' => ['5-1100', 'Beban Pokok Penjualan (HPP)', 'expense', 'debit'],
            'inventory_adjustment' => ['5-2900', 'Selisih Penyesuaian Persediaan', 'expense', 'debit'],
            'marketplace_fee_expense' => ['6-1200', 'Beban Komisi & Biaya Marketplace', 'expense', 'debit'],
        ];

        $existingMappings = AccountMapping::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->pluck('account_id', 'event_type')
            ->toArray();

        foreach ($standardAccounts as $eventType => [$code, $name, $type, $normalBalance]) {
            if (!empty($existingMappings[$eventType])) {
                continue;
            }

            $coa = ChartOfAccount::withoutGlobalScopes()->firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'account_code' => $code,
                ],
                [
                    'account_name' => $name,
                    'type' => $type,
                    'normal_balance' => $normalBalance,
                    'is_system' => true,
                    'is_active' => true,
                ]
            );

            AccountMapping::withoutGlobalScopes()->updateOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'event_type' => $eventType,
                ],
                [
                    'account_id' => $coa->id,
                    'description' => "Pemetaan otomatis {$eventType} ({$code})",
                ]
            );

            $existingMappings[$eventType] = (int) $coa->id;
        }

        return $existingMappings;
    }

    /**
     * Resolusi FinancialAccount kas/bank default tenant untuk pencatatan buku kas (financial_transactions).
     */
    public function resolveDefaultFinancialAccountId(int $tenantId, bool $isCash = true, ?int $branchId = null): int
    {
        $preferredTypes = $isCash ? ['cash'] : ['bank', 'ewallet', 'clearing'];

        $account = FinancialAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('account_type', $preferredTypes)
            ->orderBy('id')
            ->first();

        if (!$account) {
            $account = FinancialAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->orderBy('id')
                ->first();
        }

        if ($account) {
            return (int) $account->id;
        }

        $created = FinancialAccount::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'account_code' => $isCash ? 'KAS-01' : 'BANK-01',
            'account_name' => $isCash ? 'Kas Utama Toko' : 'Rekening Bank Operasional',
            'account_type' => $isCash ? 'cash' : 'bank',
            'currency_code' => 'IDR',
            'current_balance' => 0.0,
            'is_active' => true,
        ]);

        return (int) $created->id;
    }

    /**
     * Jurnal Pembalik Penuh untuk Pembatalan (Void) Transaksi Penjualan.
     */
    public function createVoidSaleJournal(Sale $sale, ?int $userId = null): ?JournalEntry
    {
        $tenantId = (int) $sale->tenant_id;
        $original = JournalEntry::withoutGlobalScopes()
            ->with('lines')
            ->where('tenant_id', $tenantId)
            ->where('source_type', 'sale')
            ->where('source_id', $sale->id)
            ->where('status', 'posted')
            ->first();

        if (!$original || $original->lines->isEmpty()) {
            return null;
        }

        $reversalLines = [];
        foreach ($original->lines as $line) {
            $origDebit = round((float) $line->debit, 4);
            $origCredit = round((float) $line->credit, 4);
            if ($origDebit <= 0.0001 && $origCredit <= 0.0001) {
                continue;
            }
            $reversalLines[] = [
                'account_id' => (int) $line->account_id,
                'debit' => $origCredit,
                'credit' => $origDebit,
                'description' => "Void {$sale->invoice_number}: {$line->description}",
                'branch_id' => $line->branch_id ? (int) $line->branch_id : (int) $sale->branch_id,
            ];
        }

        if (empty($reversalLines)) {
            return null;
        }

        return $this->postJournal(
            tenantId: $tenantId,
            lines: $reversalLines,
            entryType: 'auto',
            sourceType: 'sale_void',
            sourceId: (int) $sale->id,
            referenceNumber: "VOID-{$sale->invoice_number}",
            description: "Jurnal Pembalik Void Penjualan {$sale->invoice_number}",
            branchId: (int) $sale->branch_id,
            userId: $userId ?? $sale->user_id
        );
    }

    /**
     * Jurnal Otomatis Retur Penjualan (Dr Retur Penjualan + Dr PPN / Cr Kas atau Piutang; + Dr Persediaan / Cr HPP jika layak jual).
     */
    public function createSalesReturnJournal(
        int $tenantId,
        int $returnId,
        string $returnNumber,
        float $netRefundRevenue,
        float $taxRefund,
        float $totalRefundAmount,
        float $restockedCogs = 0.0,
        bool $reducesReceivable = false,
        ?int $branchId = null,
        ?int $userId = null,
        float $arReductionAmount = 0.0,
        float $cashRefundAmount = 0.0,
        float $storeCreditAmount = 0.0,
        ?int $settlementCoaId = null
    ): ?JournalEntry {
        $totalRefundAmount = round($totalRefundAmount, 4);
        $taxRefund = round(max(0.0, $taxRefund), 4);
        $netRefundRevenue = round(max(0.0, $netRefundRevenue), 4);
        $restockedCogs = round(max(0.0, $restockedCogs), 4);
        $arReductionAmount = round(max(0.0, $arReductionAmount), 4);
        $cashRefundAmount = round(max(0.0, $cashRefundAmount), 4);
        $storeCreditAmount = round(max(0.0, $storeCreditAmount), 4);

        if ($totalRefundAmount <= 0.0001 && $restockedCogs <= 0.0001) {
            return null;
        }

        $mappings = $this->ensureDefaultAccountMappings($tenantId);
        $returnAccId = $mappings['sales_return'] ?? $mappings['sales_revenue'];
        $taxAccId = $mappings['tax_payable'] ?? null;
        $arAccId = $mappings['accounts_receivable'] ?? $mappings['cash_account'];
        $cashOrBankAccId = $settlementCoaId ?: ($mappings['cash_account'] ?? $mappings['bank_account']);
        $storeCreditAccId = $mappings['customer_store_credit'] ?? $mappings['accounts_payable'];
        $invAccId = $mappings['inventory_asset'];
        $cogsAccId = $mappings['inventory_cogs'];

        $lines = [];

        if ($totalRefundAmount > 0.0001) {
            $postedTax = ($taxRefund > 0.0001 && $taxAccId) ? min($taxRefund, $totalRefundAmount) : 0.0;
            $postedNet = round($totalRefundAmount - $postedTax, 4);

            if ($postedNet > 0.0001) {
                $lines[] = [
                    'account_id' => $returnAccId,
                    'debit' => $postedNet,
                    'credit' => 0.0,
                    'description' => "Retur Penjualan {$returnNumber}",
                ];
            }

            if ($postedTax > 0.0001) {
                $lines[] = [
                    'account_id' => $taxAccId,
                    'debit' => $postedTax,
                    'credit' => 0.0,
                    'description' => "Pembalikan PPN Keluaran Retur {$returnNumber}",
                ];
            }

            $splitTotal = round($arReductionAmount + $cashRefundAmount + $storeCreditAmount, 4);
            if ($splitTotal > 0.0001) {
                if ($arReductionAmount > 0.0001) {
                    $lines[] = [
                        'account_id' => $arAccId,
                        'debit' => 0.0,
                        'credit' => $arReductionAmount,
                        'description' => "Pengurangan Piutang Retur {$returnNumber}",
                    ];
                }
                if ($cashRefundAmount > 0.0001) {
                    $lines[] = [
                        'account_id' => $cashOrBankAccId,
                        'debit' => 0.0,
                        'credit' => $cashRefundAmount,
                        'description' => "Pengembalian Dana Retur {$returnNumber}",
                    ];
                }
                if ($storeCreditAmount > 0.0001) {
                    $lines[] = [
                        'account_id' => $storeCreditAccId,
                        'debit' => 0.0,
                        'credit' => $storeCreditAmount,
                        'description' => "Kewajiban Store Credit Pelanggan Retur {$returnNumber}",
                    ];
                }
            } else {
                $fallbackAccId = $reducesReceivable ? $arAccId : $cashOrBankAccId;
                $lines[] = [
                    'account_id' => $fallbackAccId,
                    'debit' => 0.0,
                    'credit' => $totalRefundAmount,
                    'description' => $reducesReceivable
                        ? "Pengurangan Piutang Retur {$returnNumber}"
                        : "Pengembalian Dana Retur {$returnNumber}",
                ];
            }
        }

        if ($restockedCogs > 0.0001) {
            $lines[] = [
                'account_id' => $invAccId,
                'debit' => $restockedCogs,
                'credit' => 0.0,
                'description' => "Pengembalian Persediaan Layak Jual Retur {$returnNumber}",
            ];
            $lines[] = [
                'account_id' => $cogsAccId,
                'debit' => 0.0,
                'credit' => $restockedCogs,
                'description' => "Pembalikan HPP Retur {$returnNumber}",
            ];
        }

        if (empty($lines)) {
            return null;
        }

        return $this->postJournal(
            tenantId: $tenantId,
            lines: $lines,
            entryType: 'auto',
            sourceType: 'sales_return',
            sourceId: $returnId,
            referenceNumber: $returnNumber,
            description: "Jurnal Otomatis Retur Penjualan {$returnNumber}",
            branchId: $branchId,
            userId: $userId
        );
    }

    /**
     * Jurnal Otomatis Penyesuaian Stok Manual (/inventory/adjust).
     */
    public function createInventoryAdjustmentJournal(
        int $tenantId,
        int $transactionId,
        string $referenceNumber,
        float $costDelta,
        ?int $branchId = null,
        ?int $userId = null,
        ?string $notes = null
    ): ?JournalEntry {
        $absCost = round(abs($costDelta), 4);
        if ($absCost <= 0.0001) {
            return null;
        }

        $mappings = $this->ensureDefaultAccountMappings($tenantId);
        $invAccId = $mappings['inventory_asset'];
        $adjAccId = $mappings['inventory_adjustment'];

        $lines = $costDelta > 0
            ? [
                [
                    'account_id' => $invAccId,
                    'debit' => $absCost,
                    'credit' => 0.0,
                    'description' => "Penambahan Persediaan Manual ({$referenceNumber})",
                ],
                [
                    'account_id' => $adjAccId,
                    'debit' => 0.0,
                    'credit' => $absCost,
                    'description' => "Selisih Penyesuaian Stok Masuk ({$referenceNumber})",
                ],
            ]
            : [
                [
                    'account_id' => $adjAccId,
                    'debit' => $absCost,
                    'credit' => 0.0,
                    'description' => "Beban Selisih Penyesuaian Stok Keluar ({$referenceNumber})",
                ],
                [
                    'account_id' => $invAccId,
                    'debit' => 0.0,
                    'credit' => $absCost,
                    'description' => "Pengurangan Persediaan Manual ({$referenceNumber})",
                ],
            ];

        return $this->postJournal(
            tenantId: $tenantId,
            lines: $lines,
            entryType: 'adjusting',
            sourceType: 'inventory_adjustment',
            sourceId: $transactionId,
            referenceNumber: $referenceNumber,
            description: $notes ?: "Jurnal Penyesuaian Stok {$referenceNumber}",
            branchId: $branchId,
            userId: $userId
        );
    }

    /**
     * Tutup Periode Akuntansi (Period Close) & Opsional Jurnal Penutup Tahun Buku ke Laba Ditahan (3-1200).
     */
    public function closeAccountingPeriod(
        int $tenantId,
        string $periodName,
        string $startDate,
        string $endDate,
        ?int $userId = null,
        bool $postClosingJournal = false
    ): array {
        $start = Carbon::parse($startDate)->toDateString();
        $end = Carbon::parse($endDate)->toDateString();
        if ($start > $end) {
            throw new InvalidArgumentException('Tanggal mulai periode tidak boleh melebihi tanggal akhir.');
        }

        return DB::transaction(function () use ($tenantId, $periodName, $start, $end, $userId, $postClosingJournal) {
            $overlappingPeriods = AccountingPeriod::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('start_date', '<=', $end)
                ->where('end_date', '>=', $start)
                ->lockForUpdate()
                ->get();

            $period = null;
            foreach ($overlappingPeriods as $existing) {
                $existingStart = Carbon::parse($existing->start_date)->toDateString();
                $existingEnd = Carbon::parse($existing->end_date)->toDateString();
                if ($existingStart === $start && $existingEnd === $end) {
                    $period = $existing;
                    continue;
                }
                throw new RuntimeException(
                    "Rentang periode {$start} s/d {$end} bertumpang-tindih dengan periode '{$existing->period_name}' ({$existingStart} s/d {$existingEnd})."
                );
            }

            if ($period && $period->status === 'closed') {
                throw new RuntimeException("Periode akuntansi '{$period->period_name}' sudah ditutup.");
            }

            if (!$period) {
                $period = AccountingPeriod::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'period_name' => $periodName,
                    'start_date' => $start,
                    'end_date' => $end,
                    'status' => 'open',
                ]);
            }

            $closingJournal = null;
            if ($postClosingJournal) {
                $mappings = $this->ensureDefaultAccountMappings($tenantId);
                $retainedAccId = $mappings['retained_earnings'];

                $revExpAccounts = ChartOfAccount::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('type', ['revenue', 'expense'])
                    ->where('is_active', true)
                    ->get();

                $accountIds = $revExpAccounts->pluck('id')->all();
                $aggregatedLines = empty($accountIds)
                    ? collect()
                    : DB::table('journal_entry_lines')
                        ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                        ->where('journal_entry_lines.tenant_id', $tenantId)
                        ->whereIn('journal_entry_lines.account_id', $accountIds)
                        ->where('journal_entries.status', 'posted')
                        ->whereBetween('journal_entries.entry_date', [$start, $end])
                        ->groupBy('journal_entry_lines.account_id')
                        ->selectRaw('journal_entry_lines.account_id, COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
                        ->get()
                        ->keyBy('account_id');

                $lines = [];
                $netIncome = 0.0;

                foreach ($revExpAccounts as $acc) {
                    $agg = $aggregatedLines->get($acc->id);
                    $debit = (float) ($agg->total_debit ?? 0);
                    $credit = (float) ($agg->total_credit ?? 0);

                    $netCredit = round($credit - $debit, 4);
                    if (abs($netCredit) <= 0.0001) {
                        continue;
                    }

                    $netIncome += $netCredit;

                    if ($netCredit > 0) {
                        $lines[] = [
                            'account_id' => (int) $acc->id,
                            'debit' => $netCredit,
                            'credit' => 0.0,
                            'description' => "Penutupan {$acc->account_name} ({$periodName})",
                        ];
                    } else {
                        $lines[] = [
                            'account_id' => (int) $acc->id,
                            'debit' => 0.0,
                            'credit' => abs($netCredit),
                            'description' => "Penutupan {$acc->account_name} ({$periodName})",
                        ];
                    }
                }

                $netIncome = round($netIncome, 4);
                if (!empty($lines) && abs($netIncome) > 0.0001) {
                    $lines[] = $netIncome > 0
                        ? [
                            'account_id' => $retainedAccId,
                            'debit' => 0.0,
                            'credit' => $netIncome,
                            'description' => "Transfer Laba Bersih {$periodName} ke Laba Ditahan",
                        ]
                        : [
                            'account_id' => $retainedAccId,
                            'debit' => abs($netIncome),
                            'credit' => 0.0,
                            'description' => "Transfer Rugi Bersih {$periodName} ke Laba Ditahan",
                        ];

                    $closingJournal = $this->postJournal(
                        tenantId: $tenantId,
                        lines: $lines,
                        entryType: 'closing',
                        sourceType: 'period_close',
                        sourceId: (int) $period->id,
                        referenceNumber: "CLOSE-{$end}",
                        description: "Jurnal Penutup Periode {$periodName}",
                        userId: $userId,
                        entryDate: $end
                    );
                }
            }

            $period->update([
                'status' => 'closed',
                'closed_at' => Carbon::now(),
                'closed_by_user_id' => $userId,
            ]);

            return [
                'period' => $period->fresh(),
                'closing_journal' => $closingJournal,
            ];
        });
    }

    /**
     * Posting Jurnal Saldo Awal Persediaan (Dr 1-1400 Persediaan / Cr 3-1100 Modal Disetor)
     */
    public function postOpeningInventoryJournal(
        int $tenantId,
        float $totalValue,
        string $sourceType,
        int $sourceId,
        ?int $branchId = null,
        ?int $userId = null,
        string $description = 'Saldo Awal Persediaan'
    ): ?JournalEntry {
        $amount = round($totalValue, 4);
        if ($amount <= 0.0001) {
            return null;
        }

        $mappings = AccountMapping::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->pluck('account_id', 'event_type')
            ->toArray();
        if (empty($mappings['inventory_asset'])) {
            $mappings = $this->ensureDefaultAccountMappings($tenantId);
        }
        $inventoryAccId = $mappings['inventory_asset'] ?? null;
        $equityAccId = (int) (DB::table('chart_of_accounts')
            ->where('tenant_id', $tenantId)
            ->where('account_code', '3-1100')
            ->value('id') ?? 0);

        if (!$inventoryAccId || $equityAccId <= 0) {
            return null;
        }

        return $this->postJournal(
            tenantId: $tenantId,
            lines: [
                [
                    'account_id' => $inventoryAccId,
                    'debit' => $amount,
                    'credit' => 0.0,
                    'description' => $description,
                ],
                [
                    'account_id' => $equityAccId,
                    'debit' => 0.0,
                    'credit' => $amount,
                    'description' => $description,
                ],
            ],
            entryType: 'opening',
            sourceType: $sourceType,
            sourceId: $sourceId,
            referenceNumber: 'OPEN-INV-' . $sourceId,
            description: $description,
            branchId: $branchId,
            userId: $userId
        );
    }
}
