<?php

namespace App\Modules\Catalog\Application\Services;

use Illuminate\Support\Facades\DB;

class BarcodeLookupService
{
    public function __construct(
        protected PricingEngineService $pricingEngine
    ) {}

    /**
     * Cari produk kasir berdasarkan barcode, SKU, atau local code cabang
     */
    public function findByBarcode(
        int $tenantId,
        string $code,
        ?int $branchId = null,
        ?int $customerId = null,
        ?int $warehouseId = null
    ): ?array {
        $code = trim($code);

        // 1. Cari berdasarkan tabel resmi product_barcodes
        $item = DB::table('product_barcodes')
            ->join('product_variants', 'product_barcodes.product_variant_id', '=', 'product_variants.id')
            ->join('products', 'product_variants.product_id', '=', 'products.id')
            ->join('units', 'product_barcodes.unit_id', '=', 'units.id')
            ->where('product_barcodes.tenant_id', $tenantId)
            ->where('product_barcodes.barcode', $code)
            ->where('products.is_active', true)
            ->where('product_variants.is_active', true)
            ->select(
                'products.id as product_id',
                'products.product_name',
                'products.product_code',
                'products.product_type',
                'product_variants.id as product_variant_id',
                'product_variants.base_unit_id',
                'product_variants.variant_name',
                'product_variants.sku',
                'product_barcodes.barcode',
                'units.id as unit_id',
                'units.unit_name',
                'units.unit_symbol'
            )
            ->first();

        // 2. Fallback ke SKU varian
        if (!$item) {
            $item = DB::table('product_variants')
                ->join('products', 'product_variants.product_id', '=', 'products.id')
                ->join('units', 'product_variants.base_unit_id', '=', 'units.id')
                ->where('product_variants.tenant_id', $tenantId)
                ->where('product_variants.sku', $code)
                ->where('products.is_active', true)
                ->where('product_variants.is_active', true)
                ->select(
                    'products.id as product_id',
                    'products.product_name',
                    'products.product_code',
                    'products.product_type',
                    'product_variants.id as product_variant_id',
                    'product_variants.base_unit_id',
                    'product_variants.variant_name',
                    'product_variants.sku',
                    DB::raw('NULL as barcode'),
                    'units.id as unit_id',
                    'units.unit_name',
                    'units.unit_symbol'
                )
                ->first();
        }

        // 3. Fallback ke kode lokal cabang (branch_product_codes)
        if (!$item && $branchId) {
            $item = DB::table('branch_product_codes')
                ->join('product_variants', 'branch_product_codes.product_variant_id', '=', 'product_variants.id')
                ->join('products', 'product_variants.product_id', '=', 'products.id')
                ->join('units', 'product_variants.base_unit_id', '=', 'units.id')
                ->where('branch_product_codes.tenant_id', $tenantId)
                ->where('branch_product_codes.branch_id', $branchId)
                ->where('branch_product_codes.local_code', $code)
                ->where('products.is_active', true)
                ->where('product_variants.is_active', true)
                ->select(
                    'products.id as product_id',
                    'products.product_name',
                    'products.product_code',
                    'products.product_type',
                    'product_variants.id as product_variant_id',
                    'product_variants.base_unit_id',
                    'product_variants.variant_name',
                    'product_variants.sku',
                    DB::raw('NULL as barcode'),
                    'units.id as unit_id',
                    'units.unit_name',
                    'units.unit_symbol'
                )
                ->first();
        }

        if (!$item) {
            return null;
        }

        // Evaluasi harga terkini menggunakan PricingEngine
        $priceInfo = $this->pricingEngine->resolvePrice(
            tenantId: $tenantId,
            productVariantId: $item->product_variant_id,
            quantity: 1.0,
            unitId: $item->unit_id,
            branchId: $branchId,
            customerId: $customerId
        );

        // Resolusi gudang aktif & stok tersedia
        $effectiveWarehouseId = $warehouseId;
        if (!$effectiveWarehouseId) {
            $whQuery = DB::table('branch_warehouse as bw')
                ->join('warehouses as w', 'w.id', '=', 'bw.warehouse_id')
                ->where('bw.tenant_id', $tenantId)
                ->where('bw.status', 'active')
                ->where('w.tenant_id', $tenantId)
                ->where('w.status', 'active')
                ->when($branchId, fn ($q) => $q->where('bw.branch_id', $branchId))
                ->orderByDesc('bw.is_default')
                ->orderBy('w.id');
            $effectiveWarehouseId = (int) ($whQuery->value('w.id') ?? 0);
        }

        $stockAvailable = $effectiveWarehouseId > 0
            ? (int) (DB::table('inventory_balances')
                ->where('tenant_id', $tenantId)
                ->where('warehouse_id', $effectiveWarehouseId)
                ->where('product_variant_id', $item->product_variant_id)
                ->value('available_qty') ?? 0)
            : 0;

        $baseUnitId = isset($item->base_unit_id) ? (int) $item->base_unit_id : (int) $item->unit_id;
        $matchedUnitId = (int) $item->unit_id;
        $baseUnitRow = DB::table('units')->where('id', $baseUnitId)->first(['unit_name', 'unit_symbol']);

        $basePriceInfo = $matchedUnitId === $baseUnitId
            ? $priceInfo
            : $this->pricingEngine->resolvePrice(
                tenantId: $tenantId,
                productVariantId: $item->product_variant_id,
                quantity: 1.0,
                unitId: $baseUnitId,
                branchId: $branchId,
                customerId: $customerId
            );

        $conversionFactor = 1.0;
        if ($matchedUnitId !== $baseUnitId) {
            $cf = DB::table('product_unit_conversions')
                ->where('tenant_id', $tenantId)
                ->where('product_variant_id', $item->product_variant_id)
                ->where('unit_id', $matchedUnitId)
                ->value('conversion_factor');
            if ($cf && (float) $cf > 0) {
                $conversionFactor = (float) $cf;
            }
        }

        $primaryBarcode = DB::table('product_barcodes')
            ->where('tenant_id', $tenantId)
            ->where('product_variant_id', $item->product_variant_id)
            ->where('is_primary', true)
            ->value('barcode');

        $hasMultiUnit = app(\App\Modules\SaaS\Application\Services\TenantEntitlementService::class)
            ->hasFeature($tenantId, 'catalog.multi_unit');
        $unitConversions = [];
        if ($hasMultiUnit) {
            $convRows = DB::table('product_unit_conversions as puc')
                ->join('units as cu', 'cu.id', '=', 'puc.unit_id')
                ->where('puc.tenant_id', $tenantId)
                ->where('puc.product_variant_id', $item->product_variant_id)
                ->select('puc.unit_id', 'puc.conversion_factor', 'cu.unit_name', 'cu.unit_symbol')
                ->orderBy('puc.conversion_factor')
                ->get();
            foreach ($convRows as $conv) {
                $convUnitId = (int) $conv->unit_id;
                $resolvedConv = $this->pricingEngine->resolvePrice(
                    tenantId: $tenantId,
                    productVariantId: (int) $item->product_variant_id,
                    quantity: 1.0,
                    unitId: $convUnitId,
                    branchId: $branchId,
                    customerId: $customerId
                );
                $convPrice = (float) ($resolvedConv['unit_price'] ?? 0);
                $isAvailable = !empty($resolvedConv['price_list_id']) && $convPrice > 0;
                $unitConversions[] = [
                    'unit_id' => $convUnitId,
                    'unit_name' => (string) $conv->unit_name,
                    'unit_symbol' => (string) $conv->unit_symbol,
                    'conversion_factor' => (float) $conv->conversion_factor,
                    'price' => $isAvailable ? (int) round($convPrice) : 0,
                    'is_available' => $isAvailable,
                ];
            }
        }

        return [
            'product_id' => $item->product_id,
            'product_name' => $item->product_name,
            'product_code' => $item->product_code,
            'product_type' => $item->product_type,
            'product_variant_id' => $item->product_variant_id,
            'variant_name' => $item->variant_name,
            'sku' => $item->sku,
            'barcode' => $item->barcode ?? $code,
            'primary_barcode' => $primaryBarcode ?? ($item->barcode ?? $code),
            'unit_id' => $matchedUnitId,
            'matched_unit_id' => $matchedUnitId,
            'conversion_factor' => $conversionFactor,
            'unit_name' => $item->unit_name,
            'unit_symbol' => $item->unit_symbol,
            'base_unit_id' => $baseUnitId,
            'base_unit_name' => (string) ($baseUnitRow->unit_name ?? $item->unit_name),
            'base_unit_symbol' => (string) ($baseUnitRow->unit_symbol ?? $item->unit_symbol),
            'base_unit_price' => !empty($basePriceInfo['price_list_id']) ? (float) $basePriceInfo['unit_price'] : 0.0,
            'stock_available' => $stockAvailable,
            'selling_price' => !empty($priceInfo['price_list_id']) ? (float) $priceInfo['unit_price'] : 0.0,
            'pricing_tier' => $priceInfo['evaluated_tier'],
            'price_list_name' => $priceInfo['price_list_name'],
            'unit_conversions' => $unitConversions,
        ];
    }
}
