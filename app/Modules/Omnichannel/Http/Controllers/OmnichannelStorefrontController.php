<?php

namespace App\Modules\Omnichannel\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Omnichannel\Application\Services\TenantStoreTemplateService;
use App\Modules\Omnichannel\Domain\Models\OnlineStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mengelola profil toko online (webstore), visibilitas katalog webstore,
 * serta pemilihan dan personalisasi template storefront tenant.
 */
class OmnichannelStorefrontController extends Controller
{
    public function __construct(
        protected TenantStoreTemplateService $templateService
    ) {}

    public function getStore(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $store = OnlineStore::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->first();

        if (!$store) {
            $tenant = DB::table('tenants')->where('id', $tenantId)->first();
            $opMeta = DB::table('tenant_settings')
                ->where('tenant_id', $tenantId)
                ->where('setting_key', 'store_operational_settings')
                ->first();
            $opDecoded = $opMeta && !empty($opMeta->setting_value)
                ? json_decode((string) $opMeta->setting_value, true)
                : [];

            $storeName = $tenant->name ?? 'Toko SalamPOS Online';
            $slug = Str::slug($tenant->slug ?? $storeName) ?: 'toko-' . $tenantId;
            $tagline = $opDecoded['slogan'] ?? 'Belanja Mudah, Cepat & Amanah';

            $store = OnlineStore::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'name' => $storeName,
                'slug' => $slug,
                'domain' => $slug . '.' . config('app.base_domain', 'salampos.my.id'),
                'tagline' => $tagline,
                'description' => 'Melayani pengambilan di toko maupun pengiriman cepat.',
                'primary_color' => '#0D9488',
                'is_published' => true,
            ]);
        }

        return ApiResponse::success($store, 'Profil toko online tenant.');
    }

    public function updateStore(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9-]+$/'],
            'tagline' => 'nullable|string|max:200',
            'description' => 'nullable|string',
            'primary_color' => 'nullable|string|max:20',
            'is_published' => 'boolean',
        ]);

        $normalizedSlug = strtolower(trim($validated['slug']));
        $reservedSlugs = config('app.reserved_subdomains', ['www', 'api', 'app', 'console', 'toko']);
        if (in_array($normalizedSlug, $reservedSlugs, true)) {
            return ApiResponse::error(
                title: 'Slug Tidak Tersedia',
                message: "Subdomain '{$normalizedSlug}' dicadangkan oleh sistem. Gunakan nama slug toko yang lain.",
                statusCode: 422,
                errorCode: 'ERR_RESERVED_SUBDOMAIN'
            );
        }

        $store = OnlineStore::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->first();

        $duplicateSlug = OnlineStore::withoutGlobalScopes()
            ->where('slug', $normalizedSlug)
            ->when($store, fn ($q) => $q->where('id', '!=', $store->id))
            ->exists();

        if ($duplicateSlug) {
            return ApiResponse::error(
                title: 'Slug Sudah Digunakan',
                message: "Subdomain '{$normalizedSlug}' sudah digunakan oleh toko lain.",
                statusCode: 422,
                errorCode: 'ERR_DUPLICATE_SLUG'
            );
        }

        $validated['slug'] = $normalizedSlug;
        $validated['domain'] = $normalizedSlug . '.' . config('app.base_domain', 'salampos.my.id');

        if (!$store) {
            $store = OnlineStore::withoutGlobalScopes()->create(array_merge($validated, ['tenant_id' => $tenantId]));
        } else {
            $store->update($validated);
        }

        return ApiResponse::success($store, 'Profil toko online berhasil diperbarui.');
    }

    /**
     * Daftar & Konfigurasi Visibilitas Produk Webstore vs Khusus Offline
     * GET /api/v2/omnichannel/webstore-catalog
     */
    public function getWebstoreCatalog(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $config = $this->readWebstoreCatalogConfig($tenantId);

        $products = DB::table('product_variants as pv')
            ->join('products as p', 'pv.product_id', '=', 'p.id')
            ->leftJoin('product_categories as pc', 'p.product_category_id', '=', 'pc.id')
            ->leftJoin('price_list_items as pli', function ($join) {
                $join->on('pli.product_variant_id', '=', 'pv.id')
                    ->where('pli.min_quantity', '<=', 1);
            })
            ->where('p.tenant_id', $tenantId)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->select(
                'pv.id as product_variant_id',
                'p.product_name',
                'pv.variant_name',
                'pv.sku',
                DB::raw("COALESCE(pc.name, 'Umum') as category"),
                DB::raw('COALESCE(pli.unit_price, 0) as price')
            )
            ->orderBy('p.product_name')
            ->get()
            ->unique('product_variant_id')
            ->map(function ($item) {
                $item->price = (float) $item->price;
                return $item;
            })
            ->values();

        return ApiResponse::success([
            'visibility_mode' => $config['visibility_mode'],
            'excluded_variant_ids' => $config['excluded_variant_ids'],
            'included_variant_ids' => $config['included_variant_ids'],
            'products' => $products,
        ], 'Konfigurasi katalog webstore berhasil dimuat.');
    }

    /**
     * Simpan Konfigurasi Visibilitas Produk Webstore
     * POST /api/v2/omnichannel/webstore-catalog
     */
    public function saveWebstoreCatalog(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'visibility_mode' => 'required|in:all_except_excluded,selected_only',
            'excluded_variant_ids' => 'array',
            'excluded_variant_ids.*' => 'integer',
            'included_variant_ids' => 'array',
            'included_variant_ids.*' => 'integer',
        ]);

        $payload = [
            'visibility_mode' => $validated['visibility_mode'],
            'excluded_variant_ids' => array_values(array_unique(array_map('intval', $validated['excluded_variant_ids'] ?? []))),
            'included_variant_ids' => array_values(array_unique(array_map('intval', $validated['included_variant_ids'] ?? []))),
        ];

        DB::table('tenant_settings')->updateOrInsert(
            ['tenant_id' => $tenantId, 'setting_key' => 'omnichannel_webstore_catalog'],
            [
                'setting_value' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'setting_type' => 'json',
                'is_encrypted' => false,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return ApiResponse::success($payload, 'Daftar produk webstore berhasil disimpan.');
    }

    public function getStoreTemplates(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        return ApiResponse::success(
            $this->templateService->getStoreTemplatesForTenant($tenantId),
            'Daftar template toko online berhasil diambil.'
        );
    }

    public function selectStoreTemplate(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'template_key' => ['required', 'string', 'max:64'],
        ]);

        $data = $this->templateService->selectTemplate($tenantId, $validated['template_key']);

        return ApiResponse::success($data, 'Template storefront berhasil diterapkan.');
    }

    public function updateStoreTemplateCustomization(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'customization' => ['required', 'array'],
        ]);

        $data = $this->templateService->updateCustomization($tenantId, $validated['customization']);

        return ApiResponse::success($data, 'Personalisasi tampilan toko berhasil disimpan.');
    }

    public function previewStoreTemplate(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'template_key' => ['nullable', 'string', 'max:64'],
            'customization' => ['nullable', 'array'],
        ]);

        $bundle = $this->templateService->buildTenantPreviewBundle(
            tenantId: $tenantId,
            templateKey: $validated['template_key'] ?? null,
            draftCustomization: $validated['customization'] ?? null
        );

        return ApiResponse::success($bundle, 'Preview tampilan toko berhasil disiapkan.');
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

    private function resolveTenantId(Request $request): int
    {
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }
        if ($user && !$user->canAccessTenant($tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke tenant ini.');
        }
        return $tenantId;
    }
}
