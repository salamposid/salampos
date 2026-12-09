<?php

namespace App\Modules\Procurement\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Modules\Finance\Application\Services\AccountsPayableService;
use App\Modules\Finance\Application\Services\GeneralLedgerService;
use App\Modules\Finance\Domain\Models\ChartOfAccount;
use App\Modules\Procurement\Domain\Models\GoodsReceipt;
use App\Modules\Procurement\Domain\Models\GoodsReceiptItem;
use App\Modules\Procurement\Domain\Models\PurchaseLandedCost;
use App\Modules\Procurement\Domain\Models\PurchaseLandedCostAllocation;
use App\Modules\Procurement\Domain\Models\PurchaseOrder;
use App\Modules\Procurement\Domain\Models\Supplier;
use App\Modules\Procurement\Domain\Models\SupplierInvoice;
use App\Modules\Procurement\Domain\Models\SupplierInvoiceItem;
use App\Modules\Procurement\Domain\Models\SupplierInvoiceReceipt;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class SupplierInvoiceService
{
    public function __construct(
        protected AccountsPayableService $apService,
        protected GeneralLedgerService $glService,
        protected OutboxService $outboxService
    ) {}

    /**
     * Catat Faktur Tagihan Pemasok (Supplier Invoice / Bill) dengan 3-Way Matching
     */
    public function createSupplierInvoice(
        int $tenantId,
        int $branchId,
        int $supplierId,
        string $supplierInvoiceNumber,
        string $invoiceDate,
        string $dueDate,
        ?int $purchaseOrderId = null,
        array $items = [],
        array $goodsReceiptIds = [],
        float $discountAmount = 0.0,
        float $taxAmount = 0.0,
        ?string $notes = null,
        ?int $userId = null
    ): SupplierInvoice {
        if (empty($items)) {
            throw new InvalidArgumentException("Item tagihan supplier tidak boleh kosong.");
        }

        return DB::transaction(function () use (
            $tenantId,
            $branchId,
            $supplierId,
            $supplierInvoiceNumber,
            $invoiceDate,
            $dueDate,
            $purchaseOrderId,
            $items,
            $goodsReceiptIds,
            $discountAmount,
            $taxAmount,
            $notes,
            $userId
        ) {
            $supplier = Supplier::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $supplierId)
                ->firstOrFail();

            // PRO-05: Validasi keterkaitan cabang, PO, dan Goods Receipt
            $branchValid = DB::table('branches')
                ->where('tenant_id', $tenantId)
                ->where('id', $branchId)
                ->where('status', 'active')
                ->exists();
            if (!$branchValid) {
                throw new RuntimeException('Cabang tagihan pemasok tidak valid atau tidak aktif.');
            }

            $purchaseOrder = null;
            if ($purchaseOrderId !== null) {
                $purchaseOrder = PurchaseOrder::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('id', $purchaseOrderId)
                    ->lockForUpdate()
                    ->first();

                if (!$purchaseOrder) {
                    throw new RuntimeException("Purchase Order #{$purchaseOrderId} tidak ditemukan pada tenant ini.");
                }
                if ((int) $purchaseOrder->supplier_id !== $supplierId) {
                    throw new RuntimeException("Purchase Order {$purchaseOrder->po_number} bukan milik supplier yang dipilih.");
                }
                if ($purchaseOrder->branch_id && (int) $purchaseOrder->branch_id !== $branchId) {
                    throw new RuntimeException("Purchase Order {$purchaseOrder->po_number} tidak sesuai dengan cabang aktif.");
                }
            }

            $validatedGrIds = [];
            if (!empty($goodsReceiptIds)) {
                $uniqueGrIds = array_values(array_unique(array_map('intval', $goodsReceiptIds)));
                $receipts = GoodsReceipt::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $uniqueGrIds)
                    ->lockForUpdate()
                    ->get();

                if ($receipts->count() !== count($uniqueGrIds)) {
                    throw new RuntimeException('Terdapat dokumen Goods Receipt yang tidak ditemukan pada tenant ini.');
                }

                foreach ($receipts as $gr) {
                    if ((int) $gr->supplier_id !== $supplierId) {
                        throw new RuntimeException("Goods Receipt {$gr->receipt_number} bukan milik supplier yang dipilih.");
                    }
                    if ($gr->branch_id && (int) $gr->branch_id !== $branchId) {
                        throw new RuntimeException("Goods Receipt {$gr->receipt_number} tidak sesuai dengan cabang aktif.");
                    }
                    if ($purchaseOrder && (int) $gr->purchase_order_id !== (int) $purchaseOrder->id) {
                        throw new RuntimeException("Goods Receipt {$gr->receipt_number} tidak terhubung ke PO {$purchaseOrder->po_number}.");
                    }
                    $validatedGrIds[] = (int) $gr->id;
                }
            }

            // 1. Generate Nomor Tagihan Internal (menggunakan tanggal invoice & lock suffix agar aman paralel)
            $dateStr = Carbon::parse($invoiceDate)->format('Ymd');
            $prefix = "BILL-{$dateStr}-";
            $existingNumbers = SupplierInvoice::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('invoice_number', 'like', "{$prefix}%")
                ->lockForUpdate()
                ->pluck('invoice_number');
            $maxSeq = 0;
            foreach ($existingNumbers as $num) {
                $seqVal = (int) substr((string) $num, strlen($prefix));
                if ($seqVal > $maxSeq) {
                    $maxSeq = $seqVal;
                }
            }
            $invoiceNumber = sprintf('%s%04d', $prefix, $maxSeq + 1);

            // 2. Hitung Nilai Subtotal & Validasi 3-Way Matching (PO -> Goods Receipt -> Invoice)
            $subtotal = 0.0;
            $itemsNetTotal = 0.0;
            $calculatedItems = [];
            $poItemBilledInThisInvoice = [];
            $variantBilledInThisInvoice = [];

            foreach ($items as $itemInput) {
                $qty = (float) $itemInput['quantity'];
                $price = (float) $itemInput['unit_price'];
                $disc = (float) ($itemInput['discount_amount'] ?? 0.0);
                $taxRate = (float) ($itemInput['tax_rate'] ?? 0.0);
                $grItemId = !empty($itemInput['goods_receipt_item_id']) ? (int) $itemInput['goods_receipt_item_id'] : null;
                $poItemIdInput = !empty($itemInput['purchase_order_item_id']) ? (int) $itemInput['purchase_order_item_id'] : null;
                $variantId = !empty($itemInput['product_variant_id']) ? (int) $itemInput['product_variant_id'] : null;

                if ($qty <= 0) {
                    throw new RuntimeException('Kuantitas item faktur pemasok harus lebih dari 0.');
                }

                if ($variantId !== null) {
                    $variantOwned = DB::table('product_variants')
                        ->where('tenant_id', $tenantId)
                        ->where('id', $variantId)
                        ->exists();
                    if (!$variantOwned) {
                        throw new RuntimeException("Varian produk #{$variantId} bukan milik tenant ini.");
                    }
                }

                // PRO-03: 3-Way Matching per GoodsReceiptItem jika disuplai
                $matchedPoItemId = $poItemIdInput;
                if ($grItemId !== null) {
                    $grItem = GoodsReceiptItem::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->where('id', $grItemId)
                        ->lockForUpdate()
                        ->first();
                    if (!$grItem) {
                        throw new RuntimeException("Item Goods Receipt #{$grItemId} tidak ditemukan.");
                    }
                    if (!empty($validatedGrIds) && !in_array((int) $grItem->goods_receipt_id, $validatedGrIds, true)) {
                        throw new RuntimeException("Item Goods Receipt #{$grItemId} tidak termasuk dalam daftar BPB yang dipilih.");
                    }
                    if ($variantId !== null && (int) $grItem->product_variant_id !== $variantId) {
                        throw new RuntimeException("Varian produk pada faktur tidak sesuai dengan item Goods Receipt #{$grItemId}.");
                    }

                    $alreadyBilledGrQty = (float) DB::table('supplier_invoice_items')
                        ->where('tenant_id', $tenantId)
                        ->where('goods_receipt_item_id', $grItemId)
                        ->sum('quantity');

                    if ($alreadyBilledGrQty + $qty > (float) $grItem->accepted_qty + 0.0001) {
                        $remaining = max(0.0, (float) $grItem->accepted_qty - $alreadyBilledGrQty);
                        throw new RuntimeException(
                            "Kuantitas tagihan ({$qty}) melebihi sisa kuantitas barang diterima pada BPB (Maks: {$remaining})."
                        );
                    }

                    if ($matchedPoItemId === null && $grItem->purchase_order_item_id) {
                        $matchedPoItemId = (int) $grItem->purchase_order_item_id;
                    }
                }

                if ($matchedPoItemId !== null) {
                    $poItemBilledInThisInvoice[$matchedPoItemId] = ($poItemBilledInThisInvoice[$matchedPoItemId] ?? 0.0) + $qty;
                } elseif ($variantId !== null) {
                    $variantBilledInThisInvoice[$variantId] = ($variantBilledInThisInvoice[$variantId] ?? 0.0) + $qty;
                }

                $lineSubtotal = round($qty * $price, 4);
                $lineTax = round(($lineSubtotal - $disc) * ($taxRate / 100), 4);
                $lineTotal = round($lineSubtotal - $disc + $lineTax, 4);

                $subtotal += $lineSubtotal;
                $itemsNetTotal += $lineTotal;

                $calculatedItems[] = [
                    'goods_receipt_item_id' => $grItemId,
                    'product_variant_id' => $variantId,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'discount_amount' => $disc,
                    'tax_rate' => $taxRate,
                    'tax_amount' => $lineTax,
                    'subtotal' => $lineSubtotal,
                    'total' => $lineTotal,
                ];
            }

            // PRO-03: Validasi 3-Way Matching tingkat PO (utamakan purchase_order_item_id agar aman bila ada baris varian duplikat)
            if ($purchaseOrder && (!empty($poItemBilledInThisInvoice) || !empty($variantBilledInThisInvoice))) {
                foreach ($poItemBilledInThisInvoice as $poItemId => $billQty) {
                    $poItem = DB::table('purchase_order_items')
                        ->where('tenant_id', $tenantId)
                        ->where('purchase_order_id', $purchaseOrder->id)
                        ->where('id', $poItemId)
                        ->lockForUpdate()
                        ->first();

                    if (!$poItem) {
                        throw new RuntimeException("Item PO #{$poItemId} tidak terdaftar pada PO {$purchaseOrder->po_number}.");
                    }

                    $receivedQty = (float) $poItem->received_qty;
                    $billedQty = (float) $poItem->billed_qty;

                    if ($billedQty + $billQty > $receivedQty + 0.0001) {
                        $remainingBillable = max(0.0, $receivedQty - $billedQty);
                        throw new RuntimeException(
                            "3-Way Matching gagal: kuantitas ditagihkan ({$billQty}) melebihi kuantitas yang sudah diterima pada PO {$purchaseOrder->po_number} (Sisa dapat ditagih: {$remainingBillable})."
                        );
                    }

                    DB::table('purchase_order_items')
                        ->where('id', $poItem->id)
                        ->update([
                            'billed_qty' => round($billedQty + $billQty, 4),
                            'updated_at' => now(),
                        ]);
                }

                foreach ($variantBilledInThisInvoice as $variantId => $billQty) {
                    $poItem = DB::table('purchase_order_items')
                        ->where('tenant_id', $tenantId)
                        ->where('purchase_order_id', $purchaseOrder->id)
                        ->where('product_variant_id', $variantId)
                        ->lockForUpdate()
                        ->first();

                    if (!$poItem) {
                        throw new RuntimeException("Varian produk #{$variantId} tidak terdaftar pada PO {$purchaseOrder->po_number}.");
                    }

                    $receivedQty = (float) $poItem->received_qty;
                    $billedQty = (float) $poItem->billed_qty;

                    if ($billedQty + $billQty > $receivedQty + 0.0001) {
                        $remainingBillable = max(0.0, $receivedQty - $billedQty);
                        throw new RuntimeException(
                            "3-Way Matching gagal: kuantitas ditagihkan ({$billQty}) melebihi kuantitas yang sudah diterima pada PO {$purchaseOrder->po_number} (Sisa dapat ditagih: {$remainingBillable})."
                        );
                    }

                    DB::table('purchase_order_items')
                        ->where('id', $poItem->id)
                        ->update([
                            'billed_qty' => round($billedQty + $billQty, 4),
                            'updated_at' => now(),
                        ]);
                }
            }

            $totalAmount = max(0.0, round($itemsNetTotal - $discountAmount + $taxAmount, 4));

            // 3. Simpan Header Supplier Invoice
            $invoice = SupplierInvoice::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'supplier_id' => $supplierId,
                'purchase_order_id' => $purchaseOrderId,
                'invoice_number' => $invoiceNumber,
                'supplier_invoice_number' => $supplierInvoiceNumber,
                'invoice_date' => $invoiceDate,
                'due_date' => $dueDate,
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'paid_amount' => 0.0,
                'outstanding_amount' => $totalAmount,
                'status' => 'unpaid',
                'notes' => $notes,
                'created_by_user_id' => $userId,
            ]);

            // 4. Simpan Baris Item Invoice
            foreach ($calculatedItems as $itemData) {
                SupplierInvoiceItem::withoutGlobalScopes()->create(array_merge($itemData, [
                    'tenant_id' => $tenantId,
                    'supplier_invoice_id' => $invoice->id,
                ]));
            }

            // 5. Hubungkan dengan Tanda Terima Barang (Goods Receipts / BPB)
            if (!empty($goodsReceiptIds)) {
                foreach ($goodsReceiptIds as $grId) {
                    SupplierInvoiceReceipt::withoutGlobalScopes()->firstOrCreate([
                        'tenant_id' => $tenantId,
                        'supplier_invoice_id' => $invoice->id,
                        'goods_receipt_id' => (int) $grId,
                    ]);
                }
            }

            // 6. Hubungkan ke Modul 6 (Accounts Payable / Utang Usaha)
            $payable = $this->apService->createFromPurchase(
                tenantId: $tenantId,
                branchId: $branchId,
                supplierId: $supplierId,
                amount: $totalAmount,
                dueDate: $dueDate,
                supplierInvoiceId: $invoice->id,
                referenceDoc: "Tagihan {$supplierInvoiceNumber} ({$invoiceNumber})"
            );

            // 7. Posting Jurnal Double-Entry SAK EMKM ke General Ledger secara atomik (tanpa menelan error)
            // Jika invoice terhubung ke Goods Receipt: Debit GRNI (menutup akrual BPB), Kredit Utang Usaha (+ varians jika berbeda)
            // Jika invoice langsung tanpa Goods Receipt: Debit Persediaan Barang, Kredit Utang Usaha
            $mappings = \App\Modules\Finance\Domain\Models\AccountMapping::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->pluck('account_id', 'event_type')
                ->toArray();

            $inventoryCoaId = !empty($mappings['inventory_asset'])
                ? (int) $mappings['inventory_asset']
                : (int) (ChartOfAccount::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->where(function ($q) {
                        $q->where('account_name', 'like', '%Persediaan%')
                          ->orWhere('account_name', 'like', '%Inventory%');
                    })
                    ->value('id') ?? 0);

            $payableCoaId = !empty($mappings['accounts_payable'])
                ? (int) $mappings['accounts_payable']
                : (int) (ChartOfAccount::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->where('type', 'liability')
                    ->where(function ($q) {
                        $q->where('account_name', 'like', '%Utang Usaha%')
                          ->orWhere('account_name', 'like', '%Hutang Usaha%');
                    })
                    ->value('id') ?? 0);

            $hasLinkedGr = !empty($validatedGrIds)
                || collect($calculatedItems)->contains(fn (array $ci): bool => !empty($ci['goods_receipt_item_id']));

            if ($totalAmount > 0.0001) {
                if ($inventoryCoaId <= 0 || $payableCoaId <= 0) {
                    throw new RuntimeException(
                        "Pemetaan akun Persediaan atau Utang Usaha belum lengkap untuk tenant #{$tenantId}. Pembuatan faktur pemasok dibatalkan."
                    );
                }

                $journalLines = [];
                if ($hasLinkedGr) {
                    $grniCoaId = !empty($mappings['grni'])
                        ? (int) $mappings['grni']
                        : (int) (ChartOfAccount::withoutGlobalScopes()
                            ->where('tenant_id', $tenantId)
                            ->where('is_active', true)
                            ->where(function ($q) {
                                $q->where('account_code', '2-1300')
                                  ->orWhere('account_name', 'like', '%GRNI%');
                            })
                            ->value('id') ?? 0);

                    if ($grniCoaId <= 0) {
                        $ensured = $this->glService->ensureDefaultAccountMappings($tenantId);
                        $grniCoaId = (int) ($ensured['grni'] ?? 0);
                    }

                    // Hitung nilai GRNI barang pokok (tidak termasuk landed cost terpisah yang dicatat lewat recordLandedCost)
                    $grniClearedAmount = 0.0;
                    $hasItemGrLinks = false;
                    foreach ($calculatedItems as $ci) {
                        if (!empty($ci['goods_receipt_item_id'])) {
                            $hasItemGrLinks = true;
                            $grItemRow = GoodsReceiptItem::withoutGlobalScopes()
                                ->where('tenant_id', $tenantId)
                                ->where('id', (int) $ci['goods_receipt_item_id'])
                                ->first();
                            if ($grItemRow && (float) $grItemRow->accepted_qty > 0) {
                                $allocatedLanded = (float) PurchaseLandedCostAllocation::withoutGlobalScopes()
                                    ->where('tenant_id', $tenantId)
                                    ->where('goods_receipt_item_id', $grItemRow->id)
                                    ->sum('allocated_amount');
                                $baseGrTotal = max(0.0, (float) $grItemRow->total_cost - $allocatedLanded);
                                $baseGrUnitCost = $baseGrTotal / (float) $grItemRow->accepted_qty;
                                $grniClearedAmount += round($baseGrUnitCost * (float) $ci['quantity'], 4);
                            }
                        }
                    }

                    if (!$hasItemGrLinks) {
                        $grniClearedAmount = $totalAmount;
                    }
                    $grniClearedAmount = round($grniClearedAmount, 4);

                    if ($grniCoaId > 0 && $grniClearedAmount > 0.0001) {
                        $journalLines[] = [
                            'account_id' => $grniCoaId,
                            'debit' => $grniClearedAmount,
                            'credit' => 0.0,
                            'description' => "Penyelesaian GRNI Faktur {$invoiceNumber} dari {$supplier->name}",
                            'branch_id' => $branchId,
                        ];

                        $variance = round($totalAmount - $grniClearedAmount, 4);
                        if (abs($variance) > 0.0001) {
                            $varianceCoaId = !empty($mappings['inventory_adjustment'])
                                ? (int) $mappings['inventory_adjustment']
                                : $inventoryCoaId;
                            $journalLines[] = [
                                'account_id' => $varianceCoaId,
                                'debit' => $variance > 0 ? $variance : 0.0,
                                'credit' => $variance < 0 ? abs($variance) : 0.0,
                                'description' => "Selisih Harga/Pajak Faktur {$invoiceNumber} vs GRNI",
                                'branch_id' => $branchId,
                            ];
                        }
                    } else {
                        $journalLines[] = [
                            'account_id' => $inventoryCoaId,
                            'debit' => $totalAmount,
                            'credit' => 0.0,
                            'description' => "Pengakuan Pembelian Barang {$invoiceNumber} dari {$supplier->name}",
                            'branch_id' => $branchId,
                        ];
                    }
                } else {
                    $journalLines[] = [
                        'account_id' => $inventoryCoaId,
                        'debit' => $totalAmount,
                        'credit' => 0.0,
                        'description' => "Pengakuan Pembelian Barang {$invoiceNumber} dari {$supplier->name}",
                        'branch_id' => $branchId,
                    ];
                }

                $journalLines[] = [
                    'account_id' => $payableCoaId,
                    'debit' => 0.0,
                    'credit' => $totalAmount,
                    'description' => "Kewajiban Utang Tagihan {$supplierInvoiceNumber}",
                    'branch_id' => $branchId,
                ];

                $this->glService->postJournal(
                    tenantId: $tenantId,
                    lines: $journalLines,
                    entryType: 'auto',
                    sourceType: 'purchase_invoice',
                    sourceId: $invoice->id,
                    referenceNumber: $invoiceNumber,
                    description: "Faktur Pembelian {$supplierInvoiceNumber}: {$supplier->name}",
                    branchId: $branchId,
                    userId: $userId,
                    entryDate: $invoiceDate
                );
            }

            // 8. Tulis Domain Event ke Transactional Outbox
            $envelope = EventEnvelope::create(
                eventType: 'procurement.supplier_invoice.posted',
                aggregateType: 'SupplierInvoice',
                aggregateId: $invoice->id,
                tenantId: $tenantId,
                branchId: $branchId,
                data: [
                    'supplier_invoice_id' => $invoice->id,
                    'invoice_number' => $invoiceNumber,
                    'supplier_invoice_number' => $supplierInvoiceNumber,
                    'supplier_id' => $supplierId,
                    'supplier_name' => $supplier->name,
                    'total_amount' => $totalAmount,
                    'payable_id' => $payable->id,
                    'due_date' => $dueDate,
                    'posted_at' => now()->toIso8601String(),
                ]
            );
            $this->outboxService->record($envelope);

            return $invoice->load(['supplier', 'purchaseOrder', 'items.variant.product', 'receipts', 'payable']);
        });
    }

    /**
     * Catat dan Alokasikan Biaya Pengadaan Tambahan (Landed Cost) ke Goods Receipt
     */
    public function recordLandedCost(
        int $tenantId,
        int $goodsReceiptId,
        string $costType,
        string $costName,
        float $amount,
        string $allocationMethod = 'value'
    ): PurchaseLandedCost {
        if ($amount <= 0) {
            throw new InvalidArgumentException("Nominal biaya landed cost harus lebih dari 0.");
        }

        return DB::transaction(function () use (
            $tenantId,
            $goodsReceiptId,
            $costType,
            $costName,
            $amount,
            $allocationMethod
        ) {
            $gr = GoodsReceipt::withoutGlobalScopes()
                ->with('items')
                ->where('tenant_id', $tenantId)
                ->where('id', $goodsReceiptId)
                ->firstOrFail();

            $landedCost = PurchaseLandedCost::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'goods_receipt_id' => $gr->id,
                'cost_type' => $costType,
                'cost_name' => $costName,
                'amount' => $amount,
                'allocation_method' => $allocationMethod,
            ]);

            // Alokasikan proporsional ke masing-masing item
            $totalBase = 0.0;
            foreach ($gr->items as $item) {
                if ($allocationMethod === 'quantity') {
                    $totalBase += (float) $item->accepted_qty;
                } else {
                    $totalBase += (float) ($item->accepted_qty * $item->unit_cost);
                }
            }

            $totalCapitalizedToInventory = 0.0;
            $totalExpensedToCogs = 0.0;

            if ($totalBase > 0) {
                foreach ($gr->items as $item) {
                    $itemBase = ($allocationMethod === 'quantity')
                        ? (float) $item->accepted_qty
                        : (float) ($item->accepted_qty * $item->unit_cost);

                    $portion = $itemBase / $totalBase;
                    $allocatedAmount = round($amount * $portion, 4);

                    PurchaseLandedCostAllocation::withoutGlobalScopes()->create([
                        'tenant_id' => $tenantId,
                        'purchase_landed_cost_id' => $landedCost->id,
                        'goods_receipt_item_id' => $item->id,
                        'allocated_amount' => $allocatedAmount,
                    ]);

                    // PRO-06: Perbarui unit_cost pada GoodsReceiptItem & kapitalisasi ke HPP Moving Average persediaan
                    $acceptedQty = (float) $item->accepted_qty;
                    if ($acceptedQty > 0 && $allocatedAmount > 0) {
                        $additionalUnitCost = round($allocatedAmount / $acceptedQty, 4);
                        $item->update([
                            'unit_cost' => round((float) $item->unit_cost + $additionalUnitCost, 4),
                            'total_cost' => round((float) $item->total_cost + $allocatedAmount, 4),
                        ]);

                        $costBalance = \App\Modules\Inventory\Domain\Models\InventoryCostBalance::withoutGlobalScopes()
                            ->where('tenant_id', $tenantId)
                            ->where('warehouse_id', $gr->warehouse_id)
                            ->where('product_variant_id', $item->product_variant_id)
                            ->lockForUpdate()
                            ->first();

                        if ($costBalance && (float) $costBalance->total_quantity > 0) {
                            $currentQty = (float) $costBalance->total_quantity;
                            $capitalizableQty = min($currentQty, $acceptedQty);
                            $capitalizedValue = round($capitalizableQty * $additionalUnitCost, 4);
                            $newTotalValue = round((float) $costBalance->total_value + $capitalizedValue, 4);
                            $newMovingAvg = round($newTotalValue / $currentQty, 4);

                            $costBalance->update([
                                'total_value' => $newTotalValue,
                                'moving_average_cost' => $newMovingAvg,
                                'last_calculated_at' => now(),
                            ]);

                            $totalCapitalizedToInventory = round($totalCapitalizedToInventory + $capitalizedValue, 4);
                            $uncapitalizedValue = max(0.0, round($allocatedAmount - $capitalizedValue, 4));
                            $totalExpensedToCogs = round($totalExpensedToCogs + $uncapitalizedValue, 4);
                        } else {
                            // Seluruh barang dari GR sudah terjual sebelum landed cost dicatat -> akui ke COGS
                            $totalExpensedToCogs = round($totalExpensedToCogs + $allocatedAmount, 4);
                        }
                    }
                }
            }

            // Posting Jurnal Landed Cost (Debit Persediaan / COGS, Kredit GRNI / Akrual Biaya Pengadaan) — CRIT-05
            $totalJournalAmount = round($totalCapitalizedToInventory + $totalExpensedToCogs, 4);
            if ($totalJournalAmount > 0.0001) {
                $mappings = $this->glService->ensureDefaultAccountMappings($tenantId);
                $invCoaId = (int) ($mappings['inventory_asset'] ?? 0);
                $cogsCoaId = (int) ($mappings['inventory_cogs'] ?? 0);
                $grniCoaId = (int) ($mappings['grni'] ?? 0);

                if ($invCoaId > 0 && $grniCoaId > 0) {
                    $lcLines = [];
                    if ($totalCapitalizedToInventory > 0.0001) {
                        $lcLines[] = [
                            'account_id' => $invCoaId,
                            'debit' => $totalCapitalizedToInventory,
                            'credit' => 0.0,
                            'description' => "Kapitalisasi Landed Cost ({$costName}) ke Persediaan BPB {$gr->receipt_number}",
                            'branch_id' => $gr->branch_id,
                        ];
                    }
                    if ($totalExpensedToCogs > 0.0001 && $cogsCoaId > 0) {
                        $lcLines[] = [
                            'account_id' => $cogsCoaId,
                            'debit' => $totalExpensedToCogs,
                            'credit' => 0.0,
                            'description' => "Alokasi Landed Cost ({$costName}) atas barang terjual BPB {$gr->receipt_number}",
                            'branch_id' => $gr->branch_id,
                        ];
                    }
                    $lcLines[] = [
                        'account_id' => $grniCoaId,
                        'debit' => 0.0,
                        'credit' => $totalJournalAmount,
                        'description' => "Akrual Biaya Pengadaan Landed Cost ({$costName}) BPB {$gr->receipt_number}",
                        'branch_id' => $gr->branch_id,
                    ];

                    $this->glService->postJournal(
                        tenantId: $tenantId,
                        lines: $lcLines,
                        entryType: 'auto',
                        sourceType: 'purchase_landed_cost',
                        sourceId: (int) $landedCost->id,
                        referenceNumber: "LC-{$gr->receipt_number}-{$landedCost->id}",
                        description: "Jurnal Landed Cost ({$costName}) BPB {$gr->receipt_number}",
                        branchId: $gr->branch_id ? (int) $gr->branch_id : null,
                        userId: $gr->received_by_user_id ? (int) $gr->received_by_user_id : null
                    );
                }
            }

            return $landedCost->load('allocations');
        });
    }

    /**
     * Ambil Daftar Faktur Tagihan Supplier
     */
    public function getInvoices(
        int $tenantId,
        ?int $supplierId = null,
        ?string $status = null,
        ?string $search = null,
        int $perPage = 20
    ): LengthAwarePaginator {
        $query = SupplierInvoice::withoutGlobalScopes()
            ->with(['supplier', 'purchaseOrder', 'payable'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id');

        if ($supplierId) {
            $query->where('supplier_id', $supplierId);
        }

        if ($status) {
            $query->where('status', $status);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhere('supplier_invoice_number', 'like', "%{$search}%")
                  ->orWhereHas('supplier', function ($sq) use ($search) {
                      $sq->where('name', 'like', "%{$search}%");
                  });
            });
        }

        return $query->paginate($perPage);
    }

    /**
     * Detail Faktur Tagihan Supplier
     */
    public function getInvoiceDetail(int $tenantId, int $invoiceId): SupplierInvoice
    {
        return SupplierInvoice::withoutGlobalScopes()
            ->with(['supplier', 'purchaseOrder.items', 'items.variant.product', 'receipts', 'payable'])
            ->where('tenant_id', $tenantId)
            ->where('id', $invoiceId)
            ->firstOrFail();
    }
}
