<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Modules\Catalog\Application\Services\BarcodeLookupService;
use App\Modules\Catalog\Application\Services\PricingEngineService;
use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Catalog\Domain\Models\ProductBarcode;
use App\Modules\Catalog\Domain\Models\ProductVariant;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ProductCatalogController
{
    public function __construct(
        protected BarcodeLookupService $barcodeLookup,
        protected PricingEngineService $pricingEngine
    ) {}

    /**
     * Pencarian cepat barcode kasir
     * GET /api/v2/catalog/barcode/{code}
     */
    public function lookupBarcode(Request $request, string $code): JsonResponse
    {
        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }
        $branchId = $request->query('branch_id')
            ? (int) $request->query('branch_id')
            : ($request->header('X-Branch-ID') ? (int) $request->header('X-Branch-ID') : null);
        $customerId = $request->query('customer_id') ? (int) $request->query('customer_id') : null;

        $product = $this->barcodeLookup->findByBarcode(
            tenantId: $tenantId,
            code: $code,
            branchId: $branchId,
            customerId: $customerId
        );

        if (!$product) {
            return ApiResponse::error(
                title: 'Produk Tidak Ditemukan',
                message: "Barcode atau SKU '{$code}' tidak terdaftar pada katalog aktif.",
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_PRODUCT_NOT_FOUND'
            );
        }

        return ApiResponse::success($product, 'Produk berhasil ditemukan.');
    }

    /**
     * Evaluasi harga jual 7-Tier
     * POST /api/v2/catalog/pricing/resolve
     */
    public function resolvePrice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_variant_id' => ['required', 'integer'],
            'quantity' => ['nullable', 'numeric', 'min:0.0001'],
            'unit_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'customer_group_id' => ['nullable', 'integer'],
            'sales_channel_id' => ['nullable', 'integer'],
        ]);

        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }
        $branchId = $request->query('branch_id')
            ? (int) $request->query('branch_id')
            : ($request->header('X-Branch-ID') ? (int) $request->header('X-Branch-ID') : null);

        $priceInfo = $this->pricingEngine->resolvePrice(
            tenantId: $tenantId,
            productVariantId: (int) $validated['product_variant_id'],
            quantity: (float) ($validated['quantity'] ?? 1.0),
            unitId: !empty($validated['unit_id']) ? (int) $validated['unit_id'] : null,
            branchId: $branchId,
            customerId: !empty($validated['customer_id']) ? (int) $validated['customer_id'] : null,
            customerGroupId: !empty($validated['customer_group_id']) ? (int) $validated['customer_group_id'] : null,
            salesChannelId: !empty($validated['sales_channel_id']) ? (int) $validated['sales_channel_id'] : null
        );

        return ApiResponse::success($priceInfo, 'Evaluasi harga jual berhasil.');
    }

    /**
     * Daftar katalog produk tenant
     * GET /api/v2/catalog/products
     */
    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }
        $search = $request->query('q');

        // Mode POS kasir: format ter-denormalisasi dengan stok dan harga real-time per cabang
        if ($request->query('mode') === 'pos' || $request->boolean('pos')) {
            $branchId = (int) ($request->query('branch_id') ?? $request->header('X-Branch-ID') ?? 1);
            $warehouseId = DB::table('warehouses')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('is_default', true)
                ->value('id') ?? DB::table('warehouses')
                ->where('tenant_id', $tenantId)
                ->orderByDesc('is_default')
                ->value('id') ?? 0;

            $branchPriceListId = DB::table('price_list_assignments')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->orderByDesc('priority')
                ->value('price_list_id');

            $assignedBranchPriceListIds = DB::table('price_list_assignments')
                ->where('tenant_id', $tenantId)
                ->whereNotNull('branch_id')
                ->pluck('price_list_id')
                ->toArray();

            $basePriceListId = DB::table('price_lists')
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->when(!empty($assignedBranchPriceListIds), fn ($q) => $q->whereNotIn('id', $assignedBranchPriceListIds))
                ->orderBy('id')
                ->value('id');

            $query = DB::table('product_variants as pv')
                ->join('products as p', 'pv.product_id', '=', 'p.id')
                ->leftJoin('product_categories as pc', 'p.product_category_id', '=', 'pc.id')
                ->leftJoin('units as u', 'pv.base_unit_id', '=', 'u.id')
                ->leftJoin('product_barcodes as pb', function ($join) {
                    $join->on('pb.product_variant_id', '=', 'pv.id')
                        ->where('pb.is_primary', true);
                })
                ->leftJoin('inventory_balances as ib', function ($join) use ($warehouseId) {
                    $join->on('ib.product_variant_id', '=', 'pv.id')
                        ->where('ib.warehouse_id', '=', $warehouseId);
                })
                ->leftJoin('price_list_items as pli_base', function ($join) use ($basePriceListId) {
                    $join->on('pli_base.product_variant_id', '=', 'pv.id')
                        ->where('pli_base.min_quantity', '<=', 1);
                    if ($basePriceListId) {
                        $join->where('pli_base.price_list_id', '=', $basePriceListId);
                    }
                });

            if ($branchPriceListId && (int) $branchPriceListId !== (int) $basePriceListId) {
                $query->leftJoin('price_list_items as pli_branch', function ($join) use ($branchPriceListId) {
                    $join->on('pli_branch.product_variant_id', '=', 'pv.id')
                        ->where('pli_branch.min_quantity', '<=', 1)
                        ->where('pli_branch.price_list_id', '=', $branchPriceListId);
                });
                $priceExpr = 'CAST(COALESCE(pli_branch.unit_price, pli_base.unit_price, 0) AS UNSIGNED) as price';
                $hasBranchExpr = 'CASE WHEN pli_branch.id IS NOT NULL THEN 1 ELSE 0 END as has_branch_price';
            } else {
                $priceExpr = 'CAST(COALESCE(pli_base.unit_price, 0) AS UNSIGNED) as price';
                $hasBranchExpr = '0 as has_branch_price';
            }

            $query->where('p.tenant_id', $tenantId)
                ->where('p.is_active', true)
                ->where('pv.is_active', true);

            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('p.product_name', 'like', "%{$search}%")
                        ->orWhere('pv.sku', 'like', "%{$search}%")
                        ->orWhere('pb.barcode', 'like', "%{$search}%");
                });
            }

            $items = $query->select(
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.product_name',
                'p.image_url',
                'pv.variant_name',
                'pv.sku',
                DB::raw('COALESCE(pb.barcode, pv.sku) as barcode'),
                DB::raw($priceExpr),
                DB::raw('CAST(COALESCE(pli_base.unit_price, 0) AS UNSIGNED) as base_price'),
                DB::raw($hasBranchExpr),
                DB::raw('CAST(COALESCE(ib.available_qty, 0) AS SIGNED) as stock_available'),
                DB::raw("COALESCE(pc.name, 'Umum') as category"),
                DB::raw("COALESCE(u.unit_symbol, 'PCS') as unit_symbol")
            )
            ->orderBy('p.product_name')
            ->get()
            ->unique('product_variant_id')
            ->values();

            return ApiResponse::success($items, 'Katalog POS kasir berhasil dimuat.');
        }

        $query = Product::withoutGlobalScopes()
            ->with(['category', 'brand', 'variants.baseUnit', 'variants.primaryBarcode'])
            ->where('tenant_id', $tenantId)
            ->where('is_active', true);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('product_name', 'like', "%{$search}%")
                    ->orWhere('product_code', 'like', "%{$search}%");
            });
        }

        $products = $query->paginate(20);

        return ApiResponse::success($products, 'Katalog produk berhasil diambil.');
    }

    /**
     * Tambah Master Produk + Varian Default + Barcode
     * POST /api/v2/catalog/products
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_name' => ['required', 'string', 'max:200'],
            'product_code' => ['nullable', 'string', 'max:50'],
            'product_category_id' => ['required', 'integer'],
            'brand_id' => ['nullable', 'integer'],
            'product_type' => ['required', 'in:goods,service,raw_material,package'],
            'base_unit_id' => ['required', 'integer'],
            'sku' => ['nullable', 'string', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }
        $user = $request->user();

        $productCode = $validated['product_code'] ?? ('PRD-' . strtoupper(Str::random(6)));
        $sku = $validated['sku'] ?? ('SKU-' . strtoupper(Str::random(8)));

        // Pastikan category_id & unit_id milik tenant aktif (bukan fallback ID toko lain)
        $categoryId = (int) $validated['product_category_id'];
        $catExists = DB::table('product_categories')
            ->where('tenant_id', $tenantId)
            ->where('id', $categoryId)
            ->exists();
        if (!$catExists) {
            $firstCat = DB::table('product_categories')->where('tenant_id', $tenantId)->orderBy('id')->value('id');
            if ($firstCat) {
                $categoryId = (int) $firstCat;
            } else {
                $categoryId = DB::table('product_categories')->insertGetId([
                    'tenant_id' => $tenantId,
                    'slug' => 'umum',
                    'name' => 'Umum',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $unitId = (int) $validated['base_unit_id'];
        $unitExists = DB::table('units')
            ->where('tenant_id', $tenantId)
            ->where('id', $unitId)
            ->exists();
        if (!$unitExists) {
            $firstUnit = DB::table('units')->where('tenant_id', $tenantId)->orderBy('id')->value('id');
            if ($firstUnit) {
                $unitId = (int) $firstUnit;
            } else {
                $unitId = DB::table('units')->insertGetId([
                    'tenant_id' => $tenantId,
                    'unit_symbol' => 'PCS',
                    'unit_name' => 'Pieces',
                    'unit_category' => 'quantity',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        DB::beginTransaction();
        try {
            $product = Product::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'product_category_id' => $categoryId,
                'brand_id' => $validated['brand_id'] ?? null,
                'product_code' => $productCode,
                'product_name' => $validated['product_name'],
                'slug' => Str::slug($validated['product_name']) . '-' . strtolower(Str::random(4)),
                'product_type' => $validated['product_type'],
                'has_variants' => false,
                'is_active' => true,
                'created_by' => $user?->id,
            ]);

            $variant = ProductVariant::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'product_id' => $product->id,
                'variant_name' => 'Default',
                'sku' => $sku,
                'base_unit_id' => $unitId,
                'cost_method' => 'moving_average',
                'is_default' => true,
                'is_active' => true,
            ]);

            if (!empty($validated['barcode'])) {
                ProductBarcode::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'product_variant_id' => $variant->id,
                    'unit_id' => $unitId,
                    'barcode' => $validated['barcode'],
                    'barcode_type' => 'EAN13',
                    'is_primary' => true,
                ]);
            }

            // Daftarkan harga jual ke default price list jika ada
            $priceList = DB::table('price_lists')
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->first();

            if ($priceList) {
                DB::table('price_list_items')->insert([
                    'tenant_id' => $tenantId,
                    'price_list_id' => $priceList->id,
                    'product_variant_id' => $variant->id,
                    'unit_id' => $unitId,
                    'min_quantity' => 1,
                    'unit_price' => $validated['selling_price'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($request->hasFile('image')) {
                $path = $request->file('image')->store("tenants/{$tenantId}/products", 'public');
                DB::table('product_media')->insert([
                    'tenant_id' => $tenantId,
                    'product_id' => $product->id,
                    'product_variant_id' => $variant->id,
                    'file_path' => $path,
                    'media_type' => 'image',
                    'is_primary' => true,
                    'sort_order' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $product->update([
                    'image_url' => "/api/v2/catalog/products/{$product->id}/image?v=" . time(),
                ]);
            }

            DB::commit();

            TenantAuditLogger::logInternal(
                $request,
                $tenantId,
                'catalog',
                'PRODUCT_CREATED',
                "Menambahkan produk baru \"{$product->product_name}\" (SKU: {$variant->sku}, Harga Jual Rp " . number_format((float) $validated['selling_price'], 0, ',', '.') . ").",
                'normal',
                'Product',
                (int) $product->id,
                [],
                [
                    'product_name' => $product->product_name,
                    'sku' => $variant->sku,
                    'selling_price' => (float) $validated['selling_price'],
                ]
            );

            return ApiResponse::success([
                'product' => $product,
                'variant' => $variant,
                'selling_price' => $validated['selling_price'],
            ], 'Master produk berhasil disimpan.', Response::HTTP_CREATED);
        } catch (\Throwable $e) {
            DB::rollBack();
            return ApiResponse::error(
                title: 'Gagal Menyimpan Produk',
                message: $e->getMessage(),
                statusCode: Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * Unggah atau ganti gambar utama produk
     * POST /api/v2/catalog/products/{id}/image
     */
    public function uploadImage(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }

        $product = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$product) {
            return ApiResponse::error(
                title: 'Produk Tidak Ditemukan',
                message: 'Produk tidak ditemukan pada toko ini.',
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_PRODUCT_NOT_FOUND'
            );
        }

        $oldMedia = DB::table('product_media')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $product->id)
            ->where('media_type', 'image')
            ->get();

        foreach ($oldMedia as $media) {
            if ($media->file_path && Storage::disk('public')->exists($media->file_path)) {
                Storage::disk('public')->delete($media->file_path);
            }
        }

        DB::table('product_media')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $product->id)
            ->where('media_type', 'image')
            ->delete();

        $path = $request->file('image')->store("tenants/{$tenantId}/products", 'public');

        $defaultVariantId = DB::table('product_variants')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $product->id)
            ->orderByDesc('is_default')
            ->value('id');

        DB::table('product_media')->insert([
            'tenant_id' => $tenantId,
            'product_id' => $product->id,
            'product_variant_id' => $defaultVariantId,
            'file_path' => $path,
            'media_type' => 'image',
            'is_primary' => true,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $imageUrl = "/api/v2/catalog/products/{$product->id}/image?v=" . time();
        $product->update(['image_url' => $imageUrl]);

        return ApiResponse::success([
            'product_id' => $product->id,
            'image_url' => $imageUrl,
        ], 'Gambar produk berhasil diunggah.');
    }

    /**
     * Tampilkan gambar produk publik
     * GET /api/v2/catalog/products/{id}/image
     */
    public function showImage(int $id): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $media = DB::table('product_media')
            ->where('product_id', $id)
            ->where('media_type', 'image')
            ->orderByDesc('is_primary')
            ->orderByDesc('id')
            ->first();

        if (!$media || empty($media->file_path) || !Storage::disk('public')->exists($media->file_path)) {
            abort(404, 'Gambar produk tidak ditemukan.');
        }

        return response()->file(Storage::disk('public')->path($media->file_path), [
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * Atur atau Hapus Harga Khusus Cabang untuk Produk Varian
     * POST /api/v2/catalog/branch-prices
     */
    public function saveBranchPrice(Request $request): JsonResponse
    {
        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'product_variant_id' => ['required', 'integer', 'min:1'],
            'branch_price' => ['nullable', 'numeric', 'min:0'],
        ]);

        $branchId = (int) $validated['branch_id'];
        $variantId = (int) $validated['product_variant_id'];
        $branchPrice = $validated['branch_price'];

        $variant = ProductVariant::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $variantId)
            ->firstOrFail();

        $branch = DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->where('id', $branchId)
            ->first();

        $code = "BRANCH-{$branchId}";
        $priceListId = DB::table('price_lists')
            ->where('tenant_id', $tenantId)
            ->where('code', $code)
            ->value('id');

        if (!$priceListId) {
            $priceListId = DB::table('price_lists')->insertGetId([
                'tenant_id' => $tenantId,
                'name' => 'Harga Khusus ' . ($branch->name ?? "Cabang #{$branchId}"),
                'code' => $code,
                'currency' => 'IDR',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $assignmentExists = DB::table('price_list_assignments')
            ->where('tenant_id', $tenantId)
            ->where('price_list_id', $priceListId)
            ->where('branch_id', $branchId)
            ->exists();

        if (!$assignmentExists) {
            DB::table('price_list_assignments')->insert([
                'tenant_id' => $tenantId,
                'price_list_id' => $priceListId,
                'branch_id' => $branchId,
                'priority' => 10,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $oldPrice = DB::table('price_list_items')
            ->where('tenant_id', $tenantId)
            ->where('price_list_id', $priceListId)
            ->where('product_variant_id', $variantId)
            ->value('unit_price');

        if ($branchPrice === null) {
            DB::table('price_list_items')
                ->where('tenant_id', $tenantId)
                ->where('price_list_id', $priceListId)
                ->where('product_variant_id', $variantId)
                ->delete();

            TenantAuditLogger::logInternal(
                $request,
                $tenantId,
                'catalog',
                'BRANCH_PRICE_UPDATED',
                "Menghapus harga khusus cabang \"" . ($branch->name ?? "#{$branchId}") . "\" untuk SKU {$variant->sku} (kembali ke harga pusat).",
                'critical',
                'ProductVariant',
                $variantId,
                ['branch_price' => $oldPrice !== null ? (float) $oldPrice : null],
                ['branch_price' => null],
                $branchId
            );

            return ApiResponse::success([
                'branch_id' => $branchId,
                'product_variant_id' => $variantId,
                'branch_price' => null,
            ], 'Harga khusus cabang dihapus (kembali ke harga pusat).');
        }

        DB::table('price_list_items')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'price_list_id' => $priceListId,
                'product_variant_id' => $variantId,
                'unit_id' => $variant->base_unit_id,
            ],
            [
                'min_quantity' => 1,
                'unit_price' => (float) $branchPrice,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        TenantAuditLogger::logInternal(
            $request,
            $tenantId,
            'catalog',
            'BRANCH_PRICE_UPDATED',
            "Mengubah harga khusus cabang \"" . ($branch->name ?? "#{$branchId}") . "\" untuk SKU {$variant->sku} menjadi Rp " . number_format((float) $branchPrice, 0, ',', '.') . ".",
            'critical',
            'ProductVariant',
            $variantId,
            ['branch_price' => $oldPrice !== null ? (float) $oldPrice : null],
            ['branch_price' => (float) $branchPrice],
            $branchId
        );

        return ApiResponse::success([
            'branch_id' => $branchId,
            'product_variant_id' => $variantId,
            'branch_price' => (float) $branchPrice,
        ], 'Harga khusus cabang berhasil disimpan.');
    }
}
