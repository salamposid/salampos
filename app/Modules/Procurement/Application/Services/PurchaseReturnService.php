<?php

namespace App\Modules\Procurement\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Core\Support\DocumentSequence;
use App\Modules\Finance\Application\Services\GeneralLedgerService;
use App\Modules\Finance\Domain\Models\Payable;
use App\Modules\Inventory\Application\Services\InventoryService;
use App\Modules\Procurement\Domain\Models\GoodsReceipt;
use App\Modules\Procurement\Domain\Models\GoodsReceiptItem;
use App\Modules\Procurement\Domain\Models\PurchaseReturn;
use App\Modules\Procurement\Domain\Models\PurchaseReturnItem;
use App\Modules\Procurement\Domain\Models\Supplier;
use App\Modules\Procurement\Domain\Models\SupplierCreditNote;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class PurchaseReturnService
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected GeneralLedgerService $glService,
        protected OutboxService $outboxService
    ) {}

    public function listReturns(
        int $tenantId,
        ?int $branchId = null,
        ?array $allowedBranchIds = null,
        ?int $supplierId = null,
        ?string $status = null
    ): LengthAwarePaginator {
        $query = PurchaseReturn::withoutGlobalScopes()
            ->with(['supplier', 'warehouse', 'goodsReceipt', 'items.variant.product', 'creditNote'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id');

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        } elseif ($allowedBranchIds !== null) {
            if (empty($allowedBranchIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('branch_id', $allowedBranchIds);
            }
        }

        if ($supplierId) {
            $query->where('supplier_id', $supplierId);
        }
        if ($status) {
            $query->where('status', $status);
        }

        return $query->paginate(20);
    }

    public function listCreditNotes(int $tenantId, ?int $supplierId = null, ?string $status = null): LengthAwarePaginator
    {
        $query = SupplierCreditNote::withoutGlobalScopes()
            ->with(['supplier', 'purchaseReturn'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id');

        if ($supplierId) {
            $query->where('supplier_id', $supplierId);
        }
        if ($status) {
            $query->where('status', $status);
        }

        return $query->paginate(20);
    }

    public function createPurchaseReturn(
        int $tenantId,
        int $branchId,
        int $warehouseId,
        int $supplierId,
        array $items,
        ?int $goodsReceiptId = null,
        ?string $returnDate = null,
        ?string $reason = null,
        ?int $userId = null
    ): PurchaseReturn {
        if (empty($items)) {
            throw new InvalidArgumentException('Item retur pembelian tidak boleh kosong.');
        }

        return DB::transaction(function () use (
            $tenantId,
            $branchId,
            $warehouseId,
            $supplierId,
            $items,
            $goodsReceiptId,
            $returnDate,
            $reason,
            $userId
        ) {
            Supplier::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $supplierId)
                ->firstOrFail();

            $warehouse = DB::table('warehouses')
                ->where('tenant_id', $tenantId)
                ->where('id', $warehouseId)
                ->where('status', 'active')
                ->first();
            if (!$warehouse) {
                throw new RuntimeException('Gudang asal retur tidak ditemukan atau tidak aktif.');
            }

            $gr = null;
            if ($goodsReceiptId !== null) {
                $gr = GoodsReceipt::withoutGlobalScopes()
                    ->with('items')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $goodsReceiptId)
                    ->lockForUpdate()
                    ->first();

                if (!$gr) {
                    throw new RuntimeException("Goods Receipt #{$goodsReceiptId} tidak ditemukan.");
                }
                if ((int) $gr->supplier_id !== $supplierId) {
                    throw new RuntimeException('Supplier retur tidak sesuai dengan supplier pada Goods Receipt.');
                }
            }

            $dateObj = $returnDate ? Carbon::parse($returnDate) : Carbon::now();
            $returnNumber = DocumentSequence::next(
                $tenantId,
                'purchase_returns',
                'return_number',
                'PR-' . $dateObj->format('Ymd') . '-',
                4
            );

            $totalAmount = 0.0;
            $preparedItems = [];

            foreach ($items as $itemInput) {
                $variantId = (int) ($itemInput['product_variant_id'] ?? 0);
                $qty = (float) ($itemInput['quantity'] ?? 0);
                if ($variantId <= 0 || $qty <= 0) {
                    throw new InvalidArgumentException('Varian produk dan kuantitas retur harus lebih dari 0.');
                }

                $unitCost = isset($itemInput['unit_cost']) && $itemInput['unit_cost'] !== '' && $itemInput['unit_cost'] !== null
                    ? (float) $itemInput['unit_cost']
                    : 0.0;

                if ($gr) {
                    $grItem = GoodsReceiptItem::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->where('goods_receipt_id', $gr->id)
                        ->where('product_variant_id', $variantId)
                        ->lockForUpdate()
                        ->first();

                    if (!$grItem) {
                        throw new RuntimeException("Varian #{$variantId} tidak terdapat pada BPB {$gr->receipt_number}.");
                    }

                    $alreadyReturned = (float) DB::table('purchase_return_items as pri')
                        ->join('purchase_returns as pr', 'pr.id', '=', 'pri.purchase_return_id')
                        ->where('pr.tenant_id', $tenantId)
                        ->where('pr.goods_receipt_id', $gr->id)
                        ->where('pr.status', '!=', 'cancelled')
                        ->whereNull('pr.deleted_at')
                        ->where('pri.product_variant_id', $variantId)
                        ->sum('pri.quantity');

                    $maxReturnable = max(0.0, (float) $grItem->accepted_qty - $alreadyReturned);
                    if ($qty > $maxReturnable + 0.0001) {
                        throw new RuntimeException(
                            "Kuantitas retur ({$qty}) melebihi sisa kuantitas yang dapat diretur pada BPB {$gr->receipt_number} (Maks: {$maxReturnable})."
                        );
                    }

                    if ($unitCost <= 0) {
                        $unitCost = (float) $grItem->unit_cost;
                    }
                }

                if ($unitCost <= 0) {
                    $unitCost = (float) (DB::table('inventory_cost_balances')
                        ->where('tenant_id', $tenantId)
                        ->where('warehouse_id', $warehouseId)
                        ->where('product_variant_id', $variantId)
                        ->value('moving_average_cost') ?? 0.0);
                }

                $subtotal = round($qty * $unitCost, 4);
                $totalAmount += $subtotal;

                $preparedItems[] = [
                    'product_variant_id' => $variantId,
                    'quantity' => $qty,
                    'unit_cost' => $unitCost,
                    'subtotal' => $subtotal,
                    'reason' => $itemInput['reason'] ?? $reason,
                ];
            }

            $return = PurchaseReturn::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'supplier_id' => $supplierId,
                'goods_receipt_id' => $goodsReceiptId,
                'return_number' => $returnNumber,
                'return_date' => $dateObj->toDateString(),
                'reason' => $reason,
                'status' => 'draft',
                'total_amount' => round($totalAmount, 4),
                'created_by_user_id' => $userId,
            ]);

            foreach ($preparedItems as $pi) {
                PurchaseReturnItem::withoutGlobalScopes()->create(array_merge($pi, [
                    'tenant_id' => $tenantId,
                    'purchase_return_id' => $return->id,
                ]));
            }

            return $return->load(['supplier', 'warehouse', 'goodsReceipt', 'items.variant.product']);
        });
    }

    public function approvePurchaseReturn(int $tenantId, int $returnId, ?int $userId = null): PurchaseReturn
    {
        return DB::transaction(function () use ($tenantId, $returnId) {
            $return = PurchaseReturn::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $returnId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($return->status !== 'draft') {
                throw new RuntimeException("Retur pembelian {$return->return_number} berstatus '{$return->status}' dan tidak dapat disetujui.");
            }

            $return->update(['status' => 'approved']);

            return $return->fresh(['supplier', 'warehouse', 'goodsReceipt', 'items.variant.product']);
        });
    }

    public function cancelPurchaseReturn(int $tenantId, int $returnId, ?int $userId = null): PurchaseReturn
    {
        return DB::transaction(function () use ($tenantId, $returnId) {
            $return = PurchaseReturn::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $returnId)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($return->status, ['completed', 'cancelled'], true)) {
                throw new RuntimeException("Retur pembelian {$return->return_number} berstatus '{$return->status}' tidak dapat dibatalkan.");
            }

            $return->update(['status' => 'cancelled']);

            return $return->fresh(['supplier', 'warehouse', 'goodsReceipt', 'items.variant.product']);
        });
    }

    public function completePurchaseReturn(int $tenantId, int $returnId, ?int $userId = null): PurchaseReturn
    {
        return DB::transaction(function () use ($tenantId, $returnId, $userId) {
            $return = PurchaseReturn::withoutGlobalScopes()
                ->with(['items', 'supplier'])
                ->where('tenant_id', $tenantId)
                ->where('id', $returnId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($return->status === 'completed') {
                throw new RuntimeException("Retur pembelian {$return->return_number} sudah selesai diproses.");
            }
            if ($return->status === 'cancelled') {
                throw new RuntimeException("Retur pembelian {$return->return_number} sudah dibatalkan.");
            }

            // 1. Potong stok fisik gudang & pertahankan Moving Average Cost (tolak jika stok tidak cukup)
            $actualInventoryOutValue = 0.0;
            foreach ($return->items as $item) {
                $stockResult = $this->inventoryService->recordStockOut(
                    tenantId: $tenantId,
                    warehouseId: (int) $return->warehouse_id,
                    productVariantId: (int) $item->product_variant_id,
                    quantity: (float) $item->quantity,
                    transactionType: 'purchase_return',
                    referenceType: 'PurchaseReturn',
                    referenceId: (int) $return->id,
                    userId: $userId,
                    notes: "Retur Pembelian {$return->return_number}",
                    allowNegative: false
                );
                $outUnitCost = (float) ($stockResult['unit_cost'] ?? $item->unit_cost);
                $actualInventoryOutValue += round((float) $item->quantity * $outUnitCost, 4);
            }
            $actualInventoryOutValue = round($actualInventoryOutValue, 4);
            $returnTotal = round((float) $return->total_amount, 4);

            // 2. Sinkronisasi dengan Accounts Payable (jika masih ada utang atas faktur terkait / supplier)
            $apReduction = 0.0;
            $openPayable = null;

            if ($return->goods_receipt_id) {
                $linkedInvoiceIds = DB::table('supplier_invoice_receipts')
                    ->where('tenant_id', $tenantId)
                    ->where('goods_receipt_id', (int) $return->goods_receipt_id)
                    ->pluck('supplier_invoice_id')
                    ->all();

                if (!empty($linkedInvoiceIds)) {
                    $openPayable = Payable::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->whereIn('supplier_invoice_id', $linkedInvoiceIds)
                        ->whereNotIn('status', ['paid', 'written_off'])
                        ->where('remaining_amount', '>', 0.009)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first();
                }
            }

            if (!$openPayable) {
                $openPayable = Payable::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('supplier_id', (int) $return->supplier_id)
                    ->whereNotIn('status', ['paid', 'written_off'])
                    ->where('remaining_amount', '>', 0.009)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();
            }

            if ($openPayable && (float) $openPayable->remaining_amount > 0.009) {
                $apReduction = min($returnTotal, (float) $openPayable->remaining_amount);
                $newRemaining = max(0.0, round((float) $openPayable->remaining_amount - $apReduction, 4));
                $newStatus = ($newRemaining <= 0.009) ? 'paid' : 'partially_paid';
                if ($newStatus === 'paid') {
                    $newRemaining = 0.0;
                }

                $openPayable->remaining_amount = $newRemaining;
                $openPayable->status = $newStatus;
                $openPayable->notes = trim(($openPayable->notes ? $openPayable->notes . ' | ' : '') . "Potong Retur {$return->return_number}: Rp " . number_format($apReduction, 0, ',', '.'));
                $openPayable->save();

                DB::table('payable_adjustments')->insert([
                    'tenant_id' => $tenantId,
                    'payable_id' => $openPayable->id,
                    'adjustment_number' => DocumentSequence::next(
                        $tenantId,
                        'payable_adjustments',
                        'adjustment_number',
                        'PADJ-' . date('Ymd') . '-',
                        4
                    ),
                    'adjustment_type' => 'credit_note',
                    'amount' => $apReduction,
                    'reason' => "Retur Pembelian {$return->return_number}",
                    'adjusted_by_user_id' => $userId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($openPayable->supplier_invoice_id) {
                    $inv = DB::table('supplier_invoices')
                        ->where('tenant_id', $tenantId)
                        ->where('id', (int) $openPayable->supplier_invoice_id)
                        ->lockForUpdate()
                        ->first();
                    if ($inv) {
                        $newInvOut = max(0.0, round((float) $inv->outstanding_amount - $apReduction, 4));
                        $newInvStatus = $newInvOut <= 0.009 ? 'paid' : 'partially_paid';
                        if ($newInvStatus === 'paid') {
                            $newInvOut = 0.0;
                        }
                        DB::table('supplier_invoices')
                            ->where('id', $inv->id)
                            ->update([
                                'outstanding_amount' => $newInvOut,
                                'status' => $newInvStatus,
                                'updated_at' => now(),
                            ]);
                    }
                }
            }

            // 3. Sisa nilai retur (jika invoice sudah lunas / melebihi AP) menjadi Supplier Credit Note
            $creditNoteAmount = max(0.0, round($returnTotal - $apReduction, 4));
            if ($creditNoteAmount > 0.0001) {
                $cnNumber = DocumentSequence::next(
                    $tenantId,
                    'supplier_credit_notes',
                    'credit_note_number',
                    'SCN-' . Carbon::now()->format('Ymd') . '-',
                    4
                );

                SupplierCreditNote::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'supplier_id' => (int) $return->supplier_id,
                    'purchase_return_id' => (int) $return->id,
                    'credit_note_number' => $cnNumber,
                    'credit_note_date' => Carbon::now()->toDateString(),
                    'amount' => $creditNoteAmount,
                    'remaining_amount' => $creditNoteAmount,
                    'reason' => $return->reason ?: "Kredit retur {$return->return_number}",
                    'status' => 'active',
                ]);
            }

            // 4. Posting Jurnal Double-Entry SAK EMKM (Debit AP / Kredit Pemasok, Kredit Persediaan + Selisih MAC)
            $mappings = $this->glService->ensureDefaultAccountMappings($tenantId);
            $apCoaId = (int) ($mappings['accounts_payable'] ?? 0);
            $invCoaId = (int) ($mappings['inventory_asset'] ?? 0);
            $scnCoaId = (int) ($mappings['supplier_credit_note'] ?? $mappings['accounts_payable'] ?? 0);
            $adjCoaId = (int) ($mappings['inventory_adjustment'] ?? $mappings['inventory_cogs'] ?? $invCoaId);

            $lines = [];
            if ($apReduction > 0.0001 && $apCoaId > 0) {
                $lines[] = [
                    'account_id' => $apCoaId,
                    'debit' => $apReduction,
                    'credit' => 0.0,
                    'description' => "Pengurangan Utang Retur Pembelian {$return->return_number}",
                    'branch_id' => (int) $return->branch_id,
                ];
            }
            if ($creditNoteAmount > 0.0001 && $scnCoaId > 0) {
                $lines[] = [
                    'account_id' => $scnCoaId,
                    'debit' => $creditNoteAmount,
                    'credit' => 0.0,
                    'description' => "Pengakuan Kredit Pemasok Retur {$return->return_number}",
                    'branch_id' => (int) $return->branch_id,
                ];
            }
            if ($actualInventoryOutValue > 0.0001 && $invCoaId > 0) {
                $lines[] = [
                    'account_id' => $invCoaId,
                    'debit' => 0.0,
                    'credit' => $actualInventoryOutValue,
                    'description' => "Pengurangan Persediaan Retur Pembelian {$return->return_number}",
                    'branch_id' => (int) $return->branch_id,
                ];
            }

            $variance = round($actualInventoryOutValue - $returnTotal, 4);
            if (abs($variance) > 0.0001 && $adjCoaId > 0) {
                $lines[] = [
                    'account_id' => $adjCoaId,
                    'debit' => $variance > 0 ? $variance : 0.0,
                    'credit' => $variance < 0 ? abs($variance) : 0.0,
                    'description' => "Selisih Nilai Retur Pembelian {$return->return_number}",
                    'branch_id' => (int) $return->branch_id,
                ];
            }

            if (!empty($lines)) {
                $this->glService->postJournal(
                    tenantId: $tenantId,
                    lines: $lines,
                    entryType: 'auto',
                    sourceType: 'purchase_return',
                    sourceId: (int) $return->id,
                    referenceNumber: $return->return_number,
                    description: "Jurnal Retur Pembelian {$return->return_number}",
                    branchId: (int) $return->branch_id,
                    userId: $userId
                );
            }

            $return->update(['status' => 'completed']);

            $this->outboxService->record(EventEnvelope::create(
                eventType: 'procurement.purchase_return.completed',
                aggregateType: 'PurchaseReturn',
                aggregateId: (int) $return->id,
                tenantId: $tenantId,
                branchId: (int) $return->branch_id,
                data: [
                    'purchase_return_id' => (int) $return->id,
                    'return_number' => $return->return_number,
                    'total_amount' => $returnTotal,
                    'ap_reduction' => $apReduction,
                    'credit_note_amount' => $creditNoteAmount,
                ]
            ));

            TenantAuditLogger::logInternal(
                request: request(),
                tenantId: $tenantId,
                module: 'procurement',
                action: 'PURCHASE_RETURN_COMPLETED',
                description: "Menyelesaikan retur pembelian {$return->return_number} senilai Rp " . number_format($returnTotal, 0, ',', '.'),
                severity: 'important',
                subjectType: 'purchase_return',
                subjectId: (int) $return->id,
                newValues: ['ap_reduction' => $apReduction, 'credit_note_amount' => $creditNoteAmount],
                branchId: (int) $return->branch_id
            );

            return $return->fresh(['supplier', 'warehouse', 'goodsReceipt', 'items.variant.product', 'creditNote']);
        });
    }
}
