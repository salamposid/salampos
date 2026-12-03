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
        ?int $customerId = null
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

        return [
            'product_id' => $item->product_id,
            'product_name' => $item->product_name,
            'product_code' => $item->product_code,
            'product_type' => $item->product_type,
            'product_variant_id' => $item->product_variant_id,
            'variant_name' => $item->variant_name,
            'sku' => $item->sku,
            'barcode' => $item->barcode ?? $code,
            'unit_id' => $item->unit_id,
            'unit_name' => $item->unit_name,
            'unit_symbol' => $item->unit_symbol,
            'selling_price' => $priceInfo['unit_price'],
            'pricing_tier' => $priceInfo['evaluated_tier'],
            'price_list_name' => $priceInfo['price_list_name'],
        ];
    }
}
