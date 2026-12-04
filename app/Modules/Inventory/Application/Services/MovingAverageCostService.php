<?php

namespace App\Modules\Inventory\Application\Services;

use App\Modules\Inventory\Domain\Models\InventoryCostBalance;
use Illuminate\Support\Facades\DB;

class MovingAverageCostService
{
    /**
     * Rekalkulasi HPP Bergerak (Moving Average Cost) saat barang masuk
     *
     * @param int $tenantId
     * @param int $warehouseId
     * @param int $productVariantId
     * @param float $incomingQty
     * @param float $incomingUnitPrice (termasuk porsi landed cost jika ada)
     * @return array{
     *   previous_cost: float,
     *   new_cost: float,
     *   new_total_qty: float,
     *   new_total_value: float
     * }
     */
    public function recalculateOnInbound(
        int $tenantId,
        int $warehouseId,
        int $productVariantId,
        float $incomingQty,
        float $incomingUnitPrice
    ): array {
        if ($incomingQty <= 0) {
            $current = InventoryCostBalance::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $productVariantId)
                ->first();

            return [
                'previous_cost' => $current ? (float) $current->moving_average_cost : 0.0,
                'new_cost' => $current ? (float) $current->moving_average_cost : 0.0,
                'new_total_qty' => $current ? (float) $current->total_quantity : 0.0,
                'new_total_value' => $current ? (float) $current->total_value : 0.0,
            ];
        }

        $costBalance = InventoryCostBalance::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId)
            ->lockForUpdate()
            ->first();

        $currentQty = $costBalance ? (float) $costBalance->total_quantity : 0.0;
        $currentCost = $costBalance ? (float) $costBalance->moving_average_cost : 0.0;
        $currentTotalValue = $costBalance ? (float) $costBalance->total_value : 0.0;

        // Rumus Moving Average Cost resmi:
        // Jika saldo awal negatif (akibat penjualan saat stok minus), penerimaan menutup defisit lebih dulu
        if ($currentQty < 0) {
            $newTotalQty = $currentQty + $incomingQty;
            if ($newTotalQty <= 0) {
                $newCost = $currentCost > 0 ? $currentCost : $incomingUnitPrice;
            } else {
                $newCost = $incomingUnitPrice;
            }
            $newTotalValue = round($newTotalQty * $newCost, 4);
        } elseif ($currentQty == 0.0) {
            $newCost = $incomingUnitPrice;
            $newTotalQty = $incomingQty;
            $newTotalValue = round($newTotalQty * $newCost, 4);
        } else {
            $newTotalQty = $currentQty + $incomingQty;
            $incomingTotalValue = $incomingQty * $incomingUnitPrice;
            $newTotalValue = $currentTotalValue + $incomingTotalValue;
            $newCost = round($newTotalValue / $newTotalQty, 4);
        }

        if (!$costBalance) {
            InventoryCostBalance::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'warehouse_id' => $warehouseId,
                'product_variant_id' => $productVariantId,
                'total_quantity' => $newTotalQty,
                'total_value' => $newTotalValue,
                'moving_average_cost' => $newCost,
                'last_calculated_at' => now(),
            ]);
        } else {
            $costBalance->update([
                'total_quantity' => $newTotalQty,
                'total_value' => $newTotalValue,
                'moving_average_cost' => $newCost,
                'last_calculated_at' => now(),
            ]);
        }

        return [
            'previous_cost' => $currentCost,
            'new_cost' => $newCost,
            'new_total_qty' => $newTotalQty,
            'new_total_value' => $newTotalValue,
        ];
    }

    /**
     * Kurangi valuasi persediaan saat barang keluar (HPP tidak berubah, hanya kuantitas dan total value).
     * Bila saldo biaya belum tersedia (misal penjualan saat stok 0/minus), buat saldo biaya negatif
     * menggunakan HPP referensi terakhir milik tenant agar HPP dan valuasi stok minus tetap konsisten.
     */
    public function reduceOnOutbound(
        int $tenantId,
        int $warehouseId,
        int $productVariantId,
        float $outboundQty
    ): float {
        $costBalance = InventoryCostBalance::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId)
            ->lockForUpdate()
            ->first();

        if (!$costBalance) {
            $fallbackCost = $this->resolveFallbackUnitCost($tenantId, $productVariantId);
            $newQty = -$outboundQty;
            $newTotalValue = round($newQty * $fallbackCost, 4);

            InventoryCostBalance::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'warehouse_id' => $warehouseId,
                'product_variant_id' => $productVariantId,
                'total_quantity' => $newQty,
                'total_value' => $newTotalValue,
                'moving_average_cost' => $fallbackCost,
                'last_calculated_at' => now(),
            ]);

            return $fallbackCost;
        }

        $currentCost = (float) $costBalance->moving_average_cost;
        if ($currentCost <= 0.0 && (float) $costBalance->total_quantity <= 0.0) {
            $fallbackCost = $this->resolveFallbackUnitCost($tenantId, $productVariantId);
            if ($fallbackCost > 0.0) {
                $currentCost = $fallbackCost;
            }
        }

        $newQty = (float) $costBalance->total_quantity - $outboundQty;
        $newTotalValue = round($newQty * $currentCost, 4);

        $costBalance->update([
            'total_quantity' => $newQty,
            'total_value' => $newTotalValue,
            'moving_average_cost' => $currentCost,
            'last_calculated_at' => now(),
        ]);

        return $currentCost;
    }

    /**
     * Resolusi HPP referensi berbasis riwayat biaya resmi milik tenant (bukan harga jual):
     * 1. Saldo biaya varian yang sama pada gudang lain di tenant yang sama.
     * 2. Transaksi persediaan terakhir dengan unit_cost > 0.
     * 3. Cost layer terakhir dengan unit_cost > 0.
     */
    protected function resolveFallbackUnitCost(int $tenantId, int $productVariantId): float
    {
        $otherWarehouseCost = InventoryCostBalance::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('product_variant_id', $productVariantId)
            ->where('moving_average_cost', '>', 0)
            ->orderByDesc('last_calculated_at')
            ->value('moving_average_cost');

        if ($otherWarehouseCost !== null && (float) $otherWarehouseCost > 0) {
            return round((float) $otherWarehouseCost, 4);
        }

        $lastTxCost = DB::table('inventory_transactions')
            ->where('tenant_id', $tenantId)
            ->where('product_variant_id', $productVariantId)
            ->where('unit_cost', '>', 0)
            ->orderByDesc('id')
            ->value('unit_cost');

        if ($lastTxCost !== null && (float) $lastTxCost > 0) {
            return round((float) $lastTxCost, 4);
        }

        $lastLayerCost = DB::table('inventory_cost_layers')
            ->where('tenant_id', $tenantId)
            ->where('product_variant_id', $productVariantId)
            ->where('unit_cost', '>', 0)
            ->orderByDesc('id')
            ->value('unit_cost');

        return ($lastLayerCost !== null && (float) $lastLayerCost > 0)
            ? round((float) $lastLayerCost, 4)
            : 0.0;
    }
}
