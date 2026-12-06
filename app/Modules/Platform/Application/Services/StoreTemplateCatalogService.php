<?php

namespace App\Modules\Platform\Application\Services;

use App\Modules\Omnichannel\Application\Templates\StoreTemplateRegistry;
use App\Modules\Omnichannel\Domain\Models\OnlineStore;
use App\Modules\Platform\Domain\Models\StoreTemplateCatalog;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StoreTemplateCatalogService
{
    public function __construct(
        protected StoreTemplateRegistry $registry
    ) {
    }

    /**
     * Ensure every template registered in StoreTemplateRegistry has a catalog record,
     * without overwriting existing administrative edits or deleting orphaned entries.
     */
    public function syncWithRegistry(?int $userId = null, ?Request $request = null): array
    {
        $definitions = $this->registry->definitions();
        $createdKeys = [];

        $order = 10;
        foreach ($definitions as $key => $def) {
            $existing = StoreTemplateCatalog::query()->where('template_key', $key)->first();
            if (!$existing) {
                StoreTemplateCatalog::query()->create([
                    'template_key' => $key,
                    'is_available' => true,
                    'is_featured' => $key === StoreTemplateRegistry::FALLBACK_TEMPLATE_KEY,
                    'sort_order' => $order,
                    'catalog_category' => (string) ($def['category'] ?? 'general'),
                    'marketing_description' => (string) ($def['description'] ?? ''),
                    'updated_by' => $userId,
                ]);
                $createdKeys[] = $key;
            }
            $order += 10;
        }

        if ($request && !empty($createdKeys)) {
            TenantAuditLogger::logPlatform(
                request: $request,
                tenantId: 1,
                action: 'store_template_catalog.synced',
                description: 'Sinkronisasi registry template ke katalog: ' . implode(', ', $createdKeys),
                severity: 'info',
                subjectType: 'store_template_catalog',
                subjectId: 0
            );
        }

        return [
            'synced_new_keys' => $createdKeys,
            'total_registry' => count($definitions),
        ];
    }

    /**
     * List catalog entries merged with live developer registry metadata.
     */
    public function listCatalog(array $filters = []): array
    {
        $this->syncWithRegistry();

        $definitions = $this->registry->definitions();
        $tenantCounts = OnlineStore::withoutGlobalScopes()
            ->select('template_key', DB::raw('COUNT(*) as total'))
            ->groupBy('template_key')
            ->pluck('total', 'template_key')
            ->all();

        $rows = StoreTemplateCatalog::query()->get();

        $items = $rows->map(function (StoreTemplateCatalog $row) use ($definitions, $tenantCounts) {
            $reg = $definitions[$row->template_key] ?? null;
            $inRegistry = $reg !== null;

            return [
                'id' => $row->id,
                'template_key' => $row->template_key,
                'name' => $inRegistry ? $reg['name'] : "Template Tidak Dikenal ({$row->template_key})",
                'version' => $inRegistry ? $reg['version'] : '—',
                'supported_features' => $inRegistry ? ($reg['supported_features'] ?? []) : [],
                'registry_description' => $inRegistry ? ($reg['description'] ?? '') : '',
                'in_registry' => $inRegistry,
                'is_fallback_template' => $row->template_key === StoreTemplateRegistry::FALLBACK_TEMPLATE_KEY,
                'is_available' => (bool) $row->is_available,
                'is_featured' => (bool) $row->is_featured,
                'sort_order' => (int) $row->sort_order,
                'catalog_category' => $row->catalog_category,
                'badge_label' => $row->badge_label,
                'marketing_description' => $row->marketing_description ?: ($reg['description'] ?? ''),
                'thumbnail_url' => $row->thumbnail_url,
                'preview_images' => is_array($row->preview_images) ? $row->preview_images : [],
                'active_tenants_count' => (int) ($tenantCounts[$row->template_key] ?? 0),
                'updated_at' => $row->updated_at?->toIso8601String(),
            ];
        });

        // Search filter
        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        if ($search !== '') {
            $items = $items->filter(function ($item) use ($search) {
                return str_contains(strtolower($item['name']), $search)
                    || str_contains(strtolower($item['template_key']), $search)
                    || str_contains(strtolower((string) $item['marketing_description']), $search);
            });
        }

        // Category filter
        $category = trim((string) ($filters['category'] ?? ''));
        if ($category !== '' && $category !== 'all') {
            $items = $items->filter(fn ($item) => $item['catalog_category'] === $category);
        }

        // Status filter
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status === 'available') {
            $items = $items->filter(fn ($item) => $item['is_available'] && $item['in_registry']);
        } elseif ($status === 'unavailable') {
            $items = $items->filter(fn ($item) => !$item['is_available']);
        } elseif ($status === 'featured') {
            $items = $items->filter(fn ($item) => $item['is_featured']);
        } elseif ($status === 'orphaned') {
            $items = $items->filter(fn ($item) => !$item['in_registry']);
        }

        // Sorting
        $sortBy = (string) ($filters['sort_by'] ?? 'sort_order');
        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';

        $items = $items->sortBy(function ($item) use ($sortBy) {
            return match ($sortBy) {
                'name' => strtolower($item['name']),
                'updated_at' => $item['updated_at'] ?? '',
                'active_tenants_count' => $item['active_tenants_count'],
                default => $item['sort_order'],
            };
        }, SORT_REGULAR, $sortDir === 'desc')->values()->all();

        $categories = StoreTemplateCatalog::query()
            ->distinct()
            ->pluck('catalog_category')
            ->filter()
            ->values()
            ->all();

        return [
            'items' => $items,
            'categories' => $categories,
            'summary' => [
                'total' => $rows->count(),
                'available' => $rows->where('is_available', true)->count(),
                'featured' => $rows->where('is_featured', true)->count(),
                'orphaned' => $rows->filter(fn ($r) => !isset($definitions[$r->template_key]))->count(),
            ],
        ];
    }

    public function updateCatalog(string $templateKey, array $data, int $userId, Request $request): array
    {
        $catalog = $this->findCatalogOrFail($templateKey);

        $cleanDescription = isset($data['marketing_description'])
            ? Str::limit(trim(strip_tags((string) $data['marketing_description'])), 1000, '')
            : $catalog->marketing_description;

        $cleanCategory = isset($data['catalog_category'])
            ? Str::limit(trim(strip_tags((string) $data['catalog_category'])), 64, '')
            : $catalog->catalog_category;

        $cleanBadge = array_key_exists('badge_label', $data)
            ? ($data['badge_label'] !== null && trim((string) $data['badge_label']) !== ''
                ? Str::limit(trim(strip_tags((string) $data['badge_label'])), 60, '')
                : null)
            : $catalog->badge_label;

        $catalog->update([
            'catalog_category' => $cleanCategory ?: 'general',
            'badge_label' => $cleanBadge,
            'marketing_description' => $cleanDescription,
            'sort_order' => isset($data['sort_order']) ? max(1, (int) $data['sort_order']) : $catalog->sort_order,
            'updated_by' => $userId,
        ]);

        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: 1,
            action: 'store_template_catalog.updated',
            description: "Memperbarui info katalog template '{$templateKey}'",
            severity: 'info',
            subjectType: 'store_template_catalog',
            subjectId: $catalog->id
        );

        return $this->listCatalog();
    }

    public function toggleAvailability(string $templateKey, bool $isAvailable, int $userId, Request $request): array
    {
        $catalog = $this->findCatalogOrFail($templateKey);

        if ($isAvailable && !$this->registry->has($templateKey)) {
            throw ValidationException::withMessages([
                'template_key' => ["Template '{$templateKey}' tidak terdaftar di Developer Template Registry sehingga tidak dapat diaktifkan."],
            ]);
        }

        $catalog->update([
            'is_available' => $isAvailable,
            'updated_by' => $userId,
        ]);

        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: 1,
            action: 'store_template_catalog.availability_toggled',
            description: ($isAvailable ? 'Mengaktifkan' : 'Menonaktifkan') . " ketersediaan katalog template '{$templateKey}'",
            severity: 'important',
            subjectType: 'store_template_catalog',
            subjectId: $catalog->id
        );

        return $this->listCatalog();
    }

    public function toggleFeatured(string $templateKey, bool $isFeatured, int $userId, Request $request): array
    {
        $catalog = $this->findCatalogOrFail($templateKey);

        $catalog->update([
            'is_featured' => $isFeatured,
            'updated_by' => $userId,
        ]);

        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: 1,
            action: 'store_template_catalog.featured_toggled',
            description: ($isFeatured ? 'Menjadikan' : 'Menghapus status') . " unggulan untuk template '{$templateKey}'",
            severity: 'info',
            subjectType: 'store_template_catalog',
            subjectId: $catalog->id
        );

        return $this->listCatalog();
    }

    public function reorder(array $orderedKeys, int $userId, Request $request): array
    {
        DB::transaction(function () use ($orderedKeys, $userId) {
            $order = 10;
            foreach ($orderedKeys as $key) {
                $safeKey = $this->assertSafeKey((string) $key);
                StoreTemplateCatalog::query()
                    ->where('template_key', $safeKey)
                    ->update([
                        'sort_order' => $order,
                        'updated_by' => $userId,
                    ]);
                $order += 10;
            }
        });

        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: 1,
            action: 'store_template_catalog.reordered',
            description: 'Mengatur ulang urutan katalog store template',
            severity: 'info',
            subjectType: 'store_template_catalog',
            subjectId: 0
        );

        return $this->listCatalog();
    }

    public function uploadImage(string $templateKey, UploadedFile $file, string $type, int $userId, Request $request): array
    {
        $safeKey = $this->assertSafeKey($templateKey);
        $catalog = $this->findCatalogOrFail($safeKey);

        $storedPath = $file->store("platform/store-templates/{$safeKey}", 'public');
        $url = '/storage/' . ltrim($storedPath, '/');

        if ($type === 'thumbnail') {
            $catalog->update([
                'thumbnail_url' => $url,
                'updated_by' => $userId,
            ]);
        } else {
            $previews = is_array($catalog->preview_images) ? $catalog->preview_images : [];
            $previews[] = $url;
            $catalog->update([
                'preview_images' => array_values(array_slice($previews, -6)),
                'updated_by' => $userId,
            ]);
        }

        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: 1,
            action: 'store_template_catalog.media_uploaded',
            description: "Mengunggah {$type} untuk katalog template '{$safeKey}'",
            severity: 'info',
            subjectType: 'store_template_catalog',
            subjectId: $catalog->id
        );

        return $this->listCatalog();
    }

    public function removePreviewImage(string $templateKey, string $imageUrl, int $userId, Request $request): array
    {
        $catalog = $this->findCatalogOrFail($templateKey);
        $previews = is_array($catalog->preview_images) ? $catalog->preview_images : [];
        $filtered = array_values(array_filter($previews, fn ($u) => $u !== $imageUrl));

        $catalog->update([
            'preview_images' => $filtered,
            'updated_by' => $userId,
        ]);

        // Only delete physical file if it lives in this template's storage folder
        $prefix = "/storage/platform/store-templates/{$catalog->template_key}/";
        if (str_starts_with($imageUrl, $prefix)) {
            $relPath = substr($imageUrl, strlen('/storage/'));
            if (!str_contains($relPath, '..') && Storage::disk('public')->exists($relPath)) {
                Storage::disk('public')->delete($relPath);
            }
        }

        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: 1,
            action: 'store_template_catalog.media_removed',
            description: "Menghapus gambar preview untuk template '{$catalog->template_key}'",
            severity: 'info',
            subjectType: 'store_template_catalog',
            subjectId: $catalog->id
        );

        return $this->listCatalog();
    }

    /**
     * Build isolated demonstration storefront bundle for template preview.
     * Never queries or exposes any tenant data.
     */
    public function getPreviewData(string $templateKey): array
    {
        $safeKey = $this->assertSafeKey($templateKey);
        if (!$this->registry->has($safeKey)) {
            throw ValidationException::withMessages([
                'template_key' => ["Template '{$safeKey}' tidak terdaftar di Developer Template Registry."],
            ]);
        }

        $def = $this->registry->get($safeKey);

        return [
            'store' => [
                'id' => 0,
                'name' => 'Toko Contoh Nusantara (Preview)',
                'slug' => 'preview-demo',
                'tagline' => 'Etalase demonstrasi resmi untuk pratinjau template SalamPOS',
                'description' => 'Ini adalah data demonstrasi statis untuk meninjau tata letak template tanpa menyentuh data toko atau transaksi tenant.',
                'primary_color' => $def['default_configuration']['primary_color'] ?? '#0D9488',
                'logo_url' => null,
                'phone' => '0812-0000-0000',
                'address' => 'Jl. Contoh Merdeka No. 10, Jakarta',
            ],
            'template' => [
                'key' => $def['key'],
                'version' => $def['version'],
                'is_fallback' => false,
                'name' => $def['name'],
                'category' => $def['category'],
                'supported_features' => $def['supported_features'],
            ],
            'customization' => $def['default_configuration'],
            'settings' => [
                'pickup_in_store_enabled' => true,
                'delivery_enabled' => true,
                'min_order_amount' => 0,
                'reservation_ttl_minutes' => 30,
                'warehouse_name' => 'Gudang Demo Utama',
                'warehouse_address' => 'Jl. Contoh Merdeka No. 10, Jakarta',
            ],
            'categories' => ['Minuman', 'Makanan', 'Sembako'],
            'products' => [
                [
                    'product_variant_id' => 9001,
                    'product_id' => 9001,
                    'product_name' => 'Kopi Susu Gula Aren',
                    'image_url' => null,
                    'variant_name' => '250ml',
                    'sku' => 'DEMO-001',
                    'price' => 18000,
                    'stock_available' => 24,
                    'category' => 'Minuman',
                    'unit_symbol' => 'BTL',
                ],
                [
                    'product_variant_id' => 9002,
                    'product_id' => 9002,
                    'product_name' => 'Roti Bakar Cokelat Keju',
                    'image_url' => null,
                    'variant_name' => 'Reguler',
                    'sku' => 'DEMO-002',
                    'price' => 15000,
                    'stock_available' => 16,
                    'category' => 'Makanan',
                    'unit_symbol' => 'PCS',
                ],
                [
                    'product_variant_id' => 9003,
                    'product_id' => 9003,
                    'product_name' => 'Beras Pandan Wangi',
                    'image_url' => null,
                    'variant_name' => '5 Kg',
                    'sku' => 'DEMO-003',
                    'price' => 72500,
                    'stock_available' => 12,
                    'category' => 'Sembako',
                    'unit_symbol' => 'SAK',
                ],
                [
                    'product_variant_id' => 9004,
                    'product_id' => 9004,
                    'product_name' => 'Teh Tarik Dingin',
                    'image_url' => null,
                    'variant_name' => null,
                    'sku' => 'DEMO-004',
                    'price' => 12000,
                    'stock_available' => 0,
                    'category' => 'Minuman',
                    'unit_symbol' => 'CUP',
                ],
            ],
        ];
    }

    private function findCatalogOrFail(string $templateKey): StoreTemplateCatalog
    {
        $safeKey = $this->assertSafeKey($templateKey);
        $this->syncWithRegistry();

        $catalog = StoreTemplateCatalog::query()->where('template_key', $safeKey)->first();
        if (!$catalog) {
            throw ValidationException::withMessages([
                'template_key' => ["Template '{$safeKey}' tidak ditemukan di katalog maupun registry."],
            ]);
        }

        return $catalog;
    }

    private function assertSafeKey(string $key): string
    {
        $trimmed = trim($key);
        if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $trimmed) !== 1) {
            throw ValidationException::withMessages([
                'template_key' => ['Format key template tidak valid.'],
            ]);
        }
        return $trimmed;
    }
}
