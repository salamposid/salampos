<?php

namespace App\Modules\Omnichannel\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Catalog\Application\Services\PricingEngineService;
use App\Modules\Omnichannel\Application\Services\OmnichannelOrderService;
use App\Modules\Omnichannel\Application\Templates\StoreTemplateRegistry;
use App\Modules\Omnichannel\Domain\Models\OnlineStore;
use App\Modules\Omnichannel\Domain\Models\SalesChannel;
use App\Modules\SaaS\Application\Services\TenantEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class PublicStorefrontController extends Controller
{
    public function __construct(
        protected OmnichannelOrderService $orderService,
        protected PricingEngineService $pricingEngine,
        protected TenantEntitlementService $entitlementService,
        protected StoreTemplateRegistry $templateRegistry
    ) {}

    private function ensureStorefrontEntitled(OnlineStore $store): ?JsonResponse
    {
        $tenantId = (int) $store->tenant_id;
        $tenantActive = DB::table('tenants')
            ->where('id', $tenantId)
            ->where('status', 'active')
            ->exists();

        if (!$tenantActive || !$this->entitlementService->hasFeature($tenantId, 'omnichannel.online_store')) {
            return ApiResponse::error(
                title: 'Storefront Tidak Tersedia',
                message: 'Toko online saat ini tidak tersedia.',
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_STOREFRONT_UNAVAILABLE'
            );
        }

        return null;
    }

    /**
     * Data Publik Storefront Toko Online + Katalog Produk + Saldo Stok Gudang Online
     * GET /api/v2/omnichannel/public/store/{slug}
     */
    public function show(string $slug): JsonResponse
    {
        $store = OnlineStore::withoutGlobalScopes()
            ->where('slug', $slug)
            ->first();

        if (!$store) {
            return ApiResponse::error(
                title: 'Toko Tidak Ditemukan',
                message: 'Alamat storefront toko online tidak ditemukan.',
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_STOREFRONT_UNAVAILABLE'
            );
        }

        if ($entitlementErr = $this->ensureStorefrontEntitled($store)) {
            return $entitlementErr;
        }

        if (!$store->is_published) {
            return ApiResponse::error(
                title: 'Storefront Belum Dipublikasikan',
                message: 'Toko online ini sedang dalam mode draft oleh pemilik toko.',
                statusCode: Response::HTTP_FORBIDDEN
            );
        }

        $webChannel = SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $store->tenant_id)
            ->whereIn('code', ['WEBSTORE', 'online_store'])
            ->orderByRaw("CASE WHEN code = 'WEBSTORE' THEN 0 ELSE 1 END")
            ->first();

        if ($webChannel && !$webChannel->is_active) {
            return ApiResponse::error(
                title: 'Saluran Toko Online Nonaktif',
                message: 'Saluran Toko Online Mandiri sedang dinonaktifkan oleh pemilik toko.',
                statusCode: Response::HTTP_FORBIDDEN
            );
        }

        $tenant = DB::table('tenants')->where('id', $store->tenant_id)->first();
        $settings = $this->readOmnichannelSettings($store->tenant_id);
        $warehouseId = (int) $settings['default_warehouse_id'];
        $warehouse = DB::table('warehouses')
            ->where('tenant_id', $store->tenant_id)
            ->where('id', $warehouseId)
            ->select('id', 'branch_id', 'name', 'address')
            ->first();
        $warehouseBranchId = $warehouse?->branch_id ? (int) $warehouse->branch_id : null;
        $salesChannelId = $webChannel ? (int) $webChannel->id : null;

        $products = DB::table('product_variants as pv')
            ->join('products as p', 'pv.product_id', '=', 'p.id')
            ->leftJoin('product_categories as pc', 'p.product_category_id', '=', 'pc.id')
            ->leftJoin('units as u', 'pv.base_unit_id', '=', 'u.id')
            ->leftJoin('inventory_balances as ib', function ($join) use ($warehouseId) {
                $join->on('ib.product_variant_id', '=', 'pv.id')
                    ->where('ib.warehouse_id', '=', $warehouseId);
            })
            ->where('p.tenant_id', $store->tenant_id)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->select(
                'pv.id as product_variant_id',
                'pv.base_unit_id',
                'p.id as product_id',
                'p.product_name',
                'p.image_url',
                'pv.variant_name',
                'pv.sku',
                DB::raw('GREATEST(0, CAST(COALESCE(ib.available_qty, 0) AS SIGNED)) as stock_available'),
                DB::raw("COALESCE(pc.name, 'Umum') as category"),
                DB::raw("COALESCE(u.unit_symbol, 'PCS') as unit_symbol")
            )
            ->orderBy('p.product_name')
            ->get()
            ->unique('product_variant_id')
            ->map(function ($item) use ($store, $warehouseBranchId, $salesChannelId) {
                $resolved = $this->pricingEngine->resolvePrice(
                    tenantId: (int) $store->tenant_id,
                    productVariantId: (int) $item->product_variant_id,
                    unitId: $item->base_unit_id ? (int) $item->base_unit_id : null,
                    quantity: 1.0,
                    branchId: $warehouseBranchId,
                    salesChannelId: $salesChannelId
                );
                $item->price = (int) round((float) $resolved['unit_price']);
                unset($item->base_unit_id);
                return $item;
            })
            ->values();

        $catalogConfig = $this->readWebstoreCatalogConfig($store->tenant_id);
        $products = $products->filter(function ($item) use ($catalogConfig) {
            $vid = (int) $item->product_variant_id;
            if ($catalogConfig['visibility_mode'] === 'selected_only') {
                return in_array($vid, $catalogConfig['included_variant_ids'], true);
            }
            return !in_array($vid, $catalogConfig['excluded_variant_ids'], true);
        })->values();

        $categories = $products->pluck('category')->unique()->values();

        $hasStoreLogo = $this->entitlementService->hasFeature((int) $store->tenant_id, 'store.logo');
        $logoUrl = $hasStoreLogo ? $store->logo_url : null;
        if ($hasStoreLogo && !$logoUrl && !empty($tenant?->logo)) {
            $logoUrl = str_starts_with($tenant->logo, 'http') || str_starts_with($tenant->logo, '/')
                ? $tenant->logo
                : '/storage/' . ltrim($tenant->logo, '/');
        }

        $resolvedTemplate = $this->templateRegistry->resolveForStore($store);
        $resolvedCustomization = $this->templateRegistry->resolveCustomization(
            store: $store,
            templateMeta: $resolvedTemplate['metadata'],
            fallbackLogoUrl: $logoUrl
        );

        return ApiResponse::success([
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'slug' => $store->slug,
                'tagline' => $store->tagline,
                'description' => $store->description,
                'primary_color' => $resolvedCustomization['primary_color'] ?: ($store->primary_color ?: '#0D9488'),
                'logo_url' => $resolvedCustomization['logo_url'] ?? $logoUrl,
                'phone' => $tenant->phone ?? null,
                'address' => $tenant->address ?? null,
            ],
            'template' => [
                'key' => $resolvedTemplate['resolved_key'],
                'version' => $resolvedTemplate['resolved_version'],
                'requested_key' => $resolvedTemplate['requested_key'],
                'requested_version' => $resolvedTemplate['requested_version'],
                'is_fallback' => $resolvedTemplate['is_fallback'],
                'fallback_reason' => $resolvedTemplate['fallback_reason'],
                'name' => $resolvedTemplate['metadata']['name'],
                'category' => $resolvedTemplate['metadata']['category'],
                'supported_features' => $resolvedTemplate['metadata']['supported_features'],
            ],
            'customization' => $resolvedCustomization,
            'settings' => [
                'pickup_in_store_enabled' => (bool) $settings['pickup_in_store_enabled'],
                'delivery_enabled' => (bool) $settings['delivery_enabled'],
                'min_order_amount' => (float) $settings['min_order_amount'],
                'reservation_ttl_minutes' => (int) $settings['reservation_ttl_minutes'],
                'warehouse_name' => $warehouse->name ?? 'Gudang Utama',
                'warehouse_address' => $warehouse->address ?? ($tenant->address ?? null),
            ],
            'categories' => $categories,
            'products' => $products,
        ], 'Data storefront berhasil dimuat.')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    /**
     * Checkout Publik Storefront -> Buat SalesOrder + Reservasi Stok
     * POST /api/v2/omnichannel/public/store/{slug}/checkout
     */
    public function checkout(Request $request, string $slug): JsonResponse
    {
        $store = OnlineStore::withoutGlobalScopes()
            ->where('slug', $slug)
            ->first();

        if (!$store || !$store->is_published) {
            return ApiResponse::error(
                title: 'Storefront Tidak Tersedia',
                message: 'Toko online tidak ditemukan atau sedang nonaktif.',
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_STOREFRONT_UNAVAILABLE'
            );
        }

        if ($entitlementErr = $this->ensureStorefrontEntitled($store)) {
            return $entitlementErr;
        }

        $webChannel = SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $store->tenant_id)
            ->whereIn('code', ['WEBSTORE', 'online_store'])
            ->orderByRaw("CASE WHEN code = 'WEBSTORE' THEN 0 ELSE 1 END")
            ->first();

        if ($webChannel && !$webChannel->is_active) {
            return ApiResponse::error(
                title: 'Saluran Toko Online Nonaktif',
                message: 'Toko online sedang tidak menerima pesanan saat ini.',
                statusCode: Response::HTTP_FORBIDDEN
            );
        }

        $validated = $request->validate([
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'required|string|max:40',
            'delivery_method' => 'required|in:pickup,delivery',
            'shipping_address' => 'nullable|string|max:500',
            'shipping_city' => 'nullable|string|max:100',
            'payment_method' => 'required|in:transfer,qris,cod_pickup,whatsapp',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_variant_id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|gt:0',
        ]);

        $settings = $this->readOmnichannelSettings($store->tenant_id);

        if ($validated['delivery_method'] === 'pickup' && !$settings['pickup_in_store_enabled']) {
            return ApiResponse::error(
                title: 'Ambil di Toko Tidak Aktif',
                message: 'Toko saat ini tidak melayani pengambilan langsung di toko.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        if ($validated['delivery_method'] === 'delivery') {
            if (!$settings['delivery_enabled']) {
                return ApiResponse::error(
                    title: 'Pengiriman Kurir Tidak Aktif',
                    message: 'Toko saat ini hanya melayani pengambilan di toko.',
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }
            if (empty(trim((string) ($validated['shipping_address'] ?? '')))) {
                return ApiResponse::error(
                    title: 'Alamat Wajib Diisi',
                    message: 'Alamat pengiriman wajib diisi untuk pengiriman kurir.',
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }
        }

        $warehouseId = (int) $settings['default_warehouse_id'];
        $warehouseBranchId = DB::table('warehouses')
            ->where('tenant_id', $store->tenant_id)
            ->where('id', $warehouseId)
            ->value('branch_id');
        $warehouseBranchId = $warehouseBranchId ? (int) $warehouseBranchId : null;
        $salesChannelId = $webChannel ? (int) $webChannel->id : null;
        $catalogConfig = $this->readWebstoreCatalogConfig($store->tenant_id);
        $resolvedItems = [];
        $computedSubtotal = 0.0;

        foreach ($validated['items'] as $reqItem) {
            $variantId = (int) $reqItem['product_variant_id'];
            $qty = (float) $reqItem['quantity'];

            $isAllowedOnline = $catalogConfig['visibility_mode'] === 'selected_only'
                ? in_array($variantId, $catalogConfig['included_variant_ids'], true)
                : !in_array($variantId, $catalogConfig['excluded_variant_ids'], true);

            if (!$isAllowedOnline) {
                return ApiResponse::error(
                    title: 'Produk Khusus Offline',
                    message: 'Salah satu produk hanya tersedia untuk pembelian langsung di toko fisik.',
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            $variantRow = DB::table('product_variants as pv')
                ->join('products as p', 'pv.product_id', '=', 'p.id')
                ->where('pv.id', $variantId)
                ->where('p.tenant_id', $store->tenant_id)
                ->where('p.is_active', true)
                ->where('pv.is_active', true)
                ->select('pv.id', 'pv.base_unit_id')
                ->first();

            if (!$variantRow) {
                return ApiResponse::error(
                    title: 'Produk Tidak Ditemukan',
                    message: "Produk varian #{$variantId} tidak tersedia di toko ini.",
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            // CRM-01: Gunakan PricingEngineService resmi agar harga storefront konsisten dengan POS
            $priceData = $this->pricingEngine->resolvePrice(
                tenantId: (int) $store->tenant_id,
                productVariantId: $variantId,
                unitId: $variantRow->base_unit_id ? (int) $variantRow->base_unit_id : null,
                quantity: $qty,
                branchId: $warehouseBranchId,
                salesChannelId: $salesChannelId
            );

            $unitPrice = (float) $priceData['unit_price'];
            $computedSubtotal += ($unitPrice * $qty);
            $resolvedItems[] = [
                'product_variant_id' => $variantId,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'discount_amount' => 0,
            ];
        }

        $minOrder = (float) $settings['min_order_amount'];
        if ($minOrder > 0 && $computedSubtotal < $minOrder) {
            return ApiResponse::error(
                title: 'Minimal Belanja Belum Terpenuhi',
                message: 'Minimal belanja toko online ini adalah Rp ' . number_format($minOrder, 0, ',', '.'),
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $tenant = DB::table('tenants')->where('id', $store->tenant_id)->first();

        $order = $this->orderService->createOnlineOrder([
            'tenant_id' => $store->tenant_id,
            'online_store_id' => $store->id,
            'warehouse_id' => $warehouseId,
            'customer_name' => $validated['customer_name'],
            'customer_phone' => $validated['customer_phone'],
            'shipping_address' => $validated['delivery_method'] === 'pickup'
                ? null
                : $validated['shipping_address'],
            'shipping_city' => $validated['delivery_method'] === 'pickup'
                ? null
                : ($validated['shipping_city'] ?? null),
            'payment_method' => $validated['payment_method'],
            'notes' => $validated['notes'] ?? null,
            'items' => $resolvedItems,
        ]);

        return ApiResponse::success([
            'order' => $order,
            'reservation_ttl_minutes' => (int) $settings['reservation_ttl_minutes'],
            'store_name' => $store->name,
            'store_phone' => $tenant->phone ?? null,
        ], 'Pesanan storefront berhasil dibuat dan stok direservasi.', 201);
    }

    protected function readOmnichannelSettings(int $tenantId): array
    {
        $defaultWarehouseId = (int) (DB::table('warehouses')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->value('id') ?? 1);

        $defaults = [
            'default_warehouse_id' => $defaultWarehouseId,
            'reservation_ttl_minutes' => 30,
            'pickup_in_store_enabled' => true,
            'delivery_enabled' => true,
            'min_order_amount' => 0,
        ];

        $row = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'omnichannel_settings')
            ->first();

        if (!$row || empty($row->setting_value)) {
            return $defaults;
        }

        $decoded = json_decode((string) $row->setting_value, true);
        return is_array($decoded) ? array_merge($defaults, $decoded) : $defaults;
    }

    protected function readWebstoreCatalogConfig(int $tenantId): array
    {
        $defaults = [
            'visibility_mode' => 'all_except_excluded',
            'excluded_variant_ids' => [],
            'included_variant_ids' => [],
        ];

        $row = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'omnichannel_webstore_catalog')
            ->first();

        if (!$row || empty($row->setting_value)) {
            return $defaults;
        }

        $decoded = json_decode((string) $row->setting_value, true);
        return is_array($decoded) ? array_merge($defaults, $decoded) : $defaults;
    }

    /**
     * Lacak Status Pesanan Toko Online Publik (BF-ECOM-002)
     * GET /api/v2/omnichannel/public/store/{slug}/orders/{orderNumber}?phone=...
     */
    public function trackOrder(Request $request, string $slug, string $orderNumber): JsonResponse
    {
        $store = OnlineStore::withoutGlobalScopes()
            ->where('slug', $slug)
            ->first();

        if (!$store) {
            return ApiResponse::error('Toko Tidak Ditemukan', 'Storefront tidak ditemukan atau sedang nonaktif.', 404, 'ERR_STORE_NOT_FOUND');
        }

        if ($entitlementErr = $this->ensureStorefrontEntitled($store)) {
            return $entitlementErr;
        }

        $phoneInput = preg_replace('/\D+/', '', (string) $request->query('phone', ''));
        if (strlen($phoneInput) < 4) {
            return ApiResponse::error('Verifikasi Nomor Telepon', 'Masukkan minimal 4 digit terakhir nomor telepon pemesan untuk melacak pesanan.', 422, 'ERR_PHONE_VERIFICATION_REQUIRED');
        }

        $order = DB::table('sales_orders')
            ->where('tenant_id', $store->tenant_id)
            ->where('order_number', $orderNumber)
            ->first();

        if (!$order) {
            return ApiResponse::error('Pesanan Tidak Ditemukan', 'Nomor pesanan tidak ditemukan pada toko ini.', 404, 'ERR_ORDER_NOT_FOUND');
        }

        $orderPhoneDigits = preg_replace('/\D+/', '', (string) ($order->customer_phone ?? ''));
        if ($orderPhoneDigits === '' || !str_ends_with($orderPhoneDigits, substr($phoneInput, -4))) {
            return ApiResponse::error('Verifikasi Gagal', 'Nomor telepon tidak cocok dengan data pemesan.', 403, 'ERR_PHONE_MISMATCH');
        }

        $items = DB::table('sales_order_items')
            ->where('sales_order_id', $order->id)
            ->select('product_name', 'variant_name', 'sku', 'quantity', 'unit_price', 'subtotal')
            ->get();

        return ApiResponse::success([
            'order_number' => $order->order_number,
            'status' => $order->status,
            'order_date' => $order->created_at,
            'customer_name' => $order->customer_name,
            'subtotal' => (float) $order->subtotal,
            'discount_amount' => (float) $order->discount_amount,
            'tax_amount' => (float) $order->tax_amount,
            'shipping_cost' => (float) $order->shipping_cost,
            'grand_total' => (float) $order->grand_total,
            'notes' => $order->notes,
            'items' => $items,
        ], 'Status pesanan berhasil diambil.');
    }

    /**
     * Unggah Bukti Pembayaran Pesanan Toko Online Publik (BF-ECOM-002)
     * POST /api/v2/omnichannel/public/store/{slug}/orders/{orderNumber}/payment-proof
     */
    public function uploadPaymentProof(Request $request, string $slug, string $orderNumber): JsonResponse
    {
        $store = OnlineStore::withoutGlobalScopes()
            ->where('slug', $slug)
            ->first();

        if (!$store) {
            return ApiResponse::error('Toko Tidak Ditemukan', 'Storefront tidak ditemukan atau sedang nonaktif.', 404, 'ERR_STORE_NOT_FOUND');
        }

        if ($entitlementErr = $this->ensureStorefrontEntitled($store)) {
            return $entitlementErr;
        }

        $validated = $request->validate([
            'customer_phone' => ['required', 'string', 'min:4', 'max:30'],
            'sender_name' => ['required', 'string', 'max:120'],
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:4096'],
        ]);

        $order = DB::table('sales_orders')
            ->where('tenant_id', $store->tenant_id)
            ->where('order_number', $orderNumber)
            ->first();

        if (!$order) {
            return ApiResponse::error('Pesanan Tidak Ditemukan', 'Nomor pesanan tidak ditemukan pada toko ini.', 404, 'ERR_ORDER_NOT_FOUND');
        }

        if ($order->status !== 'pending') {
            return ApiResponse::error('Pesanan Sudah Diproses', "Pesanan berstatus '{$order->status}' tidak dapat menerima bukti bayar baru.", 422, 'ERR_ORDER_NOT_PENDING');
        }

        $phoneInput = preg_replace('/\D+/', '', (string) $validated['customer_phone']);
        $orderPhoneDigits = preg_replace('/\D+/', '', (string) ($order->customer_phone ?? ''));
        if ($orderPhoneDigits === '' || strlen($phoneInput) < 4 || !str_ends_with($orderPhoneDigits, substr($phoneInput, -4))) {
            return ApiResponse::error('Verifikasi Gagal', 'Nomor telepon tidak cocok dengan data pemesan.', 403, 'ERR_PHONE_MISMATCH');
        }

        $path = $request->file('proof')->store("storefront_proofs/tenant_{$store->tenant_id}", 'local');
        $proofNote = "[Bukti Bayar Diunggah oleh {$validated['sender_name']}: {$path}]";
        $mergedNotes = trim(($order->notes ? $order->notes . ' | ' : '') . $proofNote);

        DB::table('sales_orders')
            ->where('id', $order->id)
            ->update([
                'notes' => $mergedNotes,
                'updated_at' => now(),
            ]);

        return ApiResponse::success([
            'order_number' => $order->order_number,
            'proof_uploaded' => true,
            'sender_name' => $validated['sender_name'],
        ], 'Bukti pembayaran berhasil diunggah dan menunggu verifikasi kasir/admin toko.');
    }
}
