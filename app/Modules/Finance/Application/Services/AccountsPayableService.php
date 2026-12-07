<?php

namespace App\Modules\Finance\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Modules\Finance\Domain\Models\AccountMapping;
use App\Modules\Finance\Domain\Models\Payable;
use App\Modules\Sales\Domain\Models\Payment;
use App\Modules\Sales\Domain\Models\PaymentAllocation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class AccountsPayableService
{
    public function __construct(
        protected GeneralLedgerService $glService,
        protected OutboxService $outboxService
    ) {}

    /**
     * Catat Utang Usaha Baru ke Pemasok dari Pembelian / Penerimaan Barang
     */
    public function createFromPurchase(
        int $tenantId,
        int $branchId,
        int $supplierId,
        float $amount,
        ?string $dueDate = null,
        ?int $supplierInvoiceId = null,
        ?string $referenceDoc = null
    ): Payable {
        if ($amount <= 0) {
            throw new InvalidArgumentException("Nominal utang harus lebih besar dari 0.");
        }

        return DB::transaction(function () use (
            $tenantId,
            $branchId,
            $supplierId,
            $amount,
            $dueDate,
            $supplierInvoiceId,
            $referenceDoc
        ) {
            $dateStr = Carbon::now()->format('Ymd');
            $countToday = Payable::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereDate('created_at', Carbon::today())
                ->count() + 1;

            $apNumber = sprintf('AP-%s-%04d', $dateStr, $countToday);
            $finalDueDate = $dueDate ? Carbon::parse($dueDate)->toDateString() : Carbon::now()->addDays(30)->toDateString();

            return Payable::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'supplier_id' => $supplierId,
                'supplier_invoice_id' => $supplierInvoiceId,
                'payable_number' => $apNumber,
                'source_type' => 'supplier_invoice',
                'source_id' => $supplierInvoiceId,
                'issue_date' => Carbon::now()->toDateString(),
                'due_date' => $finalDueDate,
                'original_amount' => $amount,
                'paid_amount' => 0.0,
                'remaining_amount' => $amount,
                'status' => 'unpaid',
                'notes' => $referenceDoc ? "Utang Pemasok untuk Dokumen {$referenceDoc}" : null,
            ]);
        });
    }

    /**
     * Pembayaran Utang ke Pemasok (Payable Settlement)
     */
    public function settlePayment(
        int $tenantId,
        int $payableId,
        float $amount,
        int $paymentMethodId,
        int $financialAccountId,
        ?int $userId = null,
        ?string $notes = null
    ): array {
        if ($amount <= 0) {
            throw new InvalidArgumentException("Nominal pembayaran utang harus lebih dari 0.");
        }

        return DB::transaction(function () use (
            $tenantId,
            $payableId,
            $amount,
            $paymentMethodId,
            $financialAccountId,
            $userId,
            $notes
        ) {
            $payable = Payable::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $payableId)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($payable->status, ['paid', 'written_off'], true)) {
                throw new RuntimeException("Utang #{$payable->payable_number} sudah tidak memiliki saldo terutang.");
            }

            $currentRemaining = (float) $payable->remaining_amount;
            if ($amount > $currentRemaining) {
                throw new InvalidArgumentException(
                    sprintf("Nominal pembayaran (Rp %.2f) melebihi sisa utang (Rp %.2f).", $amount, $currentRemaining)
                );
            }

            $newPaid = (float) $payable->paid_amount + $amount;
            $newRemaining = max(0.0, $currentRemaining - $amount);
            $newStatus = ($newRemaining <= 0) ? 'paid' : 'partially_paid';

            $payable->paid_amount = $newPaid;
            $payable->remaining_amount = $newRemaining;
            $payable->status = $newStatus;
            $payable->save();

            // Sinkronkan paid_amount, outstanding_amount, & status pada supplier_invoices terkait (BF-PROC-003)
            $linkedInvoiceId = $payable->supplier_invoice_id
                ?: ($payable->source_type === 'supplier_invoice' ? $payable->source_id : null);
            if ($linkedInvoiceId) {
                $supplierInvoice = DB::table('supplier_invoices')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $linkedInvoiceId)
                    ->lockForUpdate()
                    ->first();

                if ($supplierInvoice) {
                    $invTotal = (float) $supplierInvoice->total_amount;
                    $invNewPaid = min($invTotal, round((float) $supplierInvoice->paid_amount + $amount, 4));
                    $invNewOutstanding = max(0.0, round($invTotal - $invNewPaid, 4));
                    $invNewStatus = ($invNewOutstanding <= 0.009 || $newStatus === 'paid')
                        ? 'paid'
                        : ($invNewPaid > 0.0001 ? 'partially_paid' : 'unpaid');

                    DB::table('supplier_invoices')
                        ->where('tenant_id', $tenantId)
                        ->where('id', $linkedInvoiceId)
                        ->update([
                            'paid_amount' => $invNewPaid,
                            'outstanding_amount' => $invNewOutstanding,
                            'status' => $invNewStatus,
                            'updated_at' => Carbon::now(),
                        ]);
                }
            }

            // 1. Catat Pengeluaran Dana di Buku Kas/Bank
            $finTrx = $this->glService->recordFinancialTransaction(
                tenantId: $tenantId,
                financialAccountId: $financialAccountId,
                direction: 'out',
                amount: $amount,
                sourceType: 'payable_payment',
                sourceId: $payable->id,
                notes: "Pembayaran Utang Pemasok {$payable->payable_number}",
                userId: $userId
            );

            // 2. Jurnal Double-Entry Otomatis (WAJIB berhasil secara atomik — FIN-01, FIN-03, FIN-07):
            // Debit: Utang Usaha (accounts_payable)
            // Kredit: Kas / Bank sesuai tipe rekening fisik (financial_accounts)
            $mappings = AccountMapping::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->pluck('account_id', 'event_type')
                ->toArray();

            if (empty($mappings['accounts_payable']) || (empty($mappings['cash_account']) && empty($mappings['bank_account']))) {
                $mappings = $this->glService->ensureDefaultAccountMappings($tenantId);
            }

            $settlementAccId = $this->glService->resolveSettlementCoaId($tenantId, $financialAccountId, $mappings);
            $apAccId = !empty($mappings['accounts_payable']) ? (int) $mappings['accounts_payable'] : null;

            if (!$settlementAccId || !$apAccId) {
                throw new RuntimeException(
                    "Pemetaan akun Utang Usaha atau Kas/Bank belum lengkap untuk tenant #{$tenantId}. Pembayaran utang dibatalkan."
                );
            }

            $lines = [
                [
                    'account_id' => $apAccId,
                    'debit' => $amount,
                    'credit' => 0.0,
                    'description' => "Pengurangan Utang Usaha Pemasok {$payable->payable_number}",
                ],
                [
                    'account_id' => $settlementAccId,
                    'debit' => 0.0,
                    'credit' => $amount,
                    'description' => "Pengeluaran Kas/Bank Pembayaran Utang {$payable->payable_number}",
                ],
            ];

            $journal = $this->glService->postJournal(
                tenantId: $tenantId,
                lines: $lines,
                entryType: 'auto',
                sourceType: 'payable_payment',
                sourceId: $finTrx->id,
                referenceNumber: $payable->payable_number,
                description: "Jurnal Pembayaran Utang Pemasok {$payable->payable_number}",
                branchId: $payable->branch_id,
                userId: $userId
            );

            // 3. Domain Event
            $envelope = EventEnvelope::create(
                eventType: 'finance.payable.settled',
                aggregateType: 'Payable',
                aggregateId: $payable->id,
                tenantId: $tenantId,
                branchId: $payable->branch_id,
                data: [
                    'payable_id' => $payable->id,
                    'payable_number' => $payable->payable_number,
                    'settled_amount' => $amount,
                    'remaining_amount' => $newRemaining,
                    'status' => $newStatus,
                ]
            );
            $this->outboxService->record($envelope);

            return [
                'payable' => $payable->fresh(),
                'financial_transaction' => $finTrx,
                'journal_entry' => $journal,
            ];
        });
    }
}
