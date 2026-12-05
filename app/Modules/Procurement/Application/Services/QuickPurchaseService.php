<?php

namespace App\Modules\Procurement\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Models\User;
use App\Modules\Finance\Application\Services\AccountsPayableService;
use App\Modules\Finance\Application\Services\GeneralLedgerService;
use App\Modules\Finance\Domain\Models\AccountMapping;
use App\Modules\Finance\Domain\Models\ChartOfAccount;
use App\Modules\Inventory\Application\Services\InventoryService;
use App\Modules\Procurement\Domain\Models\GoodsReceipt;
use App\Modules\Procurement\Domain\Models\GoodsReceiptItem;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class QuickPurchaseService
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected GeneralLedgerService $glService,
        protected AccountsPayableService $apService,
        protected OutboxService $outboxService
    ) {}

    /**
     * Opsi form Pembelian Cepat: supplier aktif, gudang aktif cabang yang dapat diakses,
     * akun kas/bank/ewallet aktif, flag wajib pilih gudang, dan metode pembayaran.
     */
    public function getFormOptions(int $tenantId, User $user, ?int $branchId): array
    {
        if ($branchId !== null && !$user->canAccessBranch($branchId, $tenantId)) {
            throw new AccessDeniedHttpException('Akun Anda tidak memiliki akses ke cabang ini.');
        }

        $suppliers = DB::table('suppliers')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'phone', 'payment_terms_days'])
            ->map(fn ($s) => [
                'id' => (int) $s->id,
                'code' => $s->code,
                'name' => $s->name,
                'phone' => $s->phone,
                'payment_terms_days' => (int) ($s->payment_terms_days ?? 0),
            ])
            ->values()
            ->all();

        $allowedBranchIds = $branchId === null ? $user->accessibleBranchIds($tenantId) : null;
        $allowedWarehouseIds = $user->accessibleWarehouseIds($tenantId, $branchId);
        if (
            ($allowedBranchIds !== null && empty($allowedBranchIds))
            || ($allowedWarehouseIds !== null && empty($allowedWarehouseIds))
        ) {
            $warehouses = [];
        } else {
            $whQuery = DB::table('branch_warehouse as bw')
                ->join('warehouses as w', 'w.id', '=', 'bw.warehouse_id')
                ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                ->where('bw.tenant_id', $tenantId)
                ->where('bw.status', 'active')
                ->where('w.tenant_id', $tenantId)
                ->where('w.status', 'active')
                ->where('b.tenant_id', $tenantId)
                ->where('b.status', 'active');

            if ($branchId !== null) {
                $whQuery->where('bw.branch_id', $branchId);
            } elseif ($allowedBranchIds !== null) {
                $whQuery->whereIn('bw.branch_id', $allowedBranchIds);
            }

            if ($allowedWarehouseIds !== null) {
                $whQuery->whereIn('w.id', $allowedWarehouseIds);
            }

            $warehouses = $whQuery
                ->groupBy('w.id', 'w.warehouse_code', 'w.name', 'w.warehouse_type')
                ->selectRaw('w.id, w.warehouse_code, w.name, w.warehouse_type, MAX(bw.is_default) as is_default')
                ->orderByDesc(DB::raw('MAX(bw.is_default)'))
                ->orderBy('w.id')
                ->get()
                ->map(fn ($w) => [
                    'id' => (int) $w->id,
                    'warehouse_code' => $w->warehouse_code,
                    'name' => $w->name,
                    'warehouse_type' => $w->warehouse_type,
                    'is_default' => (bool) $w->is_default,
                ])->values()->all();
        }

        $financialAccounts = DB::table('financial_accounts')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('account_type', ['cash', 'bank', 'ewallet'])
            ->where(function ($q) use ($branchId, $allowedBranchIds) {
                $q->whereNull('branch_id');
                if ($branchId !== null) {
                    $q->orWhere('branch_id', $branchId);
                } elseif ($allowedBranchIds !== null && !empty($allowedBranchIds)) {
                    $q->orWhereIn('branch_id', $allowedBranchIds);
                }
            })
            ->orderBy('account_type')
            ->orderBy('account_name')
            ->get(['id', 'account_code', 'account_name', 'account_type', 'bank_name', 'current_balance'])
            ->map(fn ($a) => [
                'id' => (int) $a->id,
                'account_code' => $a->account_code,
                'account_name' => $a->account_name,
                'account_type' => $a->account_type,
                'bank_name' => $a->bank_name,
                'current_balance' => (float) $a->current_balance,
            ])
            ->values()
            ->all();

        return [
            'branch_id' => $branchId ?? 0,
            'suppliers' => $suppliers,
            'warehouses' => $warehouses,
            'requires_warehouse_selection' => count($warehouses) > 1,
            'financial_accounts' => $financialAccounts,
            'payment_methods' => [
                ['code' => 'cash', 'label' => 'Tunai (Kas)'],
                ['code' => 'bank', 'label' => 'Transfer Bank'],
                ['code' => 'ewallet', 'label' => 'E-Wallet'],
                ['code' => 'credit', 'label' => 'Kredit / Tempo Supplier'],
                ['code' => 'partial', 'label' => 'Sebagian Tunai/Bank + Kredit'],
            ],
        ];
    }

    /**
     * Proses Pembelian Cepat (Quick Purchase) secara atomik:
     * GoodsReceipt (non-PO) + InventoryService::recordStockIn('quick_purchase') + MAC
     * + Mutasi Kas/Bank (jika ada pembayaran) + Utang Usaha (jika ada sisa kredit)
     * + Jurnal Double-Entry SAK EMKM.
     */
    public function createQuickPurchase(int $tenantId, User $user, array $payload): array
    {
        $clientUuid = strtolower(trim((string) $payload['client_purchase_uuid']));
        $branchId = (int) $payload['branch_id'];
        $requestedWarehouseId = !empty($payload['warehouse_id']) ? (int) $payload['warehouse_id'] : null;
        $supplierId = !empty($payload['supplier_id']) ? (int) $payload['supplier_id'] : null;
        $purchaseDate = Carbon::parse((string) ($payload['purchase_date'] ?? now()->toDateString()))->toDateString();
        $dueDate = !empty($payload['due_date']) ? Carbon::parse((string) $payload['due_date'])->toDateString() : null;
        $paymentMethod = strtolower(trim((string) $payload['payment_method']));
        $financialAccountId = !empty($payload['financial_account_id']) ? (int) $payload['financial_account_id'] : null;
        $discountAmount = round((float) ($payload['discount_amount'] ?? 0.0), 4);
        $additionalCost = round((float) ($payload['additional_cost'] ?? 0.0), 4);
        $notes = !empty($payload['notes']) ? trim((string) $payload['notes']) : null;
        $itemsInput = (array) ($payload['items'] ?? []);

        // 1. Validasi cabang & gudang (Shared Warehouse)
        $branch = DB::table('branches')
            ->where('id', $branchId)
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->first(['id', 'branch_code', 'name']);

        if (!$branch) {
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang tidak ditemukan atau tidak aktif pada tenant ini.',
            ]);
        }

        if (!$user->canAccessBranch($branchId, $tenantId)) {
            throw new AccessDeniedHttpException('Akun Anda tidak memiliki akses ke cabang ini.');
        }

        $warehouse = $this->resolveAndAuthorizeWarehouse($tenantId, $user, $branchId, $requestedWarehouseId);
        $warehouseId = (int) $warehouse->id;

        // 2. Validasi supplier (jika disertakan)
        $supplier = null;
        if ($supplierId !== null) {
            $supplier = DB::table('suppliers')
                ->where('id', $supplierId)
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->first(['id', 'code', 'name', 'payment_terms_days']);

            if (!$supplier) {
                throw ValidationException::withMessages([
                    'supplier_id' => 'Supplier tidak ditemukan, tidak aktif, atau bukan milik tenant aktif.',
                ]);
            }
        }

        // 3. Validasi item & hitung total server-side
        $preparedItems = [];
        $itemsNetSubtotal = 0.0;

        foreach ($itemsInput as $idx => $rawItem) {
            $variantId = (int) ($rawItem['product_variant_id'] ?? 0);
            $qty = round((float) ($rawItem['quantity'] ?? 0), 6);
            $unitPrice = round((float) ($rawItem['unit_price'] ?? 0), 4);
            $itemDiscount = round((float) ($rawItem['discount_amount'] ?? 0), 4);

            if ($qty <= 0) {
                throw ValidationException::withMessages([
                    "items.{$idx}.quantity" => 'Kuantitas barang harus lebih besar dari 0.',
                ]);
            }
            if ($unitPrice < 0 || $itemDiscount < 0) {
                throw ValidationException::withMessages([
                    "items.{$idx}.unit_price" => 'Harga beli dan diskon item tidak boleh bernilai negatif.',
                ]);
            }

            $variantExists = DB::table('product_variants')
                ->where('id', $variantId)
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->exists();

            if (!$variantExists) {
                throw ValidationException::withMessages([
                    "items.{$idx}.product_variant_id" => 'Varian produk tidak valid atau bukan milik tenant aktif.',
                ]);
            }

            $lineGross = round($qty * $unitPrice, 4);
            if ($itemDiscount > $lineGross) {
                throw ValidationException::withMessages([
                    "items.{$idx}.discount_amount" => 'Diskon item melebihi subtotal item.',
                ]);
            }

            $lineNet = round($lineGross - $itemDiscount, 4);
            $itemsNetSubtotal = round($itemsNetSubtotal + $lineNet, 4);

            $preparedItems[] = [
                'product_variant_id' => $variantId,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'discount_amount' => $itemDiscount,
                'line_net' => $lineNet,
            ];
        }

        if ($discountAmount < 0 || $additionalCost < 0) {
            throw ValidationException::withMessages([
                'discount_amount' => 'Diskon dan biaya tambahan tidak boleh bernilai negatif.',
            ]);
        }

        if ($discountAmount > $itemsNetSubtotal) {
            throw ValidationException::withMessages([
                'discount_amount' => 'Diskon nota melebihi subtotal barang.',
            ]);
        }

        $totalAmount = round($itemsNetSubtotal - $discountAmount + $additionalCost, 4);
        if ($totalAmount <= 0) {
            throw ValidationException::withMessages([
                'items' => 'Total nilai pembelian harus lebih besar dari 0.',
            ]);
        }

        // 4. Validasi pembayaran & akun keuangan
        [$paidAmount, $remainingAmount, $financialAccount] = $this->validatePaymentAndAccount(
            tenantId: $tenantId,
            branchId: $branchId,
            paymentMethod: $paymentMethod,
            financialAccountId: $financialAccountId,
            requestedPaidAmount: array_key_exists('paid_amount', $payload) && $payload['paid_amount'] !== null
                ? (float) $payload['paid_amount']
                : null,
            totalAmount: $totalAmount,
            supplierId: $supplierId
        );

        $idempotencyMarker = 'QP:' . $clientUuid;
        // Deterministic receipt_number memanfaatkan UNIQUE(tenant_id, receipt_number) sebagai penjaga atomik di level DB
        $deterministicReceiptNumber = 'QP-' . strtoupper(str_replace('-', '', $clientUuid));

        $executePurchase = function () use (
            $tenantId,
            $user,
            $branch,
            $warehouse,
            $supplier,
            $branchId,
            $warehouseId,
            $supplierId,
            $purchaseDate,
            $dueDate,
            $paymentMethod,
            $financialAccount,
            $totalAmount,
            $paidAmount,
            $remainingAmount,
            $itemsNetSubtotal,
            $discountAmount,
            $additionalCost,
            $notes,
            $preparedItems,
            $idempotencyMarker,
            $deterministicReceiptNumber,
            $clientUuid
        ): array {
            return DB::transaction(function () use (
                $tenantId,
                $user,
                $branch,
                $warehouse,
                $supplier,
                $branchId,
                $warehouseId,
                $supplierId,
                $purchaseDate,
                $dueDate,
                $paymentMethod,
                $financialAccount,
                $totalAmount,
                $paidAmount,
                $remainingAmount,
                $itemsNetSubtotal,
                $discountAmount,
                $additionalCost,
                $notes,
                $preparedItems,
                $idempotencyMarker,
                $deterministicReceiptNumber,
                $clientUuid
            ) {
                // 5. Idempotensi dalam transaksi dengan lockForUpdate()
                $existingGr = GoodsReceipt::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereNull('purchase_order_id')
                    ->where(function ($q) use ($idempotencyMarker, $deterministicReceiptNumber) {
                        $q->where('delivery_order_number', $idempotencyMarker)
                            ->orWhere('receipt_number', $deterministicReceiptNumber);
                    })
                    ->lockForUpdate()
                    ->first();

                if ($existingGr) {
                    return $this->buildResponsePayload($tenantId, $existingGr, $branch, $warehouse, $supplier, true);
                }

                $receiptNumber = $deterministicReceiptNumber;
                $grStatus = $remainingAmount > 0.0001 ? 'billed' : 'received';

                $goodsReceipt = GoodsReceipt::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'warehouse_id' => $warehouseId,
                    'supplier_id' => $supplierId,
                    'purchase_order_id' => null,
                    'receipt_number' => $receiptNumber,
                    'receipt_date' => $purchaseDate,
                    'delivery_order_number' => $idempotencyMarker,
                    'status' => $grStatus,
                    'notes' => $notes ?? 'Pembelian Cepat (Quick Purchase)',
                    'received_by_user_id' => $user->id,
                ]);

            // 6. Alokasi diskon nota & biaya tambahan secara proporsional agar total nilai persediaan = totalAmount
            $adjustmentDelta = round($additionalCost - $discountAmount, 4);
            $allocatedDelta = 0.0;
            $lastIndex = count($preparedItems) - 1;
            $inventoryTxRefs = [];

            foreach ($preparedItems as $idx => $item) {
                if ($idx === $lastIndex) {
                    $itemDelta = round($adjustmentDelta - $allocatedDelta, 4);
                } else {
                    $ratio = $itemsNetSubtotal > 0 ? ($item['line_net'] / $itemsNetSubtotal) : (1 / count($preparedItems));
                    $itemDelta = round($adjustmentDelta * $ratio, 4);
                    $allocatedDelta = round($allocatedDelta + $itemDelta, 4);
                }

                $effectiveLineTotal = max(0.0, round($item['line_net'] + $itemDelta, 4));
                $effectiveUnitCost = round($effectiveLineTotal / $item['quantity'], 4);

                GoodsReceiptItem::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'goods_receipt_id' => $goodsReceipt->id,
                    'purchase_order_item_id' => null,
                    'product_variant_id' => $item['product_variant_id'],
                    'received_qty' => $item['quantity'],
                    'accepted_qty' => $item['quantity'],
                    'rejected_qty' => 0,
                    'unit_cost' => $effectiveUnitCost,
                    'total_cost' => $effectiveLineTotal,
                ]);

                $stockResult = $this->inventoryService->recordStockIn(
                    tenantId: $tenantId,
                    warehouseId: $warehouseId,
                    productVariantId: $item['product_variant_id'],
                    quantity: $item['quantity'],
                    unitCost: $effectiveUnitCost,
                    transactionType: 'quick_purchase',
                    referenceType: 'GoodsReceipt',
                    referenceId: $goodsReceipt->id,
                    userId: $user->id,
                    notes: "Pembelian Cepat {$receiptNumber}"
                );

                $inventoryTxRefs[] = [
                    'transaction_id' => $stockResult['transaction_id'],
                    'transaction_number' => $stockResult['transaction_number'],
                ];
            }

            // 7. Catat pembayaran tunai/bank/e-wallet jika paid_amount > 0
            if ($paidAmount > 0.0001 && $financialAccount) {
                $this->glService->recordFinancialTransaction(
                    tenantId: $tenantId,
                    financialAccountId: (int) $financialAccount->id,
                    direction: 'out',
                    amount: $paidAmount,
                    sourceType: 'quick_purchase',
                    sourceId: $goodsReceipt->id,
                    notes: "Pembayaran Pembelian Cepat {$receiptNumber}",
                    userId: $user->id
                );
            }

            // 8. Catat utang supplier jika remaining_amount > 0
            if ($remainingAmount > 0.0001 && $supplierId !== null) {
                $defaultDue = $dueDate ?: Carbon::parse($purchaseDate)
                    ->addDays(max(0, (int) ($supplier->payment_terms_days ?? 30)))
                    ->toDateString();

                $payable = $this->apService->createFromPurchase(
                    tenantId: $tenantId,
                    branchId: $branchId,
                    supplierId: $supplierId,
                    amount: $remainingAmount,
                    dueDate: $defaultDue,
                    supplierInvoiceId: null,
                    referenceDoc: $receiptNumber
                );

                $payable->update([
                    'source_type' => 'goods_receipt',
                    'source_id' => $goodsReceipt->id,
                ]);
            }

            // 9. Posting Jurnal Double-Entry SAK EMKM (atomik; gagal = rollback semua termasuk stok!)
            $this->postQuickPurchaseJournal(
                tenantId: $tenantId,
                branchId: $branchId,
                goodsReceipt: $goodsReceipt,
                receiptNumber: $receiptNumber,
                purchaseDate: $purchaseDate,
                totalAmount: $totalAmount,
                paidAmount: $paidAmount,
                remainingAmount: $remainingAmount,
                financialAccount: $financialAccount,
                userId: $user->id
            );

            // 10. Catat Domain Event ke Outbox
            $envelope = EventEnvelope::create(
                eventType: 'procurement.quick_purchase.posted',
                aggregateType: 'GoodsReceipt',
                aggregateId: $goodsReceipt->id,
                tenantId: $tenantId,
                branchId: $branchId,
                data: [
                    'goods_receipt_id' => $goodsReceipt->id,
                    'receipt_number' => $receiptNumber,
                    'client_purchase_uuid' => $clientUuid,
                    'warehouse_id' => $warehouseId,
                    'supplier_id' => $supplierId,
                    'payment_method' => $paymentMethod,
                    'total_amount' => $totalAmount,
                    'paid_amount' => $paidAmount,
                    'remaining_amount' => $remainingAmount,
                ]
            );
            $this->outboxService->record($envelope);

            return $this->buildResponsePayload(
                $tenantId,
                $goodsReceipt,
                $branch,
                $warehouse,
                $supplier,
                false,
                $totalAmount,
                $paidAmount,
                $remainingAmount,
                $inventoryTxRefs
            );
            });
        };

        $lock = Cache::lock("quick_purchase:{$tenantId}:{$clientUuid}", 15);
        $lockAcquired = false;
        try {
            $lockAcquired = $lock->block(10);
        } catch (\Throwable) {
            $lockAcquired = false;
        }

        try {
            return $executePurchase();
        } catch (UniqueConstraintViolationException|QueryException $e) {
            if ($this->isDuplicateKeyException($e)) {
                $existingGr = GoodsReceipt::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereNull('purchase_order_id')
                    ->where(function ($q) use ($idempotencyMarker, $deterministicReceiptNumber) {
                        $q->where('delivery_order_number', $idempotencyMarker)
                            ->orWhere('receipt_number', $deterministicReceiptNumber);
                    })
                    ->first();

                if ($existingGr) {
                    return $this->buildResponsePayload($tenantId, $existingGr, $branch, $warehouse, $supplier, true);
                }
            }

            throw $e;
        } finally {
            if ($lockAcquired) {
                $lock->release();
            }
        }
    }

    private function isDuplicateKeyException(QueryException $e): bool
    {
        if ($e instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23000' && $driverCode === 1062;
    }

    private function resolveAndAuthorizeWarehouse(int $tenantId, User $user, int $branchId, ?int $requestedWarehouseId): object
    {
        $allowedIds = $user->accessibleWarehouseIds($tenantId, $branchId);

        if ($requestedWarehouseId !== null) {
            $warehouse = DB::table('branch_warehouse as bw')
                ->join('warehouses as w', 'w.id', '=', 'bw.warehouse_id')
                ->where('bw.tenant_id', $tenantId)
                ->where('bw.branch_id', $branchId)
                ->where('bw.warehouse_id', $requestedWarehouseId)
                ->where('bw.status', 'active')
                ->where('w.tenant_id', $tenantId)
                ->where('w.status', 'active')
                ->select('w.id', 'w.warehouse_code', 'w.name')
                ->first();

            if (!$warehouse) {
                throw ValidationException::withMessages([
                    'warehouse_id' => 'Gudang tujuan tidak aktif atau tidak terhubung dengan cabang transaksi.',
                ]);
            }

            if (!$user->canAccessWarehouse($requestedWarehouseId, $branchId, $tenantId)) {
                throw new AccessDeniedHttpException('Anda tidak memiliki hak akses ke gudang tujuan ini.');
            }

            return $warehouse;
        }

        if ($allowedIds !== null && empty($allowedIds)) {
            throw new AccessDeniedHttpException('Anda tidak memiliki hak akses gudang pada cabang ini.');
        }

        $query = DB::table('branch_warehouse as bw')
            ->join('warehouses as w', 'w.id', '=', 'bw.warehouse_id')
            ->where('bw.tenant_id', $tenantId)
            ->where('bw.branch_id', $branchId)
            ->where('bw.status', 'active')
            ->where('w.tenant_id', $tenantId)
            ->where('w.status', 'active')
            ->orderByDesc('bw.is_default')
            ->orderBy('w.id');

        if ($allowedIds !== null) {
            $query->whereIn('w.id', $allowedIds);
        }

        $warehouses = $query->get(['w.id', 'w.warehouse_code', 'w.name']);

        if ($warehouses->isEmpty()) {
            throw ValidationException::withMessages([
                'warehouse_id' => 'Tidak ada gudang aktif yang terhubung dengan cabang ini.',
            ]);
        }

        if ($warehouses->count() > 1) {
            throw ValidationException::withMessages([
                'warehouse_id' => 'Cabang memiliki lebih dari satu gudang aktif. Pilih gudang tujuan secara eksplisit.',
            ]);
        }

        return $warehouses->first();
    }

    /**
     * @return array{0: float, 1: float, 2: object|null}
     */
    private function validatePaymentAndAccount(
        int $tenantId,
        int $branchId,
        string $paymentMethod,
        ?int $financialAccountId,
        ?float $requestedPaidAmount,
        float $totalAmount,
        ?int $supplierId
    ): array {
        $account = null;

        if (in_array($paymentMethod, ['cash', 'bank', 'ewallet', 'partial'], true)) {
            if (!$financialAccountId) {
                throw ValidationException::withMessages([
                    'financial_account_id' => 'Akun kas/bank/e-wallet wajib dipilih untuk metode pembayaran ini.',
                ]);
            }

            $account = DB::table('financial_accounts')
                ->where('id', $financialAccountId)
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->where(function ($q) use ($branchId) {
                    $q->whereNull('branch_id')
                        ->orWhere('branch_id', $branchId);
                })
                ->first();

            if (!$account) {
                throw ValidationException::withMessages([
                    'financial_account_id' => 'Akun keuangan tidak ditemukan, tidak aktif, atau bukan milik tenant/cabang ini.',
                ]);
            }

            if ($paymentMethod !== 'partial' && $account->account_type !== $paymentMethod) {
                throw ValidationException::withMessages([
                    'financial_account_id' => "Tipe akun keuangan ({$account->account_type}) tidak sesuai dengan metode pembayaran ({$paymentMethod}).",
                ]);
            }

            if ($paymentMethod === 'partial' && !in_array($account->account_type, ['cash', 'bank', 'ewallet'], true)) {
                throw ValidationException::withMessages([
                    'financial_account_id' => 'Akun pembayaran sebagian harus bertipe kas, bank, atau e-wallet.',
                ]);
            }
        }

        if ($paymentMethod === 'credit') {
            if ($supplierId === null) {
                throw ValidationException::withMessages([
                    'supplier_id' => 'Supplier wajib dipilih untuk pembelian kredit.',
                ]);
            }
            return [0.0, $totalAmount, null];
        }

        if ($paymentMethod === 'partial') {
            if ($supplierId === null) {
                throw ValidationException::withMessages([
                    'supplier_id' => 'Supplier wajib dipilih untuk pembelian sebagian kredit.',
                ]);
            }
            $paid = round((float) ($requestedPaidAmount ?? 0.0), 4);
            if ($paid <= 0 || $paid >= $totalAmount) {
                throw ValidationException::withMessages([
                    'paid_amount' => 'Nominal pembayaran sebagian harus lebih besar dari 0 dan lebih kecil dari total pembelian.',
                ]);
            }
            return [$paid, round($totalAmount - $paid, 4), $account];
        }

        return [$totalAmount, 0.0, $account];
    }

    private function postQuickPurchaseJournal(
        int $tenantId,
        int $branchId,
        GoodsReceipt $goodsReceipt,
        string $receiptNumber,
        string $purchaseDate,
        float $totalAmount,
        float $paidAmount,
        float $remainingAmount,
        ?object $financialAccount,
        int $userId
    ): void {
        $mappings = AccountMapping::withoutGlobalScopes()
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

        if ($inventoryCoaId <= 0) {
            throw new RuntimeException(
                "Pemetaan akun Persediaan belum lengkap untuk tenant #{$tenantId}. Pembelian cepat dibatalkan."
            );
        }

        $lines = [
            [
                'account_id' => $inventoryCoaId,
                'debit' => $totalAmount,
                'credit' => 0.0,
                'description' => "Penambahan Persediaan Pembelian Cepat {$receiptNumber}",
                'branch_id' => $branchId,
            ],
        ];

        if ($paidAmount > 0.0001 && $financialAccount) {
            $settlementCoaId = $this->glService->resolveSettlementCoaId($tenantId, (int) $financialAccount->id, $mappings);
            if (!$settlementCoaId || $settlementCoaId <= 0) {
                throw new RuntimeException(
                    "Pemetaan akun Kas/Bank belum lengkap untuk tenant #{$tenantId}. Pembelian cepat dibatalkan."
                );
            }
            $lines[] = [
                'account_id' => $settlementCoaId,
                'debit' => 0.0,
                'credit' => $paidAmount,
                'description' => "Pembayaran Pembelian Cepat {$receiptNumber} ({$financialAccount->account_name})",
                'branch_id' => $branchId,
            ];
        }

        if ($remainingAmount > 0.0001) {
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

            if ($payableCoaId <= 0) {
                throw new RuntimeException(
                    "Pemetaan akun Utang Usaha belum lengkap untuk tenant #{$tenantId}. Pembelian cepat dibatalkan."
                );
            }
            $lines[] = [
                'account_id' => $payableCoaId,
                'debit' => 0.0,
                'credit' => $remainingAmount,
                'description' => "Utang Usaha Pembelian Cepat {$receiptNumber}",
                'branch_id' => $branchId,
            ];
        }

        $this->glService->postJournal(
            tenantId: $tenantId,
            lines: $lines,
            entryType: 'auto',
            sourceType: 'quick_purchase',
            sourceId: $goodsReceipt->id,
            referenceNumber: $receiptNumber,
            description: "Jurnal Pembelian Cepat {$receiptNumber}",
            branchId: $branchId,
            userId: $userId,
            entryDate: $purchaseDate
        );
    }

    private function buildResponsePayload(
        int $tenantId,
        GoodsReceipt $gr,
        object $branch,
        object $warehouse,
        ?object $supplier,
        bool $isIdempotentReplay,
        ?float $totalAmount = null,
        ?float $paidAmount = null,
        ?float $remainingAmount = null,
        ?array $inventoryTxRefs = null
    ): array {
        if ($totalAmount === null) {
            $totalAmount = (float) DB::table('goods_receipt_items')
                ->where('goods_receipt_id', $gr->id)
                ->sum('total_cost');
        }

        if ($paidAmount === null) {
            $paidAmount = (float) DB::table('financial_transactions')
                ->where('tenant_id', $tenantId)
                ->where('source_type', 'quick_purchase')
                ->where('source_id', $gr->id)
                ->where('direction', 'out')
                ->sum('amount');
        }

        if ($remainingAmount === null) {
            $remainingAmount = (float) DB::table('payables')
                ->where('tenant_id', $tenantId)
                ->where('source_type', 'goods_receipt')
                ->where('source_id', $gr->id)
                ->sum('remaining_amount');
        }

        if ($inventoryTxRefs === null) {
            $inventoryTxRefs = DB::table('inventory_transactions')
                ->where('tenant_id', $tenantId)
                ->where('transaction_type', 'quick_purchase')
                ->where('reference_type', 'GoodsReceipt')
                ->where('reference_id', $gr->id)
                ->get(['id as transaction_id', 'transaction_number'])
                ->map(fn ($r) => [
                    'transaction_id' => (int) $r->transaction_id,
                    'transaction_number' => $r->transaction_number,
                ])
                ->values()
                ->all();
        }

        $paymentStatus = $remainingAmount <= 0.0001
            ? 'paid'
            : ($paidAmount > 0.0001 ? 'partially_paid' : 'unpaid');

        return [
            'purchase_id' => (int) $gr->id,
            'goods_receipt_id' => (int) $gr->id,
            'receipt_number' => $gr->receipt_number,
            'purchase_date' => is_string($gr->receipt_date)
                ? substr($gr->receipt_date, 0, 10)
                : Carbon::parse($gr->receipt_date)->toDateString(),
            'supplier' => $supplier ? [
                'id' => (int) $supplier->id,
                'code' => $supplier->code ?? null,
                'name' => $supplier->name,
            ] : null,
            'branch' => [
                'id' => (int) $branch->id,
                'branch_code' => $branch->branch_code ?? null,
                'name' => $branch->name,
            ],
            'warehouse' => [
                'id' => (int) $warehouse->id,
                'warehouse_code' => $warehouse->warehouse_code ?? null,
                'name' => $warehouse->name,
            ],
            'total_amount' => round((float) $totalAmount, 2),
            'paid_amount' => round((float) $paidAmount, 2),
            'remaining_amount' => round((float) $remainingAmount, 2),
            'payment_status' => $paymentStatus,
            'inventory_transaction_reference' => $inventoryTxRefs,
            'idempotent_replay' => $isIdempotentReplay,
        ];
    }

    /**
     * Daftar Riwayat Pembelian Cepat (Non-PO GoodsReceipt dengan prefix QP-)
     */
    public function listQuickPurchases(int $tenantId, User $user, array $filters): array
    {
        $branchIdFilter = !empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        $warehouseIdFilter = !empty($filters['warehouse_id']) ? (int) $filters['warehouse_id'] : null;
        $supplierIdFilter = !empty($filters['supplier_id']) ? (int) $filters['supplier_id'] : null;
        $paymentStatusFilter = !empty($filters['payment_status']) ? strtolower(trim((string) $filters['payment_status'])) : null;
        $dateFrom = !empty($filters['date_from']) ? (string) $filters['date_from'] : null;
        $dateTo = !empty($filters['date_to']) ? (string) $filters['date_to'] : null;
        $search = trim((string) ($filters['search'] ?? ''));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        if ($branchIdFilter !== null && !$user->canAccessBranch($branchIdFilter, $tenantId)) {
            throw new AccessDeniedHttpException('Akun Anda tidak memiliki akses ke cabang yang diminta.');
        }

        if ($warehouseIdFilter !== null && !$user->canAccessWarehouse($warehouseIdFilter, $branchIdFilter, $tenantId)) {
            throw new AccessDeniedHttpException('Akun Anda tidak memiliki akses ke gudang yang diminta.');
        }

        $allowedBranchIds = $user->accessibleBranchIds($tenantId);
        $allowedWarehouseIds = $user->accessibleWarehouseIds($tenantId, $branchIdFilter);

        $emptyPaginator = [
            'current_page' => $page,
            'data' => [],
            'per_page' => $perPage,
            'total' => 0,
            'last_page' => 1,
        ];

        if (($allowedBranchIds !== null && empty($allowedBranchIds)) || ($allowedWarehouseIds !== null && empty($allowedWarehouseIds))) {
            return $emptyPaginator;
        }

        $query = DB::table('goods_receipts as gr')
            ->join('branches as b', 'b.id', '=', 'gr.branch_id')
            ->join('warehouses as w', 'w.id', '=', 'gr.warehouse_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'gr.supplier_id')
            ->where('gr.tenant_id', $tenantId)
            ->whereNull('gr.deleted_at')
            ->whereNull('gr.purchase_order_id')
            ->where('gr.receipt_number', 'like', 'QP-%');

        if ($branchIdFilter !== null) {
            $query->where('gr.branch_id', $branchIdFilter);
        } elseif ($allowedBranchIds !== null) {
            $query->whereIn('gr.branch_id', $allowedBranchIds);
        }

        if ($warehouseIdFilter !== null) {
            $query->where('gr.warehouse_id', $warehouseIdFilter);
        } elseif ($allowedWarehouseIds !== null) {
            $query->whereIn('gr.warehouse_id', $allowedWarehouseIds);
        }

        if ($supplierIdFilter !== null) {
            $query->where('gr.supplier_id', $supplierIdFilter);
        }

        if ($dateFrom !== null) {
            $query->whereDate('gr.receipt_date', '>=', $dateFrom);
        }

        if ($dateTo !== null) {
            $query->whereDate('gr.receipt_date', '<=', $dateTo);
        }

        if ($search !== '') {
            $query->where(function ($sub) use ($search, $tenantId) {
                $sub->where('gr.receipt_number', 'like', "%{$search}%")
                    ->orWhere('s.name', 'like', "%{$search}%")
                    ->orWhereExists(function ($itemSub) use ($search, $tenantId) {
                        $itemSub->select(DB::raw(1))
                            ->from('goods_receipt_items as gri_s')
                            ->join('product_variants as pv_s', 'pv_s.id', '=', 'gri_s.product_variant_id')
                            ->join('products as p_s', 'p_s.id', '=', 'pv_s.product_id')
                            ->whereColumn('gri_s.goods_receipt_id', 'gr.id')
                            ->where('gri_s.tenant_id', $tenantId)
                            ->where(function ($pSub) use ($search) {
                                $pSub->where('p_s.product_name', 'like', "%{$search}%")
                                    ->orWhere('pv_s.sku', 'like', "%{$search}%");
                            });
                    });
            });
        }

        if ($paymentStatusFilter === 'paid') {
            $query->whereNotExists(function ($sub) use ($tenantId) {
                $sub->select(DB::raw(1))
                    ->from('payables as p_f')
                    ->whereColumn('p_f.source_id', 'gr.id')
                    ->where('p_f.tenant_id', $tenantId)
                    ->where('p_f.source_type', 'goods_receipt')
                    ->where('p_f.remaining_amount', '>', 0.0001);
            });
        } elseif ($paymentStatusFilter === 'unpaid') {
            $query->whereExists(function ($sub) use ($tenantId) {
                $sub->select(DB::raw(1))
                    ->from('payables as p_f')
                    ->whereColumn('p_f.source_id', 'gr.id')
                    ->where('p_f.tenant_id', $tenantId)
                    ->where('p_f.source_type', 'goods_receipt')
                    ->where('p_f.remaining_amount', '>', 0.0001)
                    ->where('p_f.paid_amount', '<=', 0.0001);
            })->whereNotExists(function ($sub) use ($tenantId) {
                $sub->select(DB::raw(1))
                    ->from('financial_transactions as ft_f')
                    ->whereColumn('ft_f.source_id', 'gr.id')
                    ->where('ft_f.tenant_id', $tenantId)
                    ->where('ft_f.source_type', 'quick_purchase')
                    ->where('ft_f.direction', 'out');
            });
        } elseif ($paymentStatusFilter === 'partially_paid') {
            $query->whereExists(function ($sub) use ($tenantId) {
                $sub->select(DB::raw(1))
                    ->from('payables as p_f')
                    ->whereColumn('p_f.source_id', 'gr.id')
                    ->where('p_f.tenant_id', $tenantId)
                    ->where('p_f.source_type', 'goods_receipt')
                    ->where('p_f.remaining_amount', '>', 0.0001);
            })->where(function ($sub) use ($tenantId) {
                $sub->whereExists(function ($pSub) use ($tenantId) {
                    $pSub->select(DB::raw(1))
                        ->from('payables as p_f2')
                        ->whereColumn('p_f2.source_id', 'gr.id')
                        ->where('p_f2.tenant_id', $tenantId)
                        ->where('p_f2.source_type', 'goods_receipt')
                        ->where('p_f2.paid_amount', '>', 0.0001);
                })->orWhereExists(function ($ftSub) use ($tenantId) {
                    $ftSub->select(DB::raw(1))
                        ->from('financial_transactions as ft_f')
                        ->whereColumn('ft_f.source_id', 'gr.id')
                        ->where('ft_f.tenant_id', $tenantId)
                        ->where('ft_f.source_type', 'quick_purchase')
                        ->where('ft_f.direction', 'out');
                });
            });
        }

        $paginator = $query
            ->orderByDesc('gr.receipt_date')
            ->orderByDesc('gr.id')
            ->select([
                'gr.id',
                'gr.receipt_number',
                'gr.receipt_date',
                'gr.notes',
                'gr.branch_id',
                'b.name as branch_name',
                'gr.warehouse_id',
                'w.name as warehouse_name',
                'w.warehouse_code',
                'gr.supplier_id',
                's.name as supplier_name',
            ])
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = collect($paginator->items());
        $grIds = $rows->pluck('id')->all();

        $totalsByGr = empty($grIds) ? collect() : DB::table('goods_receipt_items')
            ->where('tenant_id', $tenantId)
            ->whereIn('goods_receipt_id', $grIds)
            ->groupBy('goods_receipt_id')
            ->selectRaw('goods_receipt_id, SUM(total_cost) as total_amount, COUNT(*) as item_count')
            ->get()
            ->keyBy('goods_receipt_id');

        $initialPaidByGr = empty($grIds) ? collect() : DB::table('financial_transactions')
            ->where('tenant_id', $tenantId)
            ->where('source_type', 'quick_purchase')
            ->where('direction', 'out')
            ->whereIn('source_id', $grIds)
            ->groupBy('source_id')
            ->selectRaw('source_id, SUM(amount) as paid_amount')
            ->pluck('paid_amount', 'source_id');

        $payablesByGr = empty($grIds) ? collect() : DB::table('payables')
            ->where('tenant_id', $tenantId)
            ->where('source_type', 'goods_receipt')
            ->whereIn('source_id', $grIds)
            ->groupBy('source_id')
            ->selectRaw('source_id, SUM(paid_amount) as settled_amount, SUM(remaining_amount) as remaining_amount')
            ->get()
            ->keyBy('source_id');

        $mappedData = $rows->map(function ($r) use ($totalsByGr, $initialPaidByGr, $payablesByGr) {
            $agg = $totalsByGr->get($r->id);
            $totalAmount = (float) ($agg->total_amount ?? 0.0);
            $initialPaid = (float) ($initialPaidByGr->get($r->id) ?? 0.0);
            $pay = $payablesByGr->get($r->id);
            $settledPaid = (float) ($pay->settled_amount ?? 0.0);
            $remainingAmount = (float) ($pay->remaining_amount ?? 0.0);
            $totalPaid = $initialPaid + $settledPaid;

            $paymentStatus = $remainingAmount <= 0.0001
                ? 'paid'
                : ($totalPaid > 0.0001 ? 'partially_paid' : 'unpaid');

            return [
                'id' => (int) $r->id,
                'receipt_number' => $r->receipt_number,
                'purchase_date' => is_string($r->receipt_date)
                    ? substr($r->receipt_date, 0, 10)
                    : Carbon::parse($r->receipt_date)->toDateString(),
                'branch' => [
                    'id' => (int) $r->branch_id,
                    'name' => $r->branch_name,
                ],
                'warehouse' => [
                    'id' => (int) $r->warehouse_id,
                    'warehouse_code' => $r->warehouse_code,
                    'name' => $r->warehouse_name,
                ],
                'supplier' => $r->supplier_id ? [
                    'id' => (int) $r->supplier_id,
                    'name' => $r->supplier_name,
                ] : null,
                'item_count' => (int) ($agg->item_count ?? 0),
                'total_amount' => round($totalAmount, 2),
                'paid_amount' => round($totalPaid, 2),
                'remaining_amount' => round($remainingAmount, 2),
                'payment_status' => $paymentStatus,
                'notes' => $r->notes,
            ];
        })->values()->all();

        return [
            'current_page' => $paginator->currentPage(),
            'data' => $mappedData,
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ];
    }

    /**
     * Detail Transaksi Pembelian Cepat beserta item, mutasi pembayaran, payable, dan referensi jurnal.
     */
    public function getQuickPurchaseDetail(int $tenantId, User $user, int $id): array
    {
        $gr = DB::table('goods_receipts as gr')
            ->join('branches as b', function ($join) use ($tenantId) {
                $join->on('b.id', '=', 'gr.branch_id')
                    ->where('b.tenant_id', $tenantId);
            })
            ->join('warehouses as w', function ($join) use ($tenantId) {
                $join->on('w.id', '=', 'gr.warehouse_id')
                    ->where('w.tenant_id', $tenantId);
            })
            ->leftJoin('suppliers as s', function ($join) use ($tenantId) {
                $join->on('s.id', '=', 'gr.supplier_id')
                    ->where('s.tenant_id', $tenantId);
            })
            ->where('gr.tenant_id', $tenantId)
            ->where('gr.id', $id)
            ->whereNull('gr.deleted_at')
            ->whereNull('gr.purchase_order_id')
            ->where('gr.receipt_number', 'like', 'QP-%')
            ->first([
                'gr.*',
                'b.branch_code',
                'b.name as branch_name',
                'w.warehouse_code',
                'w.name as warehouse_name',
                's.code as supplier_code',
                's.name as supplier_name',
            ]);

        if (!$gr) {
            throw new NotFoundHttpException('Dokumen Pembelian Cepat tidak ditemukan.');
        }

        if (!$user->canAccessBranch((int) $gr->branch_id, $tenantId)) {
            throw new AccessDeniedHttpException('Anda tidak memiliki akses ke cabang dokumen pembelian ini.');
        }

        if (!$user->canAccessWarehouse((int) $gr->warehouse_id, (int) $gr->branch_id, $tenantId)) {
            throw new AccessDeniedHttpException('Anda tidak memiliki akses ke gudang dokumen pembelian ini.');
        }

        $items = DB::table('goods_receipt_items as gri')
            ->join('product_variants as pv', function ($join) use ($tenantId) {
                $join->on('pv.id', '=', 'gri.product_variant_id')
                    ->where('pv.tenant_id', $tenantId);
            })
            ->join('products as p', function ($join) use ($tenantId) {
                $join->on('p.id', '=', 'pv.product_id')
                    ->where('p.tenant_id', $tenantId);
            })
            ->where('gri.tenant_id', $tenantId)
            ->where('gri.goods_receipt_id', $gr->id)
            ->get([
                'gri.id',
                'gri.product_variant_id',
                'pv.sku',
                'pv.variant_name',
                'p.product_name',
                'gri.accepted_qty',
                'gri.unit_cost',
                'gri.total_cost',
            ])
            ->map(fn ($item) => [
                'id' => (int) $item->id,
                'product_variant_id' => (int) $item->product_variant_id,
                'sku' => $item->sku,
                'product_name' => $item->variant_name && $item->variant_name !== 'Default'
                    ? "{$item->product_name} ({$item->variant_name})"
                    : $item->product_name,
                'quantity' => (float) $item->accepted_qty,
                'unit_price' => round((float) $item->unit_cost, 2),
                'total_cost' => round((float) $item->total_cost, 2),
            ])
            ->values()
            ->all();

        $totalAmount = round(array_sum(array_column($items, 'total_cost')), 2);

        $payable = DB::table('payables')
            ->where('tenant_id', $tenantId)
            ->where('source_type', 'goods_receipt')
            ->where('source_id', $gr->id)
            ->first();

        $initialPayments = DB::table('financial_transactions as ft')
            ->join('financial_accounts as fa', function ($join) use ($tenantId) {
                $join->on('fa.id', '=', 'ft.financial_account_id')
                    ->where('fa.tenant_id', $tenantId);
            })
            ->where('ft.tenant_id', $tenantId)
            ->where('ft.source_type', 'quick_purchase')
            ->where('ft.source_id', $gr->id)
            ->where('ft.direction', 'out')
            ->get([
                'ft.id',
                'ft.transaction_number',
                'ft.transaction_date',
                'ft.amount',
                'ft.source_type',
                'ft.notes',
                'fa.account_name',
                'fa.account_type',
            ]);

        $settlementPayments = $payable ? DB::table('financial_transactions as ft')
            ->join('financial_accounts as fa', function ($join) use ($tenantId) {
                $join->on('fa.id', '=', 'ft.financial_account_id')
                    ->where('fa.tenant_id', $tenantId);
            })
            ->where('ft.tenant_id', $tenantId)
            ->where('ft.source_type', 'payable_payment')
            ->where('ft.source_id', $payable->id)
            ->where('ft.direction', 'out')
            ->get([
                'ft.id',
                'ft.transaction_number',
                'ft.transaction_date',
                'ft.amount',
                'ft.source_type',
                'ft.notes',
                'fa.account_name',
                'fa.account_type',
            ]) : collect();

        $payments = $initialPayments->concat($settlementPayments)
            ->sortBy('transaction_date')
            ->values()
            ->map(fn ($p) => [
                'id' => (int) $p->id,
                'transaction_number' => $p->transaction_number,
                'transaction_date' => (string) $p->transaction_date,
                'amount' => round((float) $p->amount, 2),
                'source_type' => $p->source_type,
                'account_name' => $p->account_name,
                'account_type' => $p->account_type,
                'notes' => $p->notes,
            ])
            ->all();

        $totalPaid = round(array_sum(array_column($payments, 'amount')), 2);
        $remainingAmount = $payable ? round((float) $payable->remaining_amount, 2) : 0.0;
        $paymentStatus = $remainingAmount <= 0.0001
            ? 'paid'
            : ($totalPaid > 0.0001 ? 'partially_paid' : 'unpaid');

        $settlementFtIds = $settlementPayments->pluck('id')->all();
        $journals = DB::table('journal_entries')
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($gr, $settlementFtIds) {
                $q->where(function ($sub) use ($gr) {
                    $sub->where('source_type', 'quick_purchase')
                        ->where('source_id', $gr->id);
                });
                if (!empty($settlementFtIds)) {
                    $q->orWhere(function ($sub) use ($settlementFtIds) {
                        $sub->where('source_type', 'payable_payment')
                            ->whereIn('source_id', $settlementFtIds);
                    });
                }
            })
            ->orderBy('id')
            ->get(['id', 'entry_number', 'entry_date', 'source_type', 'description', 'status'])
            ->map(fn ($j) => [
                'id' => (int) $j->id,
                'entry_number' => $j->entry_number,
                'entry_date' => (string) $j->entry_date,
                'source_type' => $j->source_type,
                'description' => $j->description,
                'status' => $j->status,
            ])
            ->values()
            ->all();

        return [
            'id' => (int) $gr->id,
            'receipt_number' => $gr->receipt_number,
            'purchase_date' => is_string($gr->receipt_date)
                ? substr($gr->receipt_date, 0, 10)
                : Carbon::parse($gr->receipt_date)->toDateString(),
            'branch' => [
                'id' => (int) $gr->branch_id,
                'branch_code' => $gr->branch_code,
                'name' => $gr->branch_name,
            ],
            'warehouse' => [
                'id' => (int) $gr->warehouse_id,
                'warehouse_code' => $gr->warehouse_code,
                'name' => $gr->warehouse_name,
            ],
            'supplier' => $gr->supplier_id ? [
                'id' => (int) $gr->supplier_id,
                'code' => $gr->supplier_code,
                'name' => $gr->supplier_name,
            ] : null,
            'notes' => $gr->notes,
            'items' => $items,
            'total_amount' => $totalAmount,
            'paid_amount' => $totalPaid,
            'remaining_amount' => $remainingAmount,
            'payment_status' => $paymentStatus,
            'payments' => $payments,
            'payable' => $payable ? [
                'id' => (int) $payable->id,
                'payable_number' => $payable->payable_number,
                'due_date' => $payable->due_date,
                'original_amount' => round((float) $payable->original_amount, 2),
                'paid_amount' => round((float) $payable->paid_amount, 2),
                'remaining_amount' => round((float) $payable->remaining_amount, 2),
                'status' => $payable->status,
            ] : null,
            'journals' => $journals,
        ];
    }
}
