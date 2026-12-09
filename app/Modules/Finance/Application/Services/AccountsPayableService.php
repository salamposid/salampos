<?php

namespace App\Modules\Finance\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Core\Support\DocumentSequence;
use App\Modules\Finance\Domain\Models\AccountMapping;
use App\Modules\Finance\Domain\Models\Payable;
use App\Modules\Procurement\Domain\Models\SupplierCreditNote;
use App\Modules\Procurement\Domain\Models\SupplierCreditNoteRedemption;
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
            $apNumber = \App\Core\Support\DocumentSequence::next($tenantId, 'payables', 'payable_number', "AP-{$dateStr}-", 4);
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
            $newRemaining = max(0.0, round($currentRemaining - $amount, 4));
            $newStatus = ($newRemaining <= 0.009) ? 'paid' : 'partially_paid';
            if ($newStatus === 'paid') {
                $newRemaining = 0.0;
            }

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

    /**
     * Gunakan saldo Supplier Credit Note untuk mengurangi tagihan Payable / Supplier Invoice pemasok yang sama.
     * Jurnal: Dr Utang Usaha (2-1100) / Cr Klaim Kredit Pemasok (1-1500).
     */
    public function redeemCreditNote(
        int $tenantId,
        int $creditNoteId,
        int $payableId,
        float $amount,
        ?int $userId = null,
        ?string $idempotencyKey = null,
        ?string $notes = null
    ): array {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal penggunaan credit note harus lebih besar dari 0.');
        }

        $normalizedKey = $idempotencyKey !== null && trim($idempotencyKey) !== '' ? trim($idempotencyKey) : null;

        return DB::transaction(function () use (
            $tenantId,
            $creditNoteId,
            $payableId,
            $amount,
            $userId,
            $normalizedKey,
            $notes
        ) {
            if ($normalizedKey !== null) {
                $existing = SupplierCreditNoteRedemption::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('idempotency_key', $normalizedKey)
                    ->first();
                if ($existing) {
                    return [
                        'redemption' => $existing,
                        'credit_note' => SupplierCreditNote::withoutGlobalScopes()->find($existing->supplier_credit_note_id),
                        'payable' => Payable::withoutGlobalScopes()->find($existing->payable_id),
                        'idempotent' => true,
                    ];
                }
            }

            $creditNote = SupplierCreditNote::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $creditNoteId)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($creditNote->status, ['active', 'partially_applied'], true) || (float) $creditNote->remaining_amount <= 0.0001) {
                throw new RuntimeException('Nota kredit pemasok sudah habis atau tidak aktif.');
            }

            $payable = Payable::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $payableId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $payable->supplier_id !== (int) $creditNote->supplier_id) {
                throw new RuntimeException('Nota kredit hanya dapat digunakan untuk pemasok yang sama.');
            }

            if (in_array($payable->status, ['paid', 'voided'], true) || (float) $payable->remaining_amount <= 0.0001) {
                throw new RuntimeException('Tagihan hutang / invoice sudah lunas atau dibatalkan.');
            }

            $redeemAmount = round($amount, 4);
            if ($redeemAmount - (float) $creditNote->remaining_amount > 0.0001) {
                throw new RuntimeException('Nominal melebihi sisa saldo nota kredit pemasok.');
            }
            if ($redeemAmount - (float) $payable->remaining_amount > 0.0001) {
                throw new RuntimeException('Nominal melebihi sisa tagihan hutang yang dipilih.');
            }

            // 1. Kurangi sisa saldo SupplierCreditNote
            $newCnRemaining = max(0.0, round((float) $creditNote->remaining_amount - $redeemAmount, 4));
            $newCnStatus = $newCnRemaining <= 0.0001 ? 'fully_applied' : 'partially_applied';
            if ($newCnStatus === 'fully_applied') {
                $newCnRemaining = 0.0;
            }
            $creditNote->update([
                'remaining_amount' => $newCnRemaining,
                'status' => $newCnStatus,
            ]);

            // 2. Kurangi sisa hutang Payable & sinkronkan SupplierInvoice
            $newPayableRemaining = max(0.0, round((float) $payable->remaining_amount - $redeemAmount, 4));
            $newPayableStatus = $newPayableRemaining <= 0.0001 ? 'paid' : 'partially_paid';
            if ($newPayableStatus === 'paid') {
                $newPayableRemaining = 0.0;
            }
            $payable->update([
                'remaining_amount' => $newPayableRemaining,
                'status' => $newPayableStatus,
            ]);

            if ($payable->supplier_invoice_id) {
                $invoice = DB::table('supplier_invoices')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $payable->supplier_invoice_id)
                    ->lockForUpdate()
                    ->first();
                if ($invoice) {
                    $newOutstanding = max(0.0, round((float) $invoice->outstanding_amount - $redeemAmount, 4));
                    $invStatus = $newOutstanding <= 0.0001 ? 'paid' : 'partially_paid';
                    DB::table('supplier_invoices')
                        ->where('id', $invoice->id)
                        ->update([
                            'outstanding_amount' => $invStatus === 'paid' ? 0.0 : $newOutstanding,
                            'status' => $invStatus,
                            'updated_at' => Carbon::now(),
                        ]);
                }
            }

            // 3. Catat payable_adjustment & supplier_credit_note_redemption
            $adjNumber = DocumentSequence::next($tenantId, 'payable_adjustments', 'adjustment_number', 'PADJ-' . date('Ymd') . '-', 4);
            $adjId = DB::table('payable_adjustments')->insertGetId([
                'tenant_id' => $tenantId,
                'payable_id' => $payable->id,
                'adjustment_number' => $adjNumber,
                'adjustment_type' => 'credit_note',
                'amount' => $redeemAmount,
                'reason' => trim($notes ?: "Redeem Nota Kredit {$creditNote->credit_note_number}"),
                'adjusted_by_user_id' => $userId,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);

            $redemption = SupplierCreditNoteRedemption::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'supplier_credit_note_id' => $creditNote->id,
                'payable_id' => $payable->id,
                'supplier_invoice_id' => $payable->supplier_invoice_id,
                'payable_adjustment_id' => $adjId,
                'idempotency_key' => $normalizedKey,
                'amount' => $redeemAmount,
                'redeemed_by_user_id' => $userId,
                'notes' => $notes,
            ]);

            // 4. Posting Jurnal GL: Dr Utang Usaha (2-1100) / Cr Klaim Kredit Pemasok (1-1500)
            $mappings = AccountMapping::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->pluck('account_id', 'event_type')
                ->toArray();
            if (empty($mappings['accounts_payable']) || empty($mappings['supplier_credit_note'])) {
                $mappings = $this->glService->ensureDefaultAccountMappings($tenantId);
            }

            $apAccId = $mappings['accounts_payable'] ?? null;
            $scnAccId = $mappings['supplier_credit_note'] ?? null;
            $journal = null;

            if ($apAccId && $scnAccId) {
                $journal = $this->glService->postJournal(
                    tenantId: $tenantId,
                    lines: [
                        [
                            'account_id' => $apAccId,
                            'debit' => $redeemAmount,
                            'credit' => 0.0,
                            'description' => "Pengurangan Hutang via {$creditNote->credit_note_number}",
                        ],
                        [
                            'account_id' => $scnAccId,
                            'debit' => 0.0,
                            'credit' => $redeemAmount,
                            'description' => "Redeem Nota Kredit Pemasok {$creditNote->credit_note_number}",
                        ],
                    ],
                    entryType: 'general',
                    sourceType: 'supplier_credit_note_redemption',
                    sourceId: $redemption->id,
                    referenceNumber: $adjNumber,
                    description: "Redeem Nota Kredit {$creditNote->credit_note_number} ke {$payable->payable_number}",
                    branchId: $payable->branch_id,
                    userId: $userId
                );
            }

            $this->outboxService->record(EventEnvelope::create(
                eventType: 'finance.credit_note.redeemed',
                aggregateType: 'SupplierCreditNote',
                aggregateId: $creditNote->id,
                tenantId: $tenantId,
                branchId: $payable->branch_id,
                data: [
                    'redemption_id' => $redemption->id,
                    'credit_note_number' => $creditNote->credit_note_number,
                    'payable_id' => $payable->id,
                    'amount' => $redeemAmount,
                    'remaining_amount' => $newCnRemaining,
                ]
            ));

            return [
                'redemption' => $redemption,
                'credit_note' => $creditNote->fresh(),
                'payable' => $payable->fresh(),
                'journal_entry' => $journal,
                'idempotent' => false,
            ];
        });
    }
}
