<?php

namespace App\Modules\Catalog\Application\Services;

use App\Modules\Catalog\Domain\Models\ProductUnitConversion;
use App\Modules\Catalog\Domain\Models\ProductVariant;

class UnitConversionService
{
    /**
     * Konversi kuantitas dari suatu satuan ke Satuan Dasar (Base Unit)
     */
    public function convertToBaseUnit(int $tenantId, int $productVariantId, int $unitId, float $quantity): float
    {
        $variant = ProductVariant::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $productVariantId)
            ->first();

        if (!$variant) {
            return $quantity;
        }

        // Jika satuan yang digunakan sama dengan base_unit_id, faktor konversi = 1
        if ($variant->base_unit_id === $unitId) {
            return $quantity;
        }

        $conversion = ProductUnitConversion::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('product_variant_id', $productVariantId)
            ->where('unit_id', $unitId)
            ->first();

        if ($conversion) {
            return $quantity * (float) $conversion->conversion_factor;
        }

        return $quantity;
    }

    /**
     * Konversi kuantitas dari Satuan Dasar (Base Unit) ke satuan tertentu
     */
    public function convertFromBaseUnit(int $tenantId, int $productVariantId, int $targetUnitId, float $baseQuantity): float
    {
        $variant = ProductVariant::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $productVariantId)
            ->first();

        if (!$variant || $variant->base_unit_id === $targetUnitId) {
            return $baseQuantity;
        }

        $conversion = ProductUnitConversion::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('product_variant_id', $productVariantId)
            ->where('unit_id', $targetUnitId)
            ->first();

        if ($conversion && (float) $conversion->conversion_factor > 0) {
            return $baseQuantity / (float) $conversion->conversion_factor;
        }

        return $baseQuantity;
    }
}
