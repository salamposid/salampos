<?php

namespace App\Modules\Inventory\Application\Services;

use App\Modules\Inventory\Domain\Models\InventoryBalance;
use App\Modules\Inventory\Domain\Models\InventoryTransaction;
use App\Modules\Inventory\Domain\Models\InventoryTransactionItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    public function __construct(
        protected MovingAverageCostService $macService
    ) {}

    /**
     * Mutasi Masuk Stok Fisik Gudang (Inbound)
     * Digunakan oleh: Goods Receipt Pembelian, Retur Penjualan, Transfer Masuk, Penyesuaian Masuk
     */
    public function recordStockIn(
        int $tenantId,
        int $warehouseId,
        int $productVariantId,
        float $quantity,
        ?float $unitCost = null,
        string $transactionType = 'purchase_receipt',
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $userId = null,
        ?string $notes = null
    ): array {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Kuantitas stok masuk harus lebih besar dari 0.');
        }

        return DB::transaction(function () use (
            $tenantId,
            $warehouseId,
            $productVariantId,
            $quantity,
            $unitCost,
            $transactionType,
            $referenceType,
            $referenceId,
            $userId,
            $notes
        ) {
            // 1. Kunci baris saldo agregat gudang dengan lockForUpdate
            $balance = InventoryBalance::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $productVariantId)
                ->lockForUpdate()
                ->first();

            if (!$balance) {
                $balance = InventoryBalance::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'warehouse_id' => $warehouseId,
                    'product_variant_id' => $productVariantId,
                    'on_hand_qty' => $quantity,
                    'reserved_qty' => 0,
                    'available_qty' => $quantity,
                ]);
                $newOnHand = $quantity;
            } else {
                $newOnHand = (float) $balance->on_hand_qty + $quantity;
                $newAvailable = $newOnHand - (float) $balance->reserved_qty;

                $balance->update([
                    'on_hand_qty' => $newOnHand,
                    'available_qty' => $newAvailable,
                ]);
            }

            // 2. Rekalkulasi HPP Moving Average
            $macResult = $this->macService->recalculateOnInbound(
                tenantId: $tenantId,
                warehouseId: $warehouseId,
                productVariantId: $productVariantId,
                incomingQty: $quantity,
                incomingUnitPrice: $unitCost
            );

            // 3. Buat Catatan Buku Besar Mutasi (Inventory Transaction & Items)
            $trxNumber = 'TRX-IN-' . date('Ymd') . '-' . strtoupper(Str::random(6));
            $transaction = InventoryTransaction::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'warehouse_id' => $warehouseId,
                'transaction_number' => $trxNumber,
                'transaction_type' => $transactionType,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'transaction_date' => now(),
                'notes' => $notes,
                'created_by_user_id' => $userId,
            ]);

            $trxItem = InventoryTransactionItem::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'inventory_transaction_id' => $transaction->id,
                'product_variant_id' => $productVariantId,
                'quantity' => $quantity,
                'unit_cost' => $macResult['new_cost'],
                'total_cost' => round($quantity * $macResult['new_cost'], 4),
                'balance_after_qty' => $newOnHand,
                'notes' => $notes,
            ]);

            $costKnown = (bool) ($macResult['cost_known'] ?? true);

            return [
                'transaction_id' => $transaction->id,
                'transaction_number' => $trxNumber,
                'on_hand_qty' => $newOnHand,
                'available_qty' => $balance->available_qty,
                'unit_cost' => $costKnown ? $macResult['new_cost'] : null,
                'cost_known' => $costKnown,
                'total_value' => $macResult['new_total_value'],
            ];
        });
    }

    /**
     * Mutasi Keluar Stok Fisik Gudang (Outbound)
     * Digunakan oleh: Penjualan Kasir POS, Retur Pembelian, Transfer Keluar, Kerusakan Barang
     */
    public function recordStockOut(
        int $tenantId,
        int $warehouseId,
        int $productVariantId,
        float $quantity,
        string $transactionType = 'sale',
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $userId = null,
        ?string $notes = null,
        bool $allowNegative = false
    ): array {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Kuantitas stok keluar harus lebih besar dari 0.');
        }

        return DB::transaction(function () use (
            $tenantId,
            $warehouseId,
            $productVariantId,
            $quantity,
            $transactionType,
            $referenceType,
            $referenceId,
            $userId,
            $notes,
            $allowNegative
        ) {
            // 1. Kunci baris saldo dengan lockForUpdate
            $balance = InventoryBalance::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $productVariantId)
                ->lockForUpdate()
                ->first();

            $currentOnHand = $balance ? (float) $balance->on_hand_qty : 0.0;
            $currentReserved = $balance ? (float) $balance->reserved_qty : 0.0;
            $available = $currentOnHand - $currentReserved;

            // Validasi ketersediaan stok jika mode strict (tidak mengizinkan stok minus)
            if (!$allowNegative && $available < $quantity) {
                throw ValidationException::withMessages([
                    'stock' => sprintf(
                        'Stok persediaan tidak mencukupi di gudang ini. Sisa tersedia: %.2f unit, diminta: %.2f unit.',
                        $available,
                        $quantity
                    ),
                ]);
            }

            $newOnHand = $currentOnHand - $quantity;
            $newAvailable = $newOnHand - $currentReserved;

            if (!$balance) {
                $balance = InventoryBalance::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'warehouse_id' => $warehouseId,
                    'product_variant_id' => $productVariantId,
                    'on_hand_qty' => $newOnHand,
                    'reserved_qty' => 0,
                    'available_qty' => $newAvailable,
                ]);
            } else {
                $balance->update([
                    'on_hand_qty' => $newOnHand,
                    'available_qty' => $newAvailable,
                ]);
            }

            // 2. Ambil HPP saat barang keluar
            $currentCost = $this->macService->reduceOnOutbound(
                tenantId: $tenantId,
                warehouseId: $warehouseId,
                productVariantId: $productVariantId,
                outboundQty: $quantity
            );

            // 3. Catat di Buku Besar Mutasi
            $trxNumber = 'TRX-OUT-' . date('Ymd') . '-' . strtoupper(Str::random(6));
            $transaction = InventoryTransaction::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'warehouse_id' => $warehouseId,
                'transaction_number' => $trxNumber,
                'transaction_type' => $transactionType,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'transaction_date' => now(),
                'notes' => $notes,
                'created_by_user_id' => $userId,
            ]);

            InventoryTransactionItem::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'inventory_transaction_id' => $transaction->id,
                'product_variant_id' => $productVariantId,
                'quantity' => -$quantity, // Ditandai minus untuk audit trail
                'unit_cost' => $currentCost,
                'total_cost' => round($quantity * $currentCost, 4),
                'balance_after_qty' => $newOnHand,
                'notes' => $notes,
            ]);

            return [
                'transaction_id' => $transaction->id,
                'transaction_number' => $trxNumber,
                'on_hand_qty' => $newOnHand,
                'available_qty' => $newAvailable,
                'unit_cost' => $currentCost,
            ];
        });
    }

    /**
     * Lakukan Soft-Reservation Stok untuk Transaksi Omnichannel / B2B
     */
    public function reserveStock(
        int $tenantId,
        int $warehouseId,
        int $productVariantId,
        float $quantity,
        string $reservationType = 'omnichannel',
        ?int $referenceId = null,
        int $ttlMinutes = 30
    ): \App\Modules\Inventory\Domain\Models\InventoryReservation {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Kuantitas reservasi harus lebih besar dari 0.');
        }

        return DB::transaction(function () use (
            $tenantId,
            $warehouseId,
            $productVariantId,
            $quantity,
            $reservationType,
            $referenceId,
            $ttlMinutes
        ) {
            $balance = InventoryBalance::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $productVariantId)
                ->lockForUpdate()
                ->first();

            $currentOnHand = $balance ? (float) $balance->on_hand_qty : 0.0;
            $currentReserved = $balance ? (float) $balance->reserved_qty : 0.0;
            $available = $currentOnHand - $currentReserved;

            if ($available < $quantity) {
                throw ValidationException::withMessages([
                    'stock' => sprintf(
                        'Stok tidak mencukupi untuk reservasi. Sisa tersedia: %.2f unit, diminta: %.2f unit.',
                        $available,
                        $quantity
                    ),
                ]);
            }

            $newReserved = $currentReserved + $quantity;
            $newAvailable = $currentOnHand - $newReserved;

            $balance->update([
                'reserved_qty' => $newReserved,
                'available_qty' => $newAvailable,
            ]);

            return \App\Modules\Inventory\Domain\Models\InventoryReservation::create([
                'tenant_id' => $tenantId,
                'warehouse_id' => $warehouseId,
                'product_variant_id' => $productVariantId,
                'warehouse_location_id' => null,
                'reservation_type' => $reservationType,
                'reference_id' => $referenceId,
                'reserved_qty' => $quantity,
                'status' => 'active',
                'expires_at' => now()->addMinutes($ttlMinutes),
            ]);
        });
    }

    /**
     * Lepas Soft-Reservation Stok (Batal/Expired)
     */
    public function releaseReservation(int $tenantId, int $reservationId): void
    {
        DB::transaction(function () use ($tenantId, $reservationId) {
            $reservation = \App\Modules\Inventory\Domain\Models\InventoryReservation::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $reservationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($reservation->status !== 'active') {
                return;
            }

            $balance = InventoryBalance::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('warehouse_id', $reservation->warehouse_id)
                ->where('product_variant_id', $reservation->product_variant_id)
                ->lockForUpdate()
                ->first();

            if ($balance) {
                $newReserved = max(0.0, (float) $balance->reserved_qty - (float) $reservation->reserved_qty);
                $newAvailable = (float) $balance->on_hand_qty - $newReserved;
                $balance->update([
                    'reserved_qty' => $newReserved,
                    'available_qty' => $newAvailable,
                ]);
            }

            $reservation->update(['status' => 'cancelled']);
        });
    }

    /**
     * Penuhi Reservasi dan Konversi ke Mutasi Keluar Fisik
     */
    public function fulfillReservation(
        int $tenantId,
        int $reservationId,
        string $transactionType = 'omnichannel_fulfillment',
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $userId = null
    ): array {
        return DB::transaction(function () use (
            $tenantId,
            $reservationId,
            $transactionType,
            $referenceType,
            $referenceId,
            $userId
        ) {
            $reservation = \App\Modules\Inventory\Domain\Models\InventoryReservation::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $reservationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($reservation->status !== 'active') {
                throw new \RuntimeException("Status reservasi bukan active (#{$reservationId}).");
            }

            $warehouseId = $reservation->warehouse_id;
            $productVariantId = $reservation->product_variant_id;
            $quantity = (float) $reservation->reserved_qty;

            // 1. Kurangi reserved_qty
            $balance = InventoryBalance::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $productVariantId)
                ->lockForUpdate()
                ->firstOrFail();

            $newReserved = max(0.0, (float) $balance->reserved_qty - $quantity);
            $newOnHand = (float) $balance->on_hand_qty - $quantity;
            $newAvailable = $newOnHand - $newReserved;

            $balance->update([
                'on_hand_qty' => $newOnHand,
                'reserved_qty' => $newReserved,
                'available_qty' => $newAvailable,
            ]);

            // 2. Ambil HPP saat barang keluar
            $currentCost = $this->macService->reduceOnOutbound(
                tenantId: $tenantId,
                warehouseId: $warehouseId,
                productVariantId: $productVariantId,
                outboundQty: $quantity
            );

            // 3. Catat di Buku Besar Mutasi
            $trxNumber = 'TRX-OUT-' . date('Ymd') . '-' . strtoupper(Str::random(6));
            $transaction = InventoryTransaction::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'warehouse_id' => $warehouseId,
                'transaction_number' => $trxNumber,
                'transaction_type' => $transactionType,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'transaction_date' => now(),
                'notes' => 'Fulfillment dari Reservasi #' . $reservationId,
                'created_by_user_id' => $userId,
            ]);

            InventoryTransactionItem::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'inventory_transaction_id' => $transaction->id,
                'product_variant_id' => $productVariantId,
                'quantity' => -$quantity,
                'unit_cost' => $currentCost,
                'total_cost' => round($quantity * $currentCost, 4),
                'balance_after_qty' => $newOnHand,
                'notes' => 'Fulfillment dari Reservasi #' . $reservationId,
            ]);

            $reservation->update(['status' => 'fulfilled']);

            return [
                'transaction_id' => $transaction->id,
                'transaction_number' => $trxNumber,
                'on_hand_qty' => $newOnHand,
                'available_qty' => $newAvailable,
                'unit_cost' => $currentCost,
            ];
        });
    }

    /**
     * Dapatkan saldo stok terkini
     */
    public function getStockBalance(int $tenantId, int $warehouseId, int $productVariantId): array
    {
        $balance = InventoryBalance::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId)
            ->first();

        $cost = DB::table('inventory_cost_balances')
            ->where('tenant_id', $tenantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId)
            ->first();

        return [
            'on_hand_qty' => $balance ? (float) $balance->on_hand_qty : 0.0,
            'reserved_qty' => $balance ? (float) $balance->reserved_qty : 0.0,
            'available_qty' => $balance ? (float) $balance->available_qty : 0.0,
            'moving_average_cost' => $cost ? (float) $cost->moving_average_cost : 0.0,
            'total_value' => $cost ? (float) $cost->total_value : 0.0,
        ];
    }

    /**
     * Transfer Stok Antar Gudang (Multi-Warehouse Transfer)
     */
    public function createStockTransfer(
        int $tenantId,
        int $sourceWarehouseId,
        int $destWarehouseId,
        array $items,
        ?string $notes = null,
        ?int $userId = null
    ): \App\Modules\Inventory\Domain\Models\StockTransfer {
        if ($sourceWarehouseId === $destWarehouseId) {
            throw ValidationException::withMessages([
                'destination_warehouse_id' => 'Gudang asal dan gudang tujuan tidak boleh sama.',
            ]);
        }

        if (empty($items)) {
            throw ValidationException::withMessages([
                'items' => 'Item transfer stok tidak boleh kosong.',
            ]);
        }

        return DB::transaction(function () use (
            $tenantId,
            $sourceWarehouseId,
            $destWarehouseId,
            $items,
            $notes,
            $userId
        ) {
            $transferNumber = 'TRF-' . date('Ymd') . '-' . strtoupper(Str::random(5));

            $transfer = \App\Modules\Inventory\Domain\Models\StockTransfer::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'transfer_number' => $transferNumber,
                'source_warehouse_id' => $sourceWarehouseId,
                'destination_warehouse_id' => $destWarehouseId,
                'transfer_date' => now()->toDateString(),
                'status' => 'completed',
                'notes' => $notes,
                'created_by_user_id' => $userId,
                'approved_by_user_id' => $userId,
                'shipped_at' => now(),
                'completed_at' => now(),
            ]);

            foreach ($items as $item) {
                $variantId = (int) $item['product_variant_id'];
                $quantity = (float) $item['quantity'];

                if ($quantity <= 0) {
                    continue;
                }

                // Mutasi Keluar dari Gudang Asal
                $outResult = $this->recordStockOut(
                    tenantId: $tenantId,
                    warehouseId: $sourceWarehouseId,
                    productVariantId: $variantId,
                    quantity: $quantity,
                    transactionType: 'transfer_out',
                    referenceType: 'stock_transfers',
                    referenceId: $transfer->id,
                    userId: $userId,
                    notes: "Transfer keluar ke Gudang #{$destWarehouseId} ({$transferNumber})"
                );

                $unitCost = (float) ($outResult['unit_cost'] ?? 0.0);

                // Mutasi Masuk ke Gudang Tujuan
                $this->recordStockIn(
                    tenantId: $tenantId,
                    warehouseId: $destWarehouseId,
                    productVariantId: $variantId,
                    quantity: $quantity,
                    unitCost: $unitCost,
                    transactionType: 'transfer_in',
                    referenceType: 'stock_transfers',
                    referenceId: $transfer->id,
                    userId: $userId,
                    notes: "Transfer masuk dari Gudang #{$sourceWarehouseId} ({$transferNumber})"
                );

                // Rekam detail item transfer
                \App\Modules\Inventory\Domain\Models\StockTransferItem::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'stock_transfer_id' => $transfer->id,
                    'product_variant_id' => $variantId,
                    'requested_qty' => $quantity,
                    'shipped_qty' => $quantity,
                    'received_qty' => $quantity,
                    'unit_cost' => $unitCost,
                ]);
            }

            return $transfer->load(['sourceWarehouse', 'destinationWarehouse', 'items.variant.product']);
        });
    }

    /**
     * Dapatkan Peringatan Batas Stok Minimum & Rekomendasi Reorder Point
     */
    public function getLowStockAlerts(int $tenantId, ?int $warehouseId = null): array
    {
        $query = InventoryBalance::withoutGlobalScopes()
            ->with(['variant.product', 'variant.baseUnit', 'warehouse'])
            ->where('tenant_id', $tenantId);

        if ($warehouseId) {
            $query->where('warehouse_id', $warehouseId);
        }

        $balances = $query->get();

        $alerts = [];
        foreach ($balances as $b) {
            $avail = (float) $b->available_qty;
            $min = (float) $b->min_stock_qty;
            $reorder = (float) $b->reorder_point_qty;

            // Trigger alert jika stok <= reorder point atau stok <= min stock atau (reorder == 0 & stok <= 15)
            $isLow = false;
            $alertLevel = 'normal';

            if ($reorder > 0 && $avail <= $reorder) {
                $isLow = true;
                $alertLevel = $avail <= 0 ? 'critical' : ($avail <= $min ? 'low' : 'warning');
            } elseif ($min > 0 && $avail <= $min) {
                $isLow = true;
                $alertLevel = $avail <= 0 ? 'critical' : 'low';
            } elseif ($reorder == 0 && $min == 0 && $avail <= 20) {
                $isLow = true;
                $alertLevel = $avail <= 0 ? 'critical' : ($avail <= 10 ? 'low' : 'warning');
            }

            if ($isLow) {
                $targetQty = max($min * 2, $reorder * 2, 30);
                $suggestedQty = max(5, $targetQty - $avail);

                $alerts[] = [
                    'inventory_balance_id' => $b->id,
                    'warehouse_id' => $b->warehouse_id,
                    'warehouse_name' => $b->warehouse?->name ?? 'Gudang Toko Utama',
                    'product_variant_id' => $b->product_variant_id,
                    'product_name' => $b->variant?->product?->product_name
                        ?? $b->variant?->product?->name
                        ?? $b->variant?->variant_name
                        ?? ('Produk #' . $b->product_variant_id),
                    'variant_name' => $b->variant?->variant_name ?? '-',
                    'sku' => $b->variant?->sku ?? '-',
                    'unit_name' => $b->variant?->baseUnit?->unit_name ?? 'Pcs',
                    'available_qty' => $avail,
                    'on_hand_qty' => (float) $b->on_hand_qty,
                    'min_stock_qty' => $min,
                    'reorder_point_qty' => $reorder,
                    'suggested_reorder_qty' => $suggestedQty,
                    'alert_level' => $alertLevel,
                ];
            }
        }

        return $alerts;
    }

    /**
     * Konfigurasi Batas Stok Minimum & Reorder Point
     */
    public function updateReorderPoint(
        int $tenantId,
        int $warehouseId,
        int $productVariantId,
        float $minStock,
        float $reorderPoint,
        ?float $maxStock = null
    ): InventoryBalance {
        $balance = InventoryBalance::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId)
            ->first();

        if (!$balance) {
            $balance = InventoryBalance::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'warehouse_id' => $warehouseId,
                'product_variant_id' => $productVariantId,
                'on_hand_qty' => 0,
                'reserved_qty' => 0,
                'available_qty' => 0,
                'min_stock_qty' => $minStock,
                'reorder_point_qty' => $reorderPoint,
                'max_stock_qty' => $maxStock,
            ]);
        } else {
            $balance->update([
                'min_stock_qty' => $minStock,
                'reorder_point_qty' => $reorderPoint,
                'max_stock_qty' => $maxStock,
            ]);
        }

        return $balance;
    }
}
