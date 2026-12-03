<?php

namespace App\Modules\Procurement\Application\Services;

use App\Modules\Procurement\Domain\Models\PurchaseOrder;
use App\Modules\Procurement\Domain\Models\PurchaseOrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchaseOrderService
{
    /**
     * Buat dokumen Purchase Order baru
     */
    public function createPurchaseOrder(
        int $tenantId,
        int $branchId,
        int $supplierId,
        array $items, // [ ['product_variant_id' => int, 'unit_id' => int, 'ordered_qty' => float, 'unit_price' => float] ]
        ?string $expectedDeliveryDate = null,
        ?string $notes = null,
        ?int $userId = null
    ): PurchaseOrder {
        return DB::transaction(function () use (
            $tenantId,
            $branchId,
            $supplierId,
            $items,
            $expectedDeliveryDate,
            $notes,
            $userId
        ) {
            $poNumber = 'PO-' . date('Ymd') . '-' . strtoupper(Str::random(6));

            $subtotal = 0.0;
            foreach ($items as $item) {
                $qty = (float) $item['ordered_qty'];
                $price = (float) $item['unit_price'];
                $subtotal += ($qty * $price);
            }

            $purchaseOrder = PurchaseOrder::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'supplier_id' => $supplierId,
                'po_number' => $poNumber,
                'po_date' => now()->toDateString(),
                'expected_delivery_date' => $expectedDeliveryDate,
                'subtotal' => $subtotal,
                'discount_amount' => 0.0,
                'tax_amount' => 0.0,
                'total_amount' => $subtotal,
                'status' => 'approved', // Langsung approved siap diterima
                'notes' => $notes,
                'created_by_user_id' => $userId ?? 1,
                'approved_by_user_id' => $userId ?? 1,
                'approved_at' => now(),
            ]);

            foreach ($items as $item) {
                $qty = (float) $item['ordered_qty'];
                $price = (float) $item['unit_price'];
                $lineTotal = round($qty * $price, 4);

                PurchaseOrderItem::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'purchase_order_id' => $purchaseOrder->id,
                    'product_variant_id' => (int) $item['product_variant_id'],
                    'unit_id' => $item['unit_id'] ?? null,
                    'ordered_qty' => $qty,
                    'received_qty' => 0.0,
                    'billed_qty' => 0.0,
                    'unit_price' => $price,
                    'subtotal' => $lineTotal,
                    'total' => $lineTotal,
                ]);
            }

            return $purchaseOrder->load('items');
        });
    }
}
