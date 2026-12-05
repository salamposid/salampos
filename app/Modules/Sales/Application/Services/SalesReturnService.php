<?php

namespace App\Modules\Sales\Application\Services;

use App\Models\User;
use App\Modules\Inventory\Application\Services\InventoryService;
use App\Modules\Sales\Domain\Models\PaymentRefund;
use App\Modules\Sales\Domain\Models\Sale;
use App\Modules\Sales\Domain\Models\SaleItem;
use App\Modules\Sales\Domain\Models\SalesReturn;
use App\Modules\Sales\Domain\Models\SalesReturnItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesReturnService
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    /**
     * Cari Transaksi Penjualan Berdasarkan Nomor Faktur untuk Retur
     */
    public function lookupSaleForReturn(int $tenantId, string $invoiceNumber): ?array
    {
        $sale = Sale::withoutGlobalScopes()
            ->with(['items.variant.product', 'items.variant.baseUnit', 'customer'])
            ->where('tenant_id', $tenantId)
            ->where('invoice_number', trim($invoiceNumber))
            ->first();

        if (!$sale) {
            return null;
        }

        // Ambil riwayat item yang sudah pernah diretur sebelumnya
        $existingReturns = SalesReturnItem::withoutGlobalScopes()
            ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
            ->where('sales_returns.sale_id', $sale->id)
            ->where('sales_returns.status', '!=', 'cancelled')
            ->select('sales_return_items.sale_item_id', DB::raw('SUM(sales_return_items.quantity) as returned_qty'))
            ->groupBy('sales_return_items.sale_item_id')
            ->pluck('returned_qty', 'sale_item_id')
            ->toArray();

        $items = [];
        foreach ($sale->items as $item) {
            $alreadyReturned = (float) ($existingReturns[$item->id] ?? 0.0);
            $purchasedQty = (float) $item->quantity;
            $maxReturnable = max(0.0, $purchasedQty - $alreadyReturned);

            $items[] = [
                'sale_item_id' => $item->id,
                'product_variant_id' => $item->product_variant_id,
                'product_name' => $item->variant?->product?->name ?? $item->variant?->variant_name ?? 'Produk #' . $item->product_variant_id,
                'sku' => $item->variant?->sku ?? '-',
                'unit_name' => $item->variant?->baseUnit?->unit_name ?? 'Pcs',
                'purchased_qty' => $purchasedQty,
                'already_returned_qty' => $alreadyReturned,
                'max_returnable_qty' => $maxReturnable,
                'unit_price' => (float) $item->unit_price,
                'subtotal' => (float) $item->subtotal,
            ];
        }

        return [
            'sale_id' => $sale->id,
            'invoice_number' => $sale->invoice_number,
            'sale_date' => $sale->sale_date,
            'customer_name' => $sale->customer?->name ?? 'Pelanggan Umum',
            'order_type' => $sale->order_type,
            'branch_id' => $sale->branch_id,
            'warehouse_id' => $sale->warehouse_id,
            'grand_total' => (float) $sale->grand_total,
            'items' => $items,
        ];
    }

    /**
     * Proses Retur Penjualan & Pengembalian Dana (Refund)
     */
    public function processReturn(array $payload, int $userId): SalesReturn
    {
        $tenantId = (int) $payload['tenant_id'];
        $saleId = (int) $payload['sale_id'];
        $refundMethod = $payload['refund_method'] ?? 'cash';
        $reason = $payload['reason'] ?? 'Retur barang rusak / komplain pelanggan';
        $itemsToReturn = $payload['items'] ?? [];

        if (empty($itemsToReturn)) {
            throw ValidationException::withMessages([
                'items' => 'Item yang diretur tidak boleh kosong.',
            ]);
        }

        // Agregasi kuantitas per sale_item_id agar duplikasi item dalam satu request tidak melewati batas retur
        $aggregatedItems = [];
        foreach ($itemsToReturn as $retItem) {
            $saleItemId = (int) $retItem['sale_item_id'];
            $qty = (float) $retItem['quantity'];
            if ($qty <= 0) {
                continue;
            }
            if (!isset($aggregatedItems[$saleItemId])) {
                $aggregatedItems[$saleItemId] = [
                    'sale_item_id' => $saleItemId,
                    'quantity' => 0.0,
                    'return_reason' => $retItem['return_reason'] ?? $reason,
                ];
            }
            $aggregatedItems[$saleItemId]['quantity'] += $qty;
        }

        if (empty($aggregatedItems)) {
            throw ValidationException::withMessages([
                'items' => 'Kuantitas item yang diretur harus lebih besar dari nol.',
            ]);
        }

        return DB::transaction(function () use (
            $tenantId,
            $saleId,
            $refundMethod,
            $reason,
            $aggregatedItems,
            $userId
        ) {
            $sale = Sale::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $saleId)
                ->lockForUpdate()
                ->firstOrFail();

            // Tahap 4: branch_id & warehouse_id retur WAJIB berasal dari transaksi penjualan asli
            $branchId = (int) $sale->branch_id;
            $warehouseId = (int) $sale->warehouse_id;

            if ($branchId <= 0 || $warehouseId <= 0) {
                throw ValidationException::withMessages([
                    'sale_id' => 'Transaksi penjualan asli tidak memiliki referensi cabang atau gudang yang valid.',
                ]);
            }

            $user = User::findOrFail($userId);
            if (!$user->canAccessBranch($branchId, $tenantId)) {
                throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException(
                    'Anda tidak memiliki akses ke cabang transaksi penjualan ini.'
                );
            }

            $isActiveMapping = DB::table('branch_warehouse as bw')
                ->join('warehouses as w', 'w.id', '=', 'bw.warehouse_id')
                ->where('bw.tenant_id', $tenantId)
                ->where('bw.branch_id', $branchId)
                ->where('bw.warehouse_id', $warehouseId)
                ->where('bw.status', 'active')
                ->where('w.tenant_id', $tenantId)
                ->where('w.status', 'active')
                ->exists();

            if ($isActiveMapping) {
                if (!$user->canAccessWarehouse($warehouseId, $branchId, $tenantId)) {
                    throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException(
                        'Anda tidak memiliki hak akses ke gudang asal transaksi penjualan ini.'
                    );
                }
            } else {
                // Retur historis: pemetaan cabang-gudang atau gudang sudah tidak aktif, wajib otorisasi khusus
                if (!$this->canProcessHistoricalReturn($user, $tenantId, $branchId)) {
                    throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException(
                        'Retur historis untuk gudang yang sudah tidak aktif memerlukan otorisasi khusus supervisor atau admin.'
                    );
                }
            }

            $dateStr = Carbon::now()->format('Ymd');
            $countToday = SalesReturn::withoutGlobalScopes()
                ->withTrashed()
                ->where('tenant_id', $tenantId)
                ->whereDate('created_at', Carbon::today())
                ->count() + 1;
            $returnNumber = sprintf('RET-%s-%04d', $dateStr, $countToday);

            $salesReturn = SalesReturn::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'sale_id' => $sale->id,
                'branch_id' => $branchId,
                'return_number' => $returnNumber,
                'return_date' => now(),
                'total_refund_amount' => 0,
                'status' => 'completed',
                'reason' => $reason,
                'processed_by_user_id' => $userId,
            ]);

            $totalRefund = 0.0;

            foreach ($aggregatedItems as $retItem) {
                $saleItemId = (int) $retItem['sale_item_id'];
                $returnQty = (float) $retItem['quantity'];

                if ($returnQty <= 0) {
                    continue;
                }

                $saleItem = SaleItem::withoutGlobalScopes()
                    ->where('id', $saleItemId)
                    ->where('sale_id', $sale->id)
                    ->firstOrFail();

                // Validasi batas maksimum kuantitas yang bisa diretur (kecualikan retur yang dibatalkan)
                $alreadyReturned = (float) \Illuminate\Support\Facades\DB::table('sales_return_items as sri')
                    ->join('sales_returns as sr', 'sr.id', '=', 'sri.sales_return_id')
                    ->where('sri.tenant_id', $tenantId)
                    ->where('sri.sale_item_id', $saleItemId)
                    ->where('sr.status', '!=', 'cancelled')
                    ->sum('sri.quantity');

                $maxAvailable = (float) $saleItem->quantity - $alreadyReturned;
                if ($returnQty > $maxAvailable) {
                    throw ValidationException::withMessages([
                        'quantity' => "Kuantitas retur untuk item #{$saleItemId} melebihi sisa pembelian (Maks: {$maxAvailable}).",
                    ]);
                }

                // Hitung nilai bersih proporsional item (setelah diskon & pajak per item)
                $soldQty = max(0.0001, (float) $saleItem->quantity);
                $netUnitPrice = ((float) ($saleItem->total ?? 0) > 0)
                    ? ((float) $saleItem->total / $soldQty)
                    : (float) $saleItem->unit_price;
                $unitPrice = round($netUnitPrice, 4);
                $itemSubtotal = round($returnQty * $unitPrice, 4);
                $totalRefund += $itemSubtotal;

                // Simpan item retur
                SalesReturnItem::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'sales_return_id' => $salesReturn->id,
                    'sale_item_id' => $saleItemId,
                    'product_variant_id' => $saleItem->product_variant_id,
                    'quantity' => $returnQty,
                    'unit_price' => $unitPrice,
                    'subtotal' => $itemSubtotal,
                    'return_reason' => $retItem['return_reason'] ?? $reason,
                ]);

                // Gunakan HPP historis saat terjual atau Moving Average berjalan (jangan 0)
                $restoreUnitCost = (float) ($saleItem->unit_cost ?? 0);
                if ($restoreUnitCost <= 0) {
                    $restoreUnitCost = (float) (\Illuminate\Support\Facades\DB::table('inventory_cost_balances')
                        ->where('tenant_id', $tenantId)
                        ->where('warehouse_id', $sale->warehouse_id)
                        ->where('product_variant_id', $saleItem->product_variant_id)
                        ->value('moving_average_cost') ?? 0);
                }

                // Restorasi stok fisik ke gudang persediaan
                $this->inventoryService->recordStockIn(
                    tenantId: $tenantId,
                    warehouseId: $sale->warehouse_id,
                    productVariantId: $saleItem->product_variant_id,
                    quantity: $returnQty,
                    unitCost: $restoreUnitCost,
                    transactionType: 'sales_return',
                    referenceType: 'sales_returns',
                    referenceId: $salesReturn->id,
                    userId: $userId,
                    notes: "Restorasi stok dari retur penjualan {$returnNumber}"
                );
            }

            // Batasi total refund agar tidak melebihi nominal yang benar-benar dibayar pelanggan
            $previousRefunded = (float) PaymentRefund::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('sale_id', $sale->id)
                ->where('status', 'completed')
                ->sum('refund_amount');
            $maxRefundable = max(0.0, (float) $sale->paid_amount - $previousRefunded);
            $effectiveRefund = min($totalRefund, $maxRefundable);

            // Perbarui total pengembalian dana
            $salesReturn->update([
                'total_refund_amount' => $effectiveRefund,
            ]);

            // Buat catatan Payment Refund
            $refundNumber = sprintf('REF-%s-%04d', $dateStr, $countToday);
            PaymentRefund::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'sale_id' => $sale->id,
                'payment_id' => null,
                'refund_number' => $refundNumber,
                'refund_amount' => $effectiveRefund,
                'refund_method' => $refundMethod,
                'reason' => $reason,
                'status' => 'completed',
                'approved_by_user_id' => $userId,
                'created_by_user_id' => $userId,
            ]);

            return $salesReturn->load(['sale', 'items.variant.product', 'processedBy']);
        });
    }

    /**
     * Riwayat Seluruh Retur Penjualan
     */
    public function getReturnHistory(int $tenantId, ?int $branchId = null, ?array $allowedBranchIds = null)
    {
        $query = SalesReturn::withoutGlobalScopes()
            ->with(['sale.customer', 'items.variant.product', 'processedBy'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id');

        if ($branchId) {
            $query->where('branch_id', $branchId);
        } elseif ($allowedBranchIds !== null) {
            if (empty($allowedBranchIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('branch_id', $allowedBranchIds);
            }
        }

        return $query->paginate(20);
    }

    /**
     * Otorisasi khusus untuk memproses retur historis (pemetaan cabang-gudang sudah non-aktif).
     * Tetap dibatasi pada tenant & cabang penjualan asli, sehingga tidak dapat digunakan untuk mutasi gudang lain.
     */
    private function canProcessHistoricalReturn(User $user, int $tenantId, int $branchId): bool
    {
        $role = strtolower((string) $user->role);
        if (in_array($role, ['super_admin', 'owner', 'admin', 'manager'], true)) {
            return true;
        }

        $isTenantOwner = DB::table('tenants')
            ->where('id', $tenantId)
            ->where('owner_user_id', $user->id)
            ->exists();
        if ($isTenantOwner) {
            return true;
        }

        return DB::table('user_role_assignments as ura')
            ->join('roles as r', 'r.id', '=', 'ura.role_id')
            ->where('ura.tenant_id', $tenantId)
            ->where('ura.user_id', $user->id)
            ->where(function ($q) use ($branchId) {
                $q->whereNull('ura.branch_id')
                    ->orWhere('ura.branch_id', $branchId);
            })
            ->whereIn(DB::raw('LOWER(r.name)'), ['owner', 'admin', 'manager', 'supervisor'])
            ->exists();
    }
}
