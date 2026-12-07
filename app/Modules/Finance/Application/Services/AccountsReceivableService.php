<?php

namespace App\Modules\Finance\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Modules\Finance\Domain\Models\AccountMapping;
use App\Modules\Finance\Domain\Models\Receivable;
use App\Modules\Sales\Domain\Models\Payment;
use App\Modules\Sales\Domain\Models\PaymentAllocation;
use App\Modules\Sales\Domain\Models\PaymentMethod;
use App\Modules\Sales\Domain\Models\Sale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class AccountsReceivableService
{
    public function __construct(
        protected GeneralLedgerService $glService,
        protected OutboxService $outboxService
    ) {}

    /**
     * Catat Tagihan Piutang Baru dari Penjualan Tempo / Kredit
     */
    public function createFromSale(Sale $sale, ?string $dueDate = null): Receivable
    {
        $tenantId = $sale->tenant_id;
        $branchId = $sale->branch_id;
        $customerId = $sale->customer_id;

        if (!$customerId) {
            throw new RuntimeException("Penjualan piutang harus terhubung dengan pelanggan terdaftar (bukan Guest).");
        }

        $unpaid = (float) $sale->grand_total - (float) $sale->paid_amount;
        if ($unpaid <= 0) {
            throw new InvalidArgumentException("Penjualan sudah lunas, piutang tidak dapat diterbitkan.");
        }

        return DB::transaction(function () use ($tenantId, $branchId, $customerId, $sale, $unpaid, $dueDate) {
            $dateStr = Carbon::now()->format('Ymd');
            $countToday = Receivable::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereDate('created_at', Carbon::today())
                ->count() + 1;

            $arNumber = sprintf('AR-%s-%04d', $dateStr, $countToday);
            $finalDueDate = $dueDate ? Carbon::parse($dueDate)->toDateString() : Carbon::now()->addDays(30)->toDateString();

            $receivable = Receivable::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'customer_id' => $customerId,
                'receivable_number' => $arNumber,
                'source_type' => 'sale',
                'source_id' => $sale->id,
                'sale_id' => $sale->id,
                'issue_date' => Carbon::now()->toDateString(),
                'due_date' => $finalDueDate,
                'original_amount' => $unpaid,
                'paid_amount' => 0.0,
                'remaining_amount' => $unpaid,
                'status' => 'unpaid',
                'notes' => "Piutang Penjualan Faktur {$sale->invoice_number}",
            ]);

            // Hanya buat jurnal piutang bila jurnal penjualan (source_type='sale') belum memposting piutang atas faktur ini
            $saleJournalExists = \App\Modules\Finance\Domain\Models\JournalEntry::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('source_type', 'sale')
                ->where('source_id', $sale->id)
                ->where('status', 'posted')
                ->exists();

            $mappings = AccountMapping::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->pluck('account_id', 'event_type')
                ->toArray();

            if (empty($mappings['accounts_receivable']) || (empty($mappings['cash_account']) && empty($mappings['bank_account']))) {
                $mappings = $this->glService->ensureDefaultAccountMappings($tenantId);
            }

            $arAccId = $mappings['accounts_receivable'] ?? null;
            $salesAccId = $mappings['sales_revenue'] ?? null;

            if (!$saleJournalExists && $arAccId && $salesAccId) {
                $this->glService->postJournal(
                    tenantId: $tenantId,
                    lines: [
                        [
                            'account_id' => $arAccId,
                            'debit' => $unpaid,
                            'credit' => 0.0,
                            'description' => "Piutang Penjualan Tempo {$arNumber} (Faktur {$sale->invoice_number})",
                        ],
                        [
                            'account_id' => $salesAccId,
                            'debit' => 0.0,
                            'credit' => $unpaid,
                            'description' => "Pengakuan Penjualan Kredit {$sale->invoice_number}",
                        ],
                    ],
                    entryType: 'auto',
                    sourceType: 'receivable',
                    sourceId: $receivable->id,
                    referenceNumber: $arNumber,
                    description: "Jurnal Penerbitan Piutang {$arNumber} - {$sale->invoice_number}",
                    branchId: $branchId,
                    userId: $sale->user_id
                );
            }

            $this->outboxService->record(EventEnvelope::create(
                eventType: 'finance.receivable.created',
                aggregateType: 'Receivable',
                aggregateId: $receivable->id,
                tenantId: $tenantId,
                branchId: $branchId,
                data: [
                    'receivable_id' => $receivable->id,
                    'receivable_number' => $arNumber,
                    'sale_id' => $sale->id,
                    'customer_id' => $customerId,
                    'original_amount' => $unpaid,
                    'due_date' => $finalDueDate,
                ]
            ));

            return $receivable;
        });
    }

    /**
     * Pelunasan / Pembayaran Cicilan Piutang (Receivable Collection)
     */
    public function collectPayment(
        int $tenantId,
        int $receivableId,
        float $amount,
        int $paymentMethodId,
        int $financialAccountId,
        ?int $userId = null,
        ?string $notes = null
    ): array {
        if ($amount <= 0) {
            throw new InvalidArgumentException("Nominal pelunasan piutang harus lebih dari 0.");
        }

        return DB::transaction(function () use (
            $tenantId,
            $receivableId,
            $amount,
            $paymentMethodId,
            $financialAccountId,
            $userId,
            $notes
        ) {
            $receivable = Receivable::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $receivableId)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($receivable->status, ['paid', 'written_off'], true)) {
                throw new RuntimeException("Piutang #{$receivable->receivable_number} sudah tidak memiliki saldo terutang.");
            }

            $currentRemaining = (float) $receivable->remaining_amount;
            if ($amount > $currentRemaining) {
                throw new InvalidArgumentException(
                    sprintf("Nominal pembayaran (Rp %.2f) melebihi sisa piutang (Rp %.2f).", $amount, $currentRemaining)
                );
            }

            $newPaid = (float) $receivable->paid_amount + $amount;
            $newRemaining = max(0.0, $currentRemaining - $amount);
            $newStatus = ($newRemaining <= 0) ? 'paid' : 'partially_paid';

            $receivable->paid_amount = $newPaid;
            $receivable->remaining_amount = $newRemaining;
            $receivable->status = $newStatus;
            $receivable->save();

            // Sinkronkan paid_amount & payment_status pada transaksi penjualan terkait (BF-PAY-002)
            $linkedSaleId = $receivable->sale_id ?: ($receivable->source_type === 'sale' ? $receivable->source_id : null);
            if ($linkedSaleId) {
                $saleRow = Sale::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('id', $linkedSaleId)
                    ->lockForUpdate()
                    ->first();

                if ($saleRow) {
                    $saleGrandTotal = (float) $saleRow->grand_total;
                    $saleNewPaid = min($saleGrandTotal, round((float) $saleRow->paid_amount + $amount, 4));
                    $salePaymentStatus = ($saleNewPaid >= ($saleGrandTotal - 0.009) || $newStatus === 'paid')
                        ? 'paid'
                        : ($saleNewPaid > 0.0001 ? 'partially_paid' : 'unpaid');

                    $saleRow->paid_amount = $saleNewPaid;
                    $saleRow->payment_status = $salePaymentStatus;
                    $saleRow->save();
                }
            }

            // 1. Catat ke Tabel Payments & Allocations
            $dateStr = Carbon::now()->format('Ymd');
            $countToday = Payment::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereDate('created_at', Carbon::today())
                ->count() + 1;

            $payNumber = sprintf('PAY-AR-%s-%04d', $dateStr, $countToday);

            $payment = Payment::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'payment_number' => $payNumber,
                'payment_method_id' => $paymentMethodId,
                'payment_date' => Carbon::now(),
                'tender_amount' => $amount,
                'change_amount' => 0.0,
                'net_amount' => $amount,
                'payment_type' => 'receivable_collection',
                'reference_number' => $receivable->receivable_number,
                'status' => 'completed',
                'idempotency_key' => (string) Str::uuid(),
                'user_id' => $userId ?? 1,
            ]);

            PaymentAllocation::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'payment_id' => $payment->id,
                'allocatable_type' => 'receivable',
                'allocatable_id' => $receivable->id,
                'amount' => $amount,
            ]);

            // 2. Catat Mutasi Kas/Bank di Buku Besar Kas
            $finTrx = $this->glService->recordFinancialTransaction(
                tenantId: $tenantId,
                financialAccountId: $financialAccountId,
                direction: 'in',
                amount: $amount,
                sourceType: 'receivable_payment',
                sourceId: $payment->id,
                paymentId: $payment->id,
                notes: "Pelunasan Piutang {$receivable->receivable_number}",
                userId: $userId
            );

            // 3. Jurnal Double-Entry Otomatis (WAJIB berhasil secara atomik — FIN-01, FIN-03, FIN-07):
            // Debit: Kas/Bank sesuai tipe rekening fisik (financial_accounts)
            // Kredit: Piutang Usaha (accounts_receivable)
            $mappings = AccountMapping::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->pluck('account_id', 'event_type')
                ->toArray();

            if (empty($mappings['accounts_receivable']) || (empty($mappings['cash_account']) && empty($mappings['bank_account']))) {
                $mappings = $this->glService->ensureDefaultAccountMappings($tenantId);
            }

            $settlementAccId = $this->glService->resolveSettlementCoaId($tenantId, $financialAccountId, $mappings);
            $arAccId = !empty($mappings['accounts_receivable']) ? (int) $mappings['accounts_receivable'] : null;

            if (!$settlementAccId || !$arAccId) {
                throw new RuntimeException(
                    "Pemetaan akun Kas/Bank atau Piutang Usaha belum lengkap untuk tenant #{$tenantId}. Pelunasan piutang dibatalkan."
                );
            }

            $lines = [
                [
                    'account_id' => $settlementAccId,
                    'debit' => $amount,
                    'credit' => 0.0,
                    'description' => "Penerimaan Kas/Bank Pelunasan Piutang {$receivable->receivable_number}",
                ],
                [
                    'account_id' => $arAccId,
                    'debit' => 0.0,
                    'credit' => $amount,
                    'description' => "Pengurangan Piutang Usaha {$receivable->receivable_number}",
                ],
            ];

            $journal = $this->glService->postJournal(
                tenantId: $tenantId,
                lines: $lines,
                entryType: 'auto',
                sourceType: 'receivable_payment',
                sourceId: $payment->id,
                referenceNumber: $receivable->receivable_number,
                description: "Jurnal Pelunasan Piutang {$receivable->receivable_number}",
                branchId: $receivable->branch_id,
                userId: $userId
            );

            // 4. Domain Event
            $envelope = EventEnvelope::create(
                eventType: 'finance.receivable.collected',
                aggregateType: 'Receivable',
                aggregateId: $receivable->id,
                tenantId: $tenantId,
                branchId: $receivable->branch_id,
                data: [
                    'receivable_id' => $receivable->id,
                    'receivable_number' => $receivable->receivable_number,
                    'collected_amount' => $amount,
                    'remaining_amount' => $newRemaining,
                    'status' => $newStatus,
                ]
            );
            $this->outboxService->record($envelope);

            return [
                'receivable' => $receivable->fresh(),
                'payment' => $payment,
                'financial_transaction' => $finTrx,
                'journal_entry' => $journal,
            ];
        });
    }
}
