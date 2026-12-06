<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Models\User;
use App\Modules\Catalog\Application\Services\BarcodeLookupService;
use App\Modules\Catalog\Application\Services\PricingEngineService;
use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Catalog\Domain\Models\ProductBarcode;
use App\Modules\Catalog\Domain\Models\ProductVariant;
use App\Modules\Inventory\Application\Services\InventoryService;
use App\Modules\Inventory\Application\Services\MovingAverageCostService;
use App\Modules\Inventory\Domain\Models\InventoryBalance;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use App\Modules\SaaS\Application\Services\TenantEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ProductCatalogController
{
    public function __construct(
        protected BarcodeLookupService $barcodeLookup,
        protected PricingEngineService $pricingEngine,
        protected InventoryService $inventoryService,
        protected MovingAverageCostService $macService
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
            $requestedBranch = $request->query('branch_id') ?? $request->header('X-Branch-ID');
            $requestedBranchId = ($requestedBranch !== null && $requestedBranch !== '' && ctype_digit((string) $requestedBranch))
                ? (int) $requestedBranch
                : null;

            [$branch, $warehouse] = $this->resolveTenantBranchAndWarehouse(
                request: $request,
                tenantId: $tenantId,
                branchIdInput: $requestedBranchId,
                warehouseIdInput: null,
                requireWarehouse: false,
                strictExplicitScope: false
            );
            $branchId = (int) ($branch?->id ?? 0);
            $warehouseId = (int) ($warehouse?->id ?? 0);

            $branchPriceListId = $branchId > 0
                ? DB::table('price_list_assignments')
                    ->where('tenant_id', $tenantId)
                    ->where('branch_id', $branchId)
                    ->orderByDesc('priority')
                    ->value('price_list_id')
                : null;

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
                ->leftJoin('inventory_cost_balances as icb', function ($join) use ($warehouseId) {
                    $join->on('icb.product_variant_id', '=', 'pv.id')
                        ->where('icb.warehouse_id', '=', $warehouseId);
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
                DB::raw('CASE WHEN icb.last_calculated_at IS NOT NULL OR icb.moving_average_cost > 0 THEN ROUND(icb.moving_average_cost, 2) ELSE NULL END as cost_price'),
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
     * Pilihan kategori, satuan, cabang, dan gudang aktif milik tenant untuk formulir produk.
     * GET /api/v2/catalog/form-options
     */
    public function formOptions(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }
        if ($user instanceof User && !$user->canAccessTenant($tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke tenant ini.');
        }

        $this->ensureTenantDefaultCategory($tenantId);
        $this->ensureTenantDefaultUnit($tenantId);

        $categories = DB::table('product_categories')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'slug']);

        $units = DB::table('units')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'unit_symbol', 'unit_name', 'unit_category']);

        $branches = DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->orderByDesc('is_main_branch')
            ->orderBy('id')
            ->get(['id', 'branch_code', 'name', 'is_main_branch'])
            ->filter(fn ($b) => !$user instanceof User || $user->canAccessBranch((int) $b->id, $tenantId))
            ->values();

        $allowedWarehouseIds = $user instanceof User ? $user->accessibleWarehouseIds($tenantId) : null;
        if ($allowedWarehouseIds !== null && empty($allowedWarehouseIds)) {
            $warehouses = collect();
        } else {
            $warehouses = DB::table('warehouses')
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->when($allowedWarehouseIds !== null, fn ($q) => $q->whereIn('id', $allowedWarehouseIds))
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->get(['id', 'branch_id', 'warehouse_code', 'name', 'is_default'])
                ->values();
        }

        return ApiResponse::success([
            'categories' => $categories,
            'units' => $units,
            'branches' => $branches,
            'warehouses' => $warehouses,
        ], 'Opsi formulir katalog berhasil dimuat.');
    }

    /**
     * Tambah Master Produk + Varian Default + Barcode (+ Harga Modal & Stok Awal opsional secara atomik)
     * POST /api/v2/catalog/products
     */
    public function store(Request $request, TenantEntitlementService $entitlementService): JsonResponse
    {
        $validated = $request->validate([
            'product_name' => ['required', 'string', 'max:200'],
            'product_code' => ['nullable', 'string', 'max:50'],
            'product_category_id' => ['nullable', 'integer'],
            'brand_id' => ['nullable', 'integer'],
            'product_type' => ['nullable', 'in:goods,service,raw_material,package'],
            'base_unit_id' => ['nullable', 'integer'],
            'sku' => ['nullable', 'string', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'initial_stock' => ['nullable', 'numeric', 'min:0'],
            'min_stock_qty' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:1000'],
            'branch_id' => ['nullable', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }
        if ($user instanceof User && !$user->canAccessTenant($tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke tenant ini.');
        }

        if ($quotaErr = $entitlementService->checkQuota($tenantId, 'products')) {
            return ApiResponse::error(
                title: $quotaErr['title'],
                message: $quotaErr['message'],
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: $quotaErr['code']
            );
        }

        $initialStock = isset($validated['initial_stock']) && $validated['initial_stock'] !== ''
            ? (float) $validated['initial_stock']
            : 0.0;

        $branchIdInput = !empty($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        $warehouseIdInput = !empty($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;

        [$branch, $warehouse] = $this->resolveTenantBranchAndWarehouse(
            request: $request,
            tenantId: $tenantId,
            branchIdInput: $branchIdInput,
            warehouseIdInput: $warehouseIdInput,
            requireWarehouse: $initialStock > 0,
            strictExplicitScope: true
        );

        $productCode = !empty($validated['product_code']) ? trim((string) $validated['product_code']) : ('PRD-' . strtoupper(Str::random(6)));
        $sku = !empty($validated['sku']) ? trim((string) $validated['sku']) : ('SKU-' . strtoupper(Str::random(8)));
        $productType = !empty($validated['product_type']) ? (string) $validated['product_type'] : 'goods';

        $rawCost = $request->input('cost_price');
        $costPrice = ($rawCost !== null && $rawCost !== '' && (float) $rawCost > 0)
            ? (float) $rawCost
            : null;
        $minStockQty = (isset($validated['min_stock_qty']) && $validated['min_stock_qty'] !== '' && $validated['min_stock_qty'] !== null)
            ? (float) $validated['min_stock_qty']
            : null;

        // Pastikan category_id & unit_id valid milik tenant aktif (atau fallback ke default tenant)
        $requestedCatId = !empty($validated['product_category_id']) ? (int) $validated['product_category_id'] : 0;
        $catExists = $requestedCatId > 0 && DB::table('product_categories')
            ->where('tenant_id', $tenantId)
            ->where('id', $requestedCatId)
            ->exists();
        $categoryId = $catExists ? $requestedCatId : $this->ensureTenantDefaultCategory($tenantId);

        $requestedUnitId = !empty($validated['base_unit_id']) ? (int) $validated['base_unit_id'] : 0;
        $unitExists = $requestedUnitId > 0 && DB::table('units')
            ->where('tenant_id', $tenantId)
            ->where('id', $requestedUnitId)
            ->exists();
        $unitId = $unitExists ? $requestedUnitId : $this->ensureTenantDefaultUnit($tenantId);

        $storedImagePath = null;
        try {
            $result = DB::transaction(function () use (
                $request,
                $validated,
                $tenantId,
                $user,
                $categoryId,
                $unitId,
                $productCode,
                $productType,
                $sku,
                $initialStock,
                $costPrice,
                $minStockQty,
                $warehouse,
                &$storedImagePath
            ) {
                $product = Product::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'product_category_id' => $categoryId,
                    'brand_id' => $validated['brand_id'] ?? null,
                    'product_code' => $productCode,
                    'product_name' => trim((string) $validated['product_name']),
                    'slug' => Str::slug((string) $validated['product_name']) . '-' . strtolower(Str::random(4)),
                    'product_type' => $productType,
                    'description' => !empty($validated['description']) ? trim((string) $validated['description']) : null,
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
                        'barcode' => trim((string) $validated['barcode']),
                        'barcode_type' => 'EAN13',
                        'is_primary' => true,
                    ]);
                }

                // Daftarkan harga jual ke default price list tenant (buat jika belum ada)
                $priceListId = DB::table('price_lists')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->value('id');

                if (!$priceListId) {
                    $priceListId = DB::table('price_lists')->insertGetId([
                        'tenant_id' => $tenantId,
                        'code' => 'PL-RETAIL',
                        'name' => 'Harga Retail Toko',
                        'currency' => 'IDR',
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                DB::table('price_list_items')->insert([
                    'tenant_id' => $tenantId,
                    'price_list_id' => $priceListId,
                    'product_variant_id' => $variant->id,
                    'unit_id' => $unitId,
                    'min_quantity' => 1,
                    'unit_price' => $validated['selling_price'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($request->hasFile('image')) {
                    $metering = app(\App\Modules\SaaS\Application\Services\CapacityMeteringService::class);
                    $maxStorageGb = (float) app(\App\Modules\SaaS\Application\Services\TenantEntitlementService::class)
                        ->getQuota($tenantId, 'max_storage_gb');
                    $imgSize = (int) ($request->file('image')->getSize() ?? 0);
                    if ($storageErr = $metering->checkStorageQuota($tenantId, $imgSize, $maxStorageGb)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'image' => [$storageErr['message']],
                        ]);
                    }

                    $storedImagePath = $request->file('image')->store("tenants/{$tenantId}/products", 'public');
                    $metering->recordStorageDelta($tenantId, $imgSize);
                    DB::table('product_media')->insert([
                        'tenant_id' => $tenantId,
                        'product_id' => $product->id,
                        'product_variant_id' => $variant->id,
                        'file_path' => $storedImagePath,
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

                $stockMovement = null;
                if ($initialStock > 0 && $warehouse) {
                    $stockMovement = $this->inventoryService->recordStockIn(
                        tenantId: $tenantId,
                        warehouseId: (int) $warehouse->id,
                        productVariantId: (int) $variant->id,
                        quantity: $initialStock,
                        unitCost: $costPrice,
                        transactionType: 'opening_stock',
                        referenceType: 'products',
                        referenceId: (int) $product->id,
                        userId: $user?->id,
                        notes: 'Stok awal pendaftaran barang'
                    );
                } elseif ($costPrice !== null && $warehouse) {
                    $this->macService->seedInitialUnitCost(
                        tenantId: $tenantId,
                        warehouseId: (int) $warehouse->id,
                        productVariantId: (int) $variant->id,
                        initialUnitCost: $costPrice
                    );
                }

                if ($minStockQty !== null && $warehouse) {
                    $balance = InventoryBalance::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->where('warehouse_id', (int) $warehouse->id)
                        ->where('product_variant_id', (int) $variant->id)
                        ->first();

                    if ($balance) {
                        $balance->update([
                            'min_stock_qty' => $minStockQty,
                            'reorder_point_qty' => $minStockQty,
                        ]);
                    } else {
                        InventoryBalance::withoutGlobalScopes()->create([
                            'tenant_id' => $tenantId,
                            'warehouse_id' => (int) $warehouse->id,
                            'product_variant_id' => (int) $variant->id,
                            'on_hand_qty' => 0,
                            'reserved_qty' => 0,
                            'available_qty' => 0,
                            'min_stock_qty' => $minStockQty,
                            'reorder_point_qty' => $minStockQty,
                        ]);
                    }
                }

                return [
                    'product' => $product,
                    'variant' => $variant,
                    'selling_price' => (float) $validated['selling_price'],
                    'cost_price' => $costPrice,
                    'initial_stock' => $initialStock,
                    'stock_movement' => $stockMovement,
                ];
            });

            TenantAuditLogger::logInternal(
                $request,
                $tenantId,
                'catalog',
                'PRODUCT_CREATED',
                "Menambahkan produk baru \"{$result['product']->product_name}\" (SKU: {$result['variant']->sku}, Harga Jual Rp " . number_format((float) $validated['selling_price'], 0, ',', '.') . ($initialStock > 0 ? ", Stok Awal {$initialStock}" : '') . ").",
                'normal',
                'Product',
                (int) $result['product']->id,
                [],
                [
                    'product_name' => $result['product']->product_name,
                    'sku' => $result['variant']->sku,
                    'selling_price' => (float) $validated['selling_price'],
                    'cost_price' => $costPrice,
                    'initial_stock' => $initialStock,
                ]
            );

            return ApiResponse::success($result, 'Master produk berhasil disimpan.', Response::HTTP_CREATED);
        } catch (HttpExceptionInterface|ValidationException $e) {
            if ($storedImagePath && Storage::disk('public')->exists($storedImagePath)) {
                Storage::disk('public')->delete($storedImagePath);
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($storedImagePath && Storage::disk('public')->exists($storedImagePath)) {
                Storage::disk('public')->delete($storedImagePath);
            }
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

        $metering = app(\App\Modules\SaaS\Application\Services\CapacityMeteringService::class);
        $maxStorageGb = (float) app(\App\Modules\SaaS\Application\Services\TenantEntitlementService::class)
            ->getQuota($tenantId, 'max_storage_gb');
        $incomingSize = (int) ($request->file('image')->getSize() ?? 0);
        if ($storageErr = $metering->checkStorageQuota($tenantId, $incomingSize, $maxStorageGb)) {
            return ApiResponse::error(
                title: $storageErr['title'],
                message: $storageErr['message'],
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: $storageErr['code']
            );
        }

        $oldMedia = DB::table('product_media')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $product->id)
            ->where('media_type', 'image')
            ->get();

        // 1. Simpan file baru terlebih dahulu sebelum mengubah DB atau menghapus file lama
        $path = $request->file('image')->store("tenants/{$tenantId}/products", 'public');

        $defaultVariantId = DB::table('product_variants')
            ->where('tenant_id', $tenantId)
            ->where('product_id', $product->id)
            ->orderByDesc('is_default')
            ->value('id');

        // 2. Perbarui referensi DB & tambahkan counter storage baru dalam transaksi
        try {
            DB::transaction(function () use ($tenantId, $product, $defaultVariantId, $path, $metering, $incomingSize) {
                DB::table('product_media')
                    ->where('tenant_id', $tenantId)
                    ->where('product_id', $product->id)
                    ->where('media_type', 'image')
                    ->delete();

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

                $product->update([
                    'image_url' => "/api/v2/catalog/products/{$product->id}/image?v=" . time(),
                ]);

                if ($incomingSize > 0) {
                    $metering->recordStorageDelta($tenantId, $incomingSize);
                }
            });
        } catch (\Throwable $e) {
            // 3. Jika transaksi DB gagal, hapus file baru sebagai kompensasi agar tidak menjadi orphan
            if ($path && Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
            }
            throw $e;
        }

        // 4 & 5. Setelah commit berhasil, hapus file lama; kurangi counter hanya jika penghapusan berhasil
        $deletedBytes = 0;
        foreach ($oldMedia as $media) {
            if ($media->file_path && Storage::disk('public')->exists($media->file_path)) {
                $size = (int) Storage::disk('public')->size($media->file_path);
                if (Storage::disk('public')->delete($media->file_path)) {
                    $deletedBytes += $size;
                }
            }
        }
        if ($deletedBytes > 0) {
            $metering->recordStorageDelta($tenantId, -$deletedBytes);
        }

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

    private function ensureTenantDefaultCategory(int $tenantId): int
    {
        $firstCat = DB::table('product_categories')
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->value('id');

        if ($firstCat) {
            return (int) $firstCat;
        }

        return (int) DB::table('product_categories')->insertGetId([
            'tenant_id' => $tenantId,
            'slug' => 'umum',
            'name' => 'Umum',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function ensureTenantDefaultUnit(int $tenantId): int
    {
        $firstUnit = DB::table('units')
            ->where('tenant_id', $tenantId)
            ->orderBy('id')
            ->value('id');

        if ($firstUnit) {
            return (int) $firstUnit;
        }

        return (int) DB::table('units')->insertGetId([
            'tenant_id' => $tenantId,
            'unit_symbol' => 'PCS',
            'unit_name' => 'Pieces',
            'unit_category' => 'quantity',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function resolveTenantBranchAndWarehouse(
        Request $request,
        int $tenantId,
        ?int $branchIdInput = null,
        ?int $warehouseIdInput = null,
        bool $requireWarehouse = false,
        bool $strictExplicitScope = true
    ): array {
        $user = $request->user();
        $branch = null;
        $warehouse = null;

        if ($warehouseIdInput !== null && $warehouseIdInput > 0) {
            $warehouse = DB::table('warehouses')
                ->where('id', $warehouseIdInput)
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->first();

            if (!$warehouse) {
                abort(403, 'Gudang tidak ditemukan atau bukan milik toko aktif.');
            }

            if ($user instanceof User && !$user->canAccessWarehouse($warehouseIdInput, $branchIdInput, $tenantId)) {
                abort(403, 'Anda tidak memiliki hak akses pada gudang ini.');
            }

            $resolvedBranchId = $branchIdInput ?: ($warehouse->branch_id ? (int) $warehouse->branch_id : null);
            if ($resolvedBranchId) {
                $branch = DB::table('branches')
                    ->where('id', $resolvedBranchId)
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'active')
                    ->first();
            }

            return [$branch, $warehouse];
        }

        $headerBranch = $request->header('X-Branch-ID');
        $effectiveBranchId = $branchIdInput ?? (($headerBranch && ctype_digit((string) $headerBranch)) ? (int) $headerBranch : null);

        if ($effectiveBranchId !== null && $effectiveBranchId > 0) {
            $candidateBranch = DB::table('branches')
                ->where('id', $effectiveBranchId)
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->first();

            if ($candidateBranch) {
                if ($strictExplicitScope && $user instanceof User && !$user->canAccessBranch((int) $candidateBranch->id, $tenantId)) {
                    abort(403, 'Anda tidak memiliki hak akses pada cabang ini.');
                }
                $branch = $candidateBranch;
            } elseif ($strictExplicitScope) {
                abort(403, 'Cabang tidak ditemukan atau bukan milik toko aktif.');
            }
        }

        if (!$branch) {
            $userBranchId = $user instanceof User ? $user->resolveActiveBranchId() : null;
            if ($userBranchId) {
                $cand = DB::table('branches')
                    ->where('id', $userBranchId)
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'active')
                    ->first();
                if ($cand && (!$user instanceof User || $user->canAccessBranch((int) $cand->id, $tenantId))) {
                    $branch = $cand;
                }
            }
        }

        if (!$branch) {
            $branches = DB::table('branches')
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->orderByDesc('is_main_branch')
                ->orderBy('id')
                ->get();

            foreach ($branches as $cand) {
                if (!$user instanceof User || $user->canAccessBranch((int) $cand->id, $tenantId)) {
                    $branch = $cand;
                    break;
                }
            }
        }

        if ($branch) {
            $whQuery = DB::table('branch_warehouse as bw')
                ->join('warehouses as w', function ($join) {
                    $join->on('w.id', '=', 'bw.warehouse_id')
                        ->on('w.tenant_id', '=', 'bw.tenant_id');
                })
                ->where('bw.tenant_id', $tenantId)
                ->where('bw.branch_id', (int) $branch->id)
                ->where('bw.status', 'active')
                ->where('w.tenant_id', $tenantId)
                ->where('w.status', 'active');

            if ($user instanceof User) {
                $allowedWhIds = $user->accessibleWarehouseIds($tenantId, (int) $branch->id);
                if ($allowedWhIds !== null) {
                    if (empty($allowedWhIds)) {
                        $whQuery->whereRaw('1 = 0');
                    } else {
                        $whQuery->whereIn('w.id', $allowedWhIds);
                    }
                }
            }

            $warehouse = $whQuery
                ->orderByDesc('bw.is_default')
                ->orderBy('w.id')
                ->select('w.*')
                ->first();
        } elseif (!$user instanceof User || $user->accessibleWarehouseIds($tenantId) === null) {
            $warehouse = DB::table('warehouses')
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->first();
        }

        if ($requireWarehouse && !$warehouse) {
            abort(422, 'Gudang aktif tidak ditemukan untuk mencatat stok awal.');
        }

        return [$branch, $warehouse];
    }
}
