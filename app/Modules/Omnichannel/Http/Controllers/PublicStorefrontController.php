<?php

namespace App\Modules\Omnichannel\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Catalog\Application\Services\PricingEngineService;
use App\Modules\Omnichannel\Application\Services\OmnichannelOrderService;
use App\Modules\Omnichannel\Application\Templates\StoreTemplateRegistry;
use App\Modules\Omnichannel\Domain\Models\OnlineStore;
use App\Modules\Omnichannel\Domain\Models\SalesChannel;
use App\Modules\Omnichannel\Domain\Models\SalesOrderPaymentProof;
use App\Modules\Omnichannel\Support\IndonesianPhoneNormalizer;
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
                DB::raw('COALESCE(ib.available_qty, 0) as stock_available'),
                DB::raw("COALESCE(pc.name, 'Umum') as category"),
                DB::raw("COALESCE(u.unit_symbol, 'PCS') as unit_symbol")
            )
            ->orderBy('p.product_name')
            ->get()
            ->unique('product_variant_id')
            ->values();

        $pricePairs = $products->map(fn ($item) => [
            'product_variant_id' => (int) $item->product_variant_id,
            'unit_id' => $item->base_unit_id ? (int) $item->base_unit_id : null,
        ])->all();

        $batchPrices = !empty($pricePairs)
            ? $this->pricingEngine->resolvePricesBatch(
                tenantId: (int) $store->tenant_id,
                pairs: $pricePairs,
                branchId: $warehouseBranchId,
                salesChannelId: $salesChannelId
            )
            : [];

        $products = $products
            ->map(function ($item) use ($batchPrices) {
                $item->stock_available = max(0.0, (float) $item->stock_available);
                $key = ((int) $item->product_variant_id) . ':' . ($item->base_unit_id ? (int) $item->base_unit_id : 0);
                $resolved = $batchPrices[$key] ?? null;
                $item->price = ($resolved && !empty($resolved['price_list_id']))
                    ? (int) round((float) ($resolved['unit_price'] ?? 0))
                    : 0;
                unset($item->base_unit_id);
                return $item;
            })
            ->filter(fn ($item) => (int) ($item->price ?? 0) > 0)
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
        $shippingOptions = $this->getActiveShippingOptions((int) $store->tenant_id);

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
                'payment_instructions' => $this->formatPublicPaymentInstructions($settings),
                'shipping_options' => $shippingOptions,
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
            'idempotency_key' => 'sometimes|nullable|uuid|max:64',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'required|string|max:40',
            'delivery_method' => 'required|in:pickup,delivery',
            'shipping_address' => 'nullable|string|max:500',
            'shipping_city' => 'nullable|string|max:100',
            'shipping_rate_id' => 'sometimes|nullable|integer',
            'payment_method' => 'required|in:transfer,qris,cod_pickup,whatsapp',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_variant_id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|gt:0',
        ]);

        $normalizedPhone = IndonesianPhoneNormalizer::normalize(
            $validated['customer_phone'],
            'customer_phone'
        );
        $idempotencyKey = !empty($validated['idempotency_key'])
            ? trim((string) $validated['idempotency_key'])
            : null;

        $settings = $this->readOmnichannelSettings($store->tenant_id);
        $paymentInstructions = $this->formatPublicPaymentInstructions($settings);

        if ($validated['payment_method'] === 'transfer' && !$paymentInstructions['bank_transfer_enabled']) {
            return ApiResponse::error(
                title: 'Transfer Bank Tidak Aktif',
                message: 'Metode pembayaran Transfer Bank sedang dinonaktifkan oleh toko.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_PAYMENT_METHOD_DISABLED'
            );
        }

        if ($validated['payment_method'] === 'qris' && !$paymentInstructions['qris_enabled']) {
            return ApiResponse::error(
                title: 'QRIS Tidak Aktif',
                message: 'Metode pembayaran QRIS sedang dinonaktifkan oleh toko.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_PAYMENT_METHOD_DISABLED'
            );
        }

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

        $shippingCost = 0.0;
        $shippingProviderId = null;
        $shippingRateId = null;
        $shippingServiceName = null;

        if ($validated['delivery_method'] === 'delivery') {
            $activeShippingOptions = $this->getActiveShippingOptions((int) $store->tenant_id);
            if (!empty($activeShippingOptions)) {
                $requestedRateId = isset($validated['shipping_rate_id']) ? (int) $validated['shipping_rate_id'] : 0;
                $matchedOption = collect($activeShippingOptions)->firstWhere('id', $requestedRateId);

                if (!$matchedOption) {
                    return ApiResponse::error(
                        title: 'Layanan Pengiriman Tidak Valid',
                        message: 'Pilih layanan pengiriman yang aktif dan tersedia untuk toko ini.',
                        statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                        errorCode: 'ERR_INVALID_SHIPPING_RATE'
                    );
                }

                $shippingCost = (float) $matchedOption['shipping_cost'];
                $shippingProviderId = (int) $matchedOption['shipping_provider_id'];
                $shippingRateId = (int) $matchedOption['id'];
                $shippingServiceName = (string) $matchedOption['label'];
            } else {
                $shippingServiceName = 'Konfirmasi Ongkir Manual';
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

            $unitPrice = (float) ($priceData['unit_price'] ?? 0);
            if (empty($priceData['price_list_id']) || $unitPrice <= 0) {
                return ApiResponse::error(
                    title: 'Harga Produk Belum Tersedia',
                    message: 'Harga produk belum tersedia untuk pembelian online.',
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_PRODUCT_PRICE_UNAVAILABLE'
                );
            }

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

        $normalizedItemsForHash = collect($resolvedItems)
            ->map(fn ($item) => [
                'product_variant_id' => (int) $item['product_variant_id'],
                'quantity' => round((float) $item['quantity'], 4),
            ])
            ->sortBy('product_variant_id')
            ->values()
            ->all();

        $payloadFingerprint = hash('sha256', json_encode([
            'tenant_id' => (int) $store->tenant_id,
            'online_store_id' => (int) $store->id,
            'customer_name' => trim((string) $validated['customer_name']),
            'customer_phone' => $normalizedPhone,
            'delivery_method' => $validated['delivery_method'],
            'shipping_address' => $validated['delivery_method'] === 'pickup'
                ? ''
                : trim((string) ($validated['shipping_address'] ?? '')),
            'shipping_city' => $validated['delivery_method'] === 'pickup'
                ? ''
                : trim((string) ($validated['shipping_city'] ?? '')),
            'shipping_rate_id' => $shippingRateId,
            'shipping_cost' => round($shippingCost, 2),
            'payment_method' => $validated['payment_method'],
            'notes' => trim((string) ($validated['notes'] ?? '')),
            'items' => $normalizedItemsForHash,
        ]));

        $order = $this->orderService->createOnlineOrder([
            'tenant_id' => $store->tenant_id,
            'online_store_id' => $store->id,
            'warehouse_id' => $warehouseId,
            'idempotency_key' => $idempotencyKey,
            'payload_fingerprint' => $payloadFingerprint,
            'customer_name' => trim((string) $validated['customer_name']),
            'customer_phone' => $normalizedPhone,
            'delivery_method' => $validated['delivery_method'],
            'shipping_address' => $validated['delivery_method'] === 'pickup'
                ? null
                : trim((string) $validated['shipping_address']),
            'shipping_city' => $validated['delivery_method'] === 'pickup'
                ? null
                : (trim((string) ($validated['shipping_city'] ?? '')) ?: null),
            'shipping_provider_id' => $shippingProviderId,
            'shipping_rate_id' => $shippingRateId,
            'shipping_service_name' => $shippingServiceName,
            'shipping_cost' => $shippingCost,
            'payment_method' => $validated['payment_method'],
            'payment_instructions_snapshot' => $paymentInstructions,
            'notes' => trim((string) ($validated['notes'] ?? '')) ?: null,
            'items' => $resolvedItems,
        ]);

        $isReplay = (bool) $order->getAttribute('was_idempotent_replay');
        $resolvedInstructions = is_array($order->payment_instructions_snapshot)
            ? $order->payment_instructions_snapshot
            : $paymentInstructions;

        return ApiResponse::success([
            'order' => $order,
            'idempotent_replay' => $isReplay,
            'reservation_ttl_minutes' => (int) $settings['reservation_ttl_minutes'],
            'store_name' => $store->name,
            'store_phone' => $tenant->phone ?? null,
            'payment_instructions' => $resolvedInstructions,
        ], $isReplay ? 'Pesanan storefront ditemukan dari percobaan checkout sebelumnya.' : 'Pesanan storefront berhasil dibuat dan stok direservasi.', $isReplay ? 200 : 201);
    }

    protected function formatPublicPaymentInstructions(array $settings): array
    {
        $rawAccounts = is_array($settings['bank_accounts'] ?? null) ? $settings['bank_accounts'] : [];
        $bankAccounts = [];
        foreach ($rawAccounts as $acc) {
            if (!is_array($acc)) {
                continue;
            }
            $bank = trim((string) ($acc['bank_name'] ?? ''));
            $num = trim((string) ($acc['account_number'] ?? ''));
            $holder = trim((string) ($acc['account_holder'] ?? ''));
            if ($bank === '' && $num === '') {
                continue;
            }
            $bankAccounts[] = [
                'bank_name' => $bank,
                'account_number' => $num,
                'account_holder' => $holder,
            ];
        }

        $qrisUrl = isset($settings['qris_image_url']) && trim((string) $settings['qris_image_url']) !== ''
            ? trim((string) $settings['qris_image_url'])
            : null;
        $qrisMerchant = isset($settings['qris_merchant_name']) && trim((string) $settings['qris_merchant_name']) !== ''
            ? trim((string) $settings['qris_merchant_name'])
            : null;
        $qrisNote = isset($settings['qris_note']) && trim((string) $settings['qris_note']) !== ''
            ? trim((string) $settings['qris_note'])
            : null;
        $bankNote = isset($settings['bank_transfer_note']) && trim((string) $settings['bank_transfer_note']) !== ''
            ? trim((string) $settings['bank_transfer_note'])
            : null;

        return [
            'bank_transfer_enabled' => (bool) ($settings['bank_transfer_enabled'] ?? true),
            'bank_accounts' => $bankAccounts,
            'bank_transfer_note' => $bankNote,
            'qris_enabled' => (bool) ($settings['qris_enabled'] ?? true),
            'qris_image_url' => $qrisUrl,
            'qris_merchant_name' => $qrisMerchant,
            'qris_note' => $qrisNote,
        ];
    }

    protected function getActiveShippingOptions(int $tenantId): array
    {
        return DB::table('shipping_rates as sr')
            ->join('shipping_providers as sp', 'sp.id', '=', 'sr.shipping_provider_id')
            ->where('sr.tenant_id', $tenantId)
            ->where('sp.tenant_id', $tenantId)
            ->where('sr.is_active', true)
            ->where('sp.is_active', true)
            ->whereNull('sp.deleted_at')
            ->orderBy('sp.name')
            ->orderBy('sr.base_rate')
            ->select([
                'sr.id',
                'sr.shipping_provider_id',
                'sp.code as provider_code',
                'sp.name as provider_name',
                'sp.service_type',
                'sr.origin_city',
                'sr.destination_city',
                'sr.rate_type',
                'sr.base_rate',
                'sr.per_kg_rate',
                'sr.estimated_delivery_days',
            ])
            ->get()
            ->map(function ($row) {
                $base = (float) ($row->base_rate ?? 0);
                $perKg = (float) ($row->per_kg_rate ?? 0);
                // Fallback aman: berat produk belum tersedia di katalog, per_kg dihitung minimal 1 kg
                $computedCost = $row->rate_type === 'per_kg'
                    ? max(0.0, round($base + $perKg, 2))
                    : max(0.0, round($base, 2));

                $serviceLabel = ucfirst(str_replace('_', ' ', (string) ($row->service_type ?: 'standard')));
                $cityPart = !empty($row->destination_city) ? " - {$row->destination_city}" : '';
                $etaPart = !empty($row->estimated_delivery_days) ? " ({$row->estimated_delivery_days})" : '';

                return [
                    'id' => (int) $row->id,
                    'shipping_provider_id' => (int) $row->shipping_provider_id,
                    'provider_code' => (string) $row->provider_code,
                    'provider_name' => (string) $row->provider_name,
                    'service_type' => (string) $row->service_type,
                    'origin_city' => $row->origin_city,
                    'destination_city' => $row->destination_city,
                    'rate_type' => (string) $row->rate_type,
                    'estimated_delivery_days' => $row->estimated_delivery_days,
                    'shipping_cost' => (int) round($computedCost),
                    'label' => trim("{$row->provider_name} ({$serviceLabel}){$cityPart}{$etaPart}"),
                ];
            })
            ->values()
            ->all();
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

        $normalizedInputPhone = IndonesianPhoneNormalizer::tryNormalize((string) $request->query('phone', ''));
        if ($normalizedInputPhone === null) {
            return ApiResponse::error(
                'Verifikasi Nomor Telepon',
                'Masukkan nomor telepon lengkap yang valid (mis. 081234567890) untuk melacak pesanan.',
                422,
                'ERR_PHONE_VERIFICATION_REQUIRED'
            );
        }

        $order = DB::table('sales_orders')
            ->where('tenant_id', $store->tenant_id)
            ->where('order_number', $orderNumber)
            ->whereNull('deleted_at')
            ->first();

        $normalizedOrderPhone = $order
            ? IndonesianPhoneNormalizer::tryNormalize((string) ($order->customer_phone ?? ''))
            : null;

        if (!$order || $normalizedOrderPhone === null || !hash_equals($normalizedOrderPhone, $normalizedInputPhone)) {
            return ApiResponse::error(
                'Akses Pesanan Ditolak',
                'Nomor pesanan atau nomor telepon tidak ditemukan / tidak sesuai.',
                403,
                'ERR_ORDER_ACCESS_DENIED'
            );
        }

        $items = DB::table('sales_order_items')
            ->where('sales_order_id', $order->id)
            ->select('product_name', 'variant_name', 'sku', 'quantity', 'unit_price', 'subtotal')
            ->get();

        $latestProof = SalesOrderPaymentProof::withoutGlobalScopes()
            ->where('tenant_id', $store->tenant_id)
            ->where('sales_order_id', $order->id)
            ->orderByDesc('created_at')
            ->select([
                'id',
                'payment_method',
                'sender_name',
                'sender_bank',
                'transfer_amount',
                'original_filename',
                'verification_status',
                'rejection_reason',
                'notes',
                'created_at',
            ])
            ->first();

        $settings = $this->readOmnichannelSettings($store->tenant_id);
        $snapshotInstructions = !empty($order->payment_instructions_snapshot)
            ? json_decode((string) $order->payment_instructions_snapshot, true)
            : null;
        $resolvedInstructions = is_array($snapshotInstructions)
            ? $snapshotInstructions
            : $this->formatPublicPaymentInstructions($settings);

        return ApiResponse::success([
            'order_number' => $order->order_number,
            'status' => $order->status,
            'payment_method' => $order->payment_method,
            'payment_status' => $order->payment_status,
            'order_date' => $order->created_at,
            'customer_name' => $order->customer_name,
            'subtotal' => (float) $order->subtotal,
            'discount_amount' => (float) $order->discount_amount,
            'tax_amount' => (float) $order->tax_amount,
            'shipping_cost' => (float) $order->shipping_cost,
            'delivery_method' => $order->delivery_method,
            'shipping_rate_id' => $order->shipping_rate_id ? (int) $order->shipping_rate_id : null,
            'shipping_service_name' => $order->shipping_service_name,
            'grand_total' => (float) $order->grand_total,
            'notes' => $order->notes,
            'items' => $items,
            'latest_payment_proof' => $latestProof,
            'payment_instructions' => $resolvedInstructions,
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
            'customer_phone' => ['required', 'string', 'min:8', 'max:40'],
            'sender_name' => ['required', 'string', 'max:120'],
            'sender_bank' => ['nullable', 'string', 'max:80'],
            'transfer_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'mimetypes:image/jpeg,image/png,application/pdf', 'max:4096'],
        ]);

        $normalizedInputPhone = IndonesianPhoneNormalizer::tryNormalize($validated['customer_phone']);
        if ($normalizedInputPhone === null) {
            return ApiResponse::error(
                'Format Nomor Telepon Tidak Valid',
                'Masukkan nomor telepon Indonesia yang valid (mis. 081234567890).',
                422,
                'ERR_INVALID_PHONE_FORMAT'
            );
        }

        $order = DB::table('sales_orders')
            ->where('tenant_id', $store->tenant_id)
            ->where('order_number', $orderNumber)
            ->whereNull('deleted_at')
            ->first();

        $normalizedOrderPhone = $order
            ? IndonesianPhoneNormalizer::tryNormalize((string) ($order->customer_phone ?? ''))
            : null;

        if (!$order || $normalizedOrderPhone === null || !hash_equals($normalizedOrderPhone, $normalizedInputPhone)) {
            return ApiResponse::error(
                'Akses Pesanan Ditolak',
                'Nomor pesanan atau nomor telepon tidak ditemukan / tidak sesuai.',
                403,
                'ERR_ORDER_ACCESS_DENIED'
            );
        }

        if ($order->status !== 'pending') {
            return ApiResponse::error('Pesanan Sudah Diproses', "Pesanan berstatus '{$order->status}' tidak dapat menerima bukti bayar baru.", 422, 'ERR_ORDER_NOT_PENDING');
        }

        if ($order->payment_status === 'paid') {
            return ApiResponse::error('Pesanan Sudah Lunas', 'Pesanan yang sudah berstatus lunas tidak memerlukan bukti bayar baru.', 422, 'ERR_ORDER_ALREADY_PAID');
        }

        $file = $request->file('proof');
        if (!$this->hasValidProofMagicBytes($file->getRealPath())) {
            return ApiResponse::error(
                title: 'Konten File Tidak Valid',
                message: 'Isi file bukti pembayaran tidak sesuai dengan format gambar (JPG/PNG) atau PDF yang valid.',
                statusCode: 422,
                errorCode: 'ERR_INVALID_FILE_CONTENT'
            );
        }

        $path = $file->store("storefront_proofs/tenant_{$store->tenant_id}", 'local');
        $proofNote = "[Bukti Bayar Diunggah oleh {$validated['sender_name']}: {$path}]";
        $mergedNotes = trim(($order->notes ? $order->notes . ' | ' : '') . $proofNote);

        $proofRecord = DB::transaction(function () use ($store, $order, $validated, $file, $path, $mergedNotes) {
            $proof = SalesOrderPaymentProof::withoutGlobalScopes()->create([
                'tenant_id' => (int) $store->tenant_id,
                'sales_order_id' => (int) $order->id,
                'payment_method' => $order->payment_method,
                'sender_name' => trim($validated['sender_name']),
                'sender_bank' => isset($validated['sender_bank']) ? trim((string) $validated['sender_bank']) : null,
                'transfer_amount' => isset($validated['transfer_amount']) ? (float) $validated['transfer_amount'] : (float) $order->grand_total,
                'file_path' => $path,
                'file_disk' => 'local',
                'original_filename' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
                'file_size_bytes' => $file->getSize(),
                'verification_status' => 'pending',
                'notes' => isset($validated['notes']) ? trim((string) $validated['notes']) : null,
            ]);

            $nextPaymentStatus = in_array($order->payment_status, ['unpaid', 'pending_verification', 'failed', ''], true)
                ? 'pending_verification'
                : $order->payment_status;

            DB::table('sales_orders')
                ->where('id', $order->id)
                ->update([
                    'payment_status' => $nextPaymentStatus,
                    'notes' => $mergedNotes,
                    'updated_at' => now(),
                ]);

            return $proof;
        });

        return ApiResponse::success([
            'order_number' => $order->order_number,
            'proof_uploaded' => true,
            'payment_status' => in_array($order->payment_status, ['unpaid', 'pending_verification', 'failed', ''], true)
                ? 'pending_verification'
                : $order->payment_status,
            'sender_name' => $proofRecord->sender_name,
            'proof' => [
                'id' => $proofRecord->id,
                'payment_method' => $proofRecord->payment_method,
                'sender_name' => $proofRecord->sender_name,
                'sender_bank' => $proofRecord->sender_bank,
                'transfer_amount' => (float) $proofRecord->transfer_amount,
                'original_filename' => $proofRecord->original_filename,
                'verification_status' => $proofRecord->verification_status,
                'notes' => $proofRecord->notes,
                'created_at' => $proofRecord->created_at,
            ],
        ], 'Bukti pembayaran berhasil diunggah dan menunggu verifikasi kasir/admin toko.');
    }

    /**
     * Lacak status pengiriman publik via Nomor Resi (hasil scan QR label pengiriman).
     * Hanya menampilkan status & timeline tanpa PII/isi belanja, dan aktif hingga selesai + 15 hari.
     * GET /api/v2/omnichannel/public/store/{slug}/track/{trackingNumber}
     */
    public function trackByWaybill(Request $request, string $slug, string $trackingNumber): JsonResponse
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

        $cleanWaybill = trim($trackingNumber);
        if ($cleanWaybill === '' || strlen($cleanWaybill) > 100) {
            return ApiResponse::error('Nomor Resi Tidak Valid', 'Nomor resi tidak valid.', 422, 'ERR_INVALID_WAYBILL');
        }

        $shipment = DB::table('shipments as s')
            ->join('order_fulfillments as f', 'f.id', '=', 's.order_fulfillment_id')
            ->join('sales_orders as o', 'o.id', '=', 'f.sales_order_id')
            ->where('s.tenant_id', $store->tenant_id)
            ->where('s.waybill_number', $cleanWaybill)
            ->whereNull('o.deleted_at')
            ->select([
                'o.id as order_id',
                'o.status',
                'o.customer_name',
                'o.shipping_city',
                'o.shipping_service_name',
                'o.sales_channel_account_id',
                'o.notes as order_notes',
                'o.created_at as order_created_at',
                'o.updated_at as order_updated_at',
                'f.packed_at',
                'f.shipped_at',
                's.waybill_number',
                's.shipped_date',
                's.delivered_date',
                's.notes as shipment_notes',
            ])
            ->first();

        if (!$shipment) {
            $fallbackOrder = DB::table('sales_orders')
                ->where('tenant_id', $store->tenant_id)
                ->whereNull('deleted_at')
                ->where('notes', 'like', '%Resi: ' . $cleanWaybill . '%')
                ->orderByDesc('id')
                ->first();

            if ($fallbackOrder) {
                $shipment = (object) [
                    'order_id' => $fallbackOrder->id,
                    'status' => $fallbackOrder->status,
                    'customer_name' => $fallbackOrder->customer_name,
                    'shipping_city' => $fallbackOrder->shipping_city,
                    'shipping_service_name' => $fallbackOrder->shipping_service_name,
                    'sales_channel_account_id' => $fallbackOrder->sales_channel_account_id,
                    'order_notes' => $fallbackOrder->notes,
                    'order_created_at' => $fallbackOrder->created_at,
                    'order_updated_at' => $fallbackOrder->updated_at,
                    'packed_at' => null,
                    'shipped_at' => null,
                    'waybill_number' => $cleanWaybill,
                    'shipped_date' => null,
                    'delivered_date' => null,
                    'shipment_notes' => null,
                ];
            }
        }

        if (!$shipment) {
            return ApiResponse::error('Resi Tidak Ditemukan', 'Nomor resi tidak ditemukan pada toko ini.', 404, 'ERR_WAYBILL_NOT_FOUND');
        }

        $status = (string) $shipment->status;
        $expiresAt = null;
        if (in_array($status, ['delivered', 'cancelled'], true)) {
            $completedRaw = $shipment->delivered_date ?: $shipment->order_updated_at ?: $shipment->order_created_at;
            $completedAt = \Carbon\Carbon::parse($completedRaw);
            $expiresAt = $completedAt->copy()->addDays(15);
            if (now()->greaterThan($expiresAt)) {
                return ApiResponse::error(
                    'Masa Aktif Pelacakan Berakhir',
                    'Masa aktif pelacakan resi ini telah berakhir (lebih dari 15 hari setelah pengiriman selesai).',
                    410,
                    'ERR_TRACKING_EXPIRED'
                );
            }
        }

        $courierName = trim((string) ($shipment->shipping_service_name ?? ''));
        if (preg_match('/Pengiriman:\s*([^|(]+?)\s*\(Resi:/i', (string) ($shipment->order_notes ?? ''), $m)) {
            $courierName = trim((string) $m[1]);
        } elseif (preg_match('/Kurir:\s*(.+)$/i', (string) ($shipment->shipment_notes ?? ''), $m)) {
            $courierName = trim((string) $m[1]);
        }
        if ($courierName === '') {
            $courierName = 'Kurir Toko';
        }

        $channelName = 'Storefront';
        if (!empty($shipment->sales_channel_account_id)) {
            $ch = DB::table('sales_channel_accounts as a')
                ->join('sales_channels as c', 'c.id', '=', 'a.sales_channel_id')
                ->where('a.id', $shipment->sales_channel_account_id)
                ->value('c.name');
            if ($ch) {
                $channelName = (string) $ch;
            }
        }

        $statusLabels = [
            'pending' => 'Menunggu Konfirmasi',
            'confirmed' => 'Dikonfirmasi',
            'processing' => 'Sedang Dipacking',
            'shipped' => 'Dalam Pengiriman',
            'delivered' => 'Telah Diterima (Selesai)',
            'cancelled' => 'Dibatalkan',
        ];

        $maskedName = collect(preg_split('/\s+/', trim((string) ($shipment->customer_name ?? 'Pelanggan'))) ?: [])
            ->filter()
            ->map(fn ($part) => mb_substr($part, 0, 1) . str_repeat('*', max(2, mb_strlen($part) - 1)))
            ->implode(' ');

        return ApiResponse::success([
            'store' => [
                'name' => $store->name,
                'slug' => $store->slug,
                'logo_url' => $store->logo_url,
                'primary_color' => $store->primary_color ?: '#0D9488',
            ],
            'tracking_number' => $shipment->waybill_number,
            'courier_name' => $courierName,
            'channel_name' => $channelName,
            'status' => $status,
            'status_label' => $statusLabels[$status] ?? ucfirst($status),
            'recipient_masked' => $maskedName ?: 'P***',
            'shipping_city' => $shipment->shipping_city ?: null,
            'timeline' => [
                'created_at' => $shipment->order_created_at,
                'packed_at' => $shipment->packed_at,
                'shipped_at' => $shipment->shipped_date ?: $shipment->shipped_at,
                'delivered_at' => $shipment->delivered_date ?: ($status === 'delivered' ? $shipment->order_updated_at : null),
            ],
            'expires_at' => $expiresAt?->toIso8601String(),
        ], 'Status pengiriman berhasil dimuat.');
    }

    private function hasValidProofMagicBytes(string|false $realPath): bool
    {
        if (!$realPath || !is_file($realPath)) {
            return false;
        }
        $fh = @fopen($realPath, 'rb');
        if (!$fh) {
            return false;
        }
        $header = (string) fread($fh, 12);
        fclose($fh);

        // JPEG: FF D8 FF
        if (str_starts_with($header, "\xFF\xD8\xFF")) {
            return @getimagesize($realPath) !== false;
        }
        // PNG: 89 50 4E 47 0D 0A 1A 0A
        if (str_starts_with($header, "\x89PNG\r\n\x1A\n")) {
            return @getimagesize($realPath) !== false;
        }
        // PDF: %PDF-
        if (str_starts_with($header, '%PDF-')) {
            return true;
        }

        return false;
    }
}
