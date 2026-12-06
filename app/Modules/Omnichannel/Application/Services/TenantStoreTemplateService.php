<?php

namespace App\Modules\Omnichannel\Application\Services;

use App\Modules\Catalog\Application\Services\PricingEngineService;
use App\Modules\Omnichannel\Application\Templates\StoreTemplateRegistry;
use App\Modules\Omnichannel\Domain\Models\OnlineStore;
use App\Modules\Omnichannel\Domain\Models\SalesChannel;
use App\Modules\Platform\Application\Services\StoreTemplateCatalogService;
use App\Modules\Platform\Domain\Models\StoreTemplateCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TenantStoreTemplateService
{
    public function __construct(
        protected StoreTemplateRegistry $registry,
        protected StoreTemplateCatalogService $catalogService,
        protected PricingEngineService $pricingEngine
    ) {
    }

    /**
     * Get available catalog templates + current store template & customization for the tenant.
     */
    public function getStoreTemplatesForTenant(int $tenantId): array
    {
        $store = $this->resolveOrCreateStore($tenantId);
        $this->catalogService->syncWithRegistry();

        $definitions = $this->registry->definitions();
        $catalogRows = StoreTemplateCatalog::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->keyBy('template_key');

        $resolved = $this->registry->resolveForStore($store);
        $resolvedCustom = $this->registry->resolveCustomization($store, $resolved['metadata']);

        $currentCatalogRow = $catalogRows->get($resolved['requested_key']);
        $isCatalogAvailable = $currentCatalogRow ? (bool) $currentCatalogRow->is_available : false;

        // Only expose templates that are BOTH available in catalog AND registered in Developer Registry
        $availableCatalog = [];
        foreach ($catalogRows as $row) {
            if (!$row->is_available) {
                continue;
            }
            $def = $definitions[$row->template_key] ?? null;
            if (!$def) {
                continue;
            }
            $availableCatalog[] = [
                'template_key' => $row->template_key,
                'name' => $def['name'],
                'description' => $def['description'],
                'marketing_description' => $row->marketing_description ?: $def['description'],
                'version' => $def['version'],
                'catalog_category' => $row->catalog_category,
                'badge_label' => $row->badge_label,
                'is_featured' => (bool) $row->is_featured,
                'sort_order' => (int) $row->sort_order,
                'thumbnail_url' => $row->thumbnail_url,
                'preview_images' => is_array($row->preview_images) ? $row->preview_images : [],
                'supported_features' => $def['supported_features'] ?? [],
                'default_configuration' => $def['default_configuration'] ?? [],
                'customizable_fields' => $def['customizable_fields'] ?? [],
                'is_active_for_store' => $resolved['resolved_key'] === $row->template_key,
            ];
        }

        return [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'slug' => $store->slug,
                'is_published' => (bool) $store->is_published,
            ],
            'current' => [
                'template_key' => $resolved['resolved_key'],
                'template_version' => $resolved['resolved_version'],
                'requested_key' => $resolved['requested_key'],
                'requested_version' => $resolved['requested_version'],
                'is_fallback' => $resolved['is_fallback'],
                'fallback_reason' => $resolved['fallback_reason'],
                'in_registry' => $this->registry->has($resolved['requested_key']),
                'is_catalog_available' => $isCatalogAvailable,
                'name' => $resolved['metadata']['name'],
                'description' => $resolved['metadata']['description'],
                'supported_features' => $resolved['metadata']['supported_features'] ?? [],
                'default_configuration' => $resolved['metadata']['default_configuration'] ?? [],
                'customizable_fields' => $resolved['metadata']['customizable_fields'] ?? [],
                'customization' => $resolvedCustom,
            ],
            'catalog' => $availableCatalog,
        ];
    }

    /**
     * Select an available template from the catalog for the tenant's OnlineStore.
     */
    public function selectTemplate(int $tenantId, string $templateKey): array
    {
        $key = trim($templateKey);
        if (!$this->registry->has($key)) {
            throw ValidationException::withMessages([
                'template_key' => ["Template '{$key}' tidak terdaftar di Developer Template Registry."],
            ]);
        }

        $this->catalogService->syncWithRegistry();
        $catalog = StoreTemplateCatalog::query()->where('template_key', $key)->first();
        if (!$catalog || !$catalog->is_available) {
            throw ValidationException::withMessages([
                'template_key' => ["Template '{$key}' saat ini tidak tersedia untuk dipilih."],
            ]);
        }

        $def = $this->registry->get($key);

        DB::transaction(function () use ($tenantId, $key, $def) {
            $store = $this->resolveOrCreateStore($tenantId);
            $store->update([
                'template_key' => $key,
                'template_version' => $def['version'],
                'template_customization' => $def['default_configuration'] ?? [],
            ]);
        });

        return $this->getStoreTemplatesForTenant($tenantId);
    }

    /**
     * Validate and save tenant presentation customization against the active template's schema.
     */
    public function updateCustomization(int $tenantId, array $customizationInput): array
    {
        $store = $this->resolveOrCreateStore($tenantId);
        $resolved = $this->registry->resolveForStore($store);

        if (!$this->registry->has($resolved['requested_key'])) {
            throw ValidationException::withMessages([
                'template_key' => ['Template yang terpasang tidak lagi terdaftar di registry. Silakan pilih template lain yang tersedia.'],
            ]);
        }

        $validated = $this->registry->validateCustomizationInput(
            $resolved['resolved_key'],
            $customizationInput
        );

        DB::transaction(function () use ($store, $resolved, $validated) {
            $store->update([
                'template_version' => $resolved['resolved_version'],
                'template_customization' => $validated,
            ]);
        });

        return $this->getStoreTemplatesForTenant($tenantId);
    }

    /**
     * Build an isolated, read-only preview bundle using the logged-in tenant's own store & catalog.
     * Never modifies store configuration or creates orders/reservations.
     */
    public function buildTenantPreviewBundle(int $tenantId, ?string $templateKey = null, ?array $draftCustomization = null): array
    {
        $store = $this->resolveOrCreateStore($tenantId);
        $tenant = DB::table('tenants')->where('id', $tenantId)->first();

        $targetKey = $templateKey !== null && trim($templateKey) !== ''
            ? trim($templateKey)
            : ($store->template_key ?: StoreTemplateRegistry::FALLBACK_TEMPLATE_KEY);

        if (!$this->registry->has($targetKey)) {
            throw ValidationException::withMessages([
                'template_key' => ["Template '{$targetKey}' tidak terdaftar di Developer Template Registry."],
            ]);
        }

        // If previewing a different template than currently active, verify it is available in catalog
        if ($targetKey !== $store->template_key) {
            $this->catalogService->syncWithRegistry();
            $cat = StoreTemplateCatalog::query()->where('template_key', $targetKey)->first();
            if (!$cat || !$cat->is_available) {
                throw ValidationException::withMessages([
                    'template_key' => ["Template '{$targetKey}' tidak tersedia di katalog."],
                ]);
            }
        }

        $def = $this->registry->get($targetKey);
        $customization = $draftCustomization !== null
            ? $this->registry->validateCustomizationInput($targetKey, $draftCustomization)
            : ($targetKey === $store->template_key
                ? $this->registry->resolveCustomization($store, $def)
                : ($def['default_configuration'] ?? []));

        // Fetch tenant's own products (up to 12 for crisp preview)
        $products = DB::table('product_variants as pv')
            ->join('products as p', 'pv.product_id', '=', 'p.id')
            ->leftJoin('product_categories as pc', 'p.product_category_id', '=', 'pc.id')
            ->leftJoin('units as u', 'pv.base_unit_id', '=', 'u.id')
            ->where('p.tenant_id', $tenantId)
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
                DB::raw("COALESCE(pc.name, 'Umum') as category"),
                DB::raw("COALESCE(u.unit_symbol, 'PCS') as unit_symbol")
            )
            ->orderBy('p.product_name')
            ->limit(12)
            ->get()
            ->map(function ($item) use ($tenantId) {
                $resolved = $this->pricingEngine->resolvePrice(
                    tenantId: $tenantId,
                    productVariantId: (int) $item->product_variant_id,
                    unitId: $item->base_unit_id ? (int) $item->base_unit_id : null,
                    quantity: 1.0
                );
                $item->price = (int) round((float) $resolved['unit_price']);
                $item->stock_available = 25;
                unset($item->base_unit_id);
                return $item;
            })
            ->values();

        if ($products->isEmpty()) {
            $products = collect([
                [
                    'product_variant_id' => 9001,
                    'product_id' => 9001,
                    'product_name' => 'Produk Contoh Toko Anda',
                    'image_url' => null,
                    'variant_name' => 'Reguler',
                    'sku' => 'PREVIEW-001',
                    'price' => 25000,
                    'stock_available' => 20,
                    'category' => 'Umum',
                    'unit_symbol' => 'PCS',
                ],
            ]);
        }

        $categories = $products->pluck('category')->unique()->values();

        return [
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'slug' => $store->slug,
                'tagline' => $store->tagline,
                'description' => $store->description,
                'primary_color' => $customization['primary_color'] ?? ($store->primary_color ?: '#0D9488'),
                'logo_url' => $customization['logo_url'] ?? $store->logo_url,
                'phone' => $tenant->phone ?? null,
                'address' => $tenant->address ?? null,
            ],
            'template' => [
                'key' => $def['key'],
                'version' => $def['version'],
                'is_fallback' => false,
                'name' => $def['name'],
                'category' => $def['category'],
                'supported_features' => $def['supported_features'] ?? [],
            ],
            'customization' => $customization,
            'settings' => [
                'pickup_in_store_enabled' => true,
                'delivery_enabled' => true,
                'min_order_amount' => 0,
                'reservation_ttl_minutes' => 30,
                'warehouse_name' => 'Gudang Utama',
                'warehouse_address' => $tenant->address ?? null,
            ],
            'categories' => $categories,
            'products' => $products,
        ];
    }

    private function resolveOrCreateStore(int $tenantId): OnlineStore
    {
        $store = OnlineStore::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->first();

        if ($store) {
            return $store;
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        $storeName = $tenant->name ?? 'Toko SalamPOS Online';
        $slug = \Illuminate\Support\Str::slug($tenant->slug ?? $storeName) ?: 'toko-' . $tenantId;

        return OnlineStore::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'name' => $storeName,
            'slug' => $slug,
            'domain' => $slug . '.' . config('app.base_domain', 'salampos.my.id'),
            'tagline' => 'Belanja Mudah, Cepat & Amanah',
            'description' => 'Melayani pengambilan di toko maupun pengiriman cepat.',
            'primary_color' => '#0D9488',
            'template_key' => 'default',
            'template_version' => '1.0.0',
            'is_published' => true,
        ]);
    }
}
