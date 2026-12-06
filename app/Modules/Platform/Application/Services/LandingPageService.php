<?php

namespace App\Modules\Platform\Application\Services;

use App\Modules\Platform\Domain\Models\LandingPageMedia;
use App\Modules\Platform\Domain\Models\LandingPageSetting;
use App\Modules\Platform\Domain\Models\LandingPageVersion;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LandingPageService
{
    public const CACHE_KEY_PUBLISHED = 'platform:landing_page:published_v1';

    public function getPublicPayload(): array
    {
        $cached = Cache::remember(self::CACHE_KEY_PUBLISHED, now()->addMinutes(30), function () {
            $published = $this->findPublishedVersion();
            $seo = $this->getSeoSettingsMap();

            if (!$published) {
                return [
                    'source' => 'defaults',
                    'version' => [
                        'id' => null,
                        'version_number' => 1,
                        'status' => 'published',
                        'label' => 'Default Built-in',
                        'published_at' => null,
                    ],
                    'sections' => LandingPageDefaults::sections(),
                    'seo' => $seo,
                ];
            }

            return [
                'source' => 'database',
                'version' => [
                    'id' => $published->id,
                    'version_number' => $published->version_number,
                    'status' => $published->status,
                    'label' => $published->label,
                    'published_at' => $published->published_at?->toIso8601String(),
                ],
                'sections' => $this->normalizeSections($published->content ?? []),
                'seo' => $seo,
            ];
        });

        // Always attach live official subscription pricing & entitlements so prices never drift
        $cached['pricing_context'] = $this->getOfficialPricingContext();

        return $cached;
    }

    public function getAdminState(): array
    {
        $this->ensureBaselineSeeded();

        $published = $this->findPublishedVersion();
        $draft = LandingPageVersion::query()
            ->where('status', 'draft')
            ->orderByDesc('version_number')
            ->first();

        if (!$draft) {
            $draft = $published;
        }

        $versions = LandingPageVersion::query()
            ->orderByDesc('version_number')
            ->limit(25)
            ->get()
            ->map(fn (LandingPageVersion $v) => [
                'id' => $v->id,
                'version_number' => $v->version_number,
                'status' => $v->status,
                'label' => $v->label,
                'created_by' => $v->created_by,
                'published_by' => $v->published_by,
                'published_at' => $v->published_at?->toIso8601String(),
                'created_at' => $v->created_at?->toIso8601String(),
                'updated_at' => $v->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $referencedUrls = $this->collectAllReferencedMediaUrls();
        $seoMap = $this->getSeoSettingsMap();

        $media = LandingPageMedia::query()
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (LandingPageMedia $m) => [
                'id' => $m->id,
                'url' => $m->url,
                'original_name' => $m->original_name,
                'mime_type' => $m->mime_type,
                'size_bytes' => $m->size_bytes,
                'in_published_use' => in_array($m->url, $referencedUrls, true),
                'created_at' => $m->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'summary' => [
                'has_published' => (bool) $published,
                'published_version_id' => $published?->id,
                'published_version_number' => $published?->version_number,
                'published_at' => $published?->published_at?->toIso8601String(),
                'draft_version_id' => $draft?->id,
                'draft_version_number' => $draft?->version_number,
                'draft_status' => $draft?->status ?? 'draft',
                'draft_updated_at' => $draft?->updated_at?->toIso8601String(),
            ],
            'draft' => [
                'id' => $draft?->id,
                'version_number' => $draft?->version_number ?? 1,
                'status' => $draft?->status ?? 'draft',
                'label' => $draft?->label,
                'sections' => $this->normalizeSections($draft?->content ?? LandingPageDefaults::sections()),
            ],
            'seo' => $seoMap,
            'versions' => $versions,
            'media' => $media,
            'pricing_context' => $this->getOfficialPricingContext(),
        ];
    }

    public function saveDraft(array $sections, ?array $seo, ?string $label, int $userId, Request $request): array
    {
        $normalizedSections = $this->normalizeSections($sections);

        $result = DB::transaction(function () use ($normalizedSections, $seo, $label, $userId) {
            $this->ensureBaselineSeeded($userId);

            if ($seo !== null) {
                $this->upsertSeoSettings($seo, $userId);
            }

            $seoSnapshot = $this->getSeoSettingsMap();

            $draft = LandingPageVersion::query()
                ->where('status', 'draft')
                ->orderByDesc('version_number')
                ->first();

            if ($draft) {
                $draft->update([
                    'content' => $normalizedSections,
                    'seo_snapshot' => $seoSnapshot,
                    'label' => $label ?? $draft->label,
                    'created_by' => $draft->created_by ?? $userId,
                ]);
            } else {
                $nextVersion = ((int) LandingPageVersion::query()->max('version_number')) + 1;
                $draft = LandingPageVersion::query()->create([
                    'version_number' => $nextVersion,
                    'status' => 'draft',
                    'label' => $label ?: "Draft v{$nextVersion}",
                    'content' => $normalizedSections,
                    'seo_snapshot' => $seoSnapshot,
                    'created_by' => $userId,
                ]);
            }

            return $draft->fresh();
        });

        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: 1,
            action: 'landing_page.draft_saved',
            description: "Menyimpan draft landing page v{$result->version_number}",
            severity: 'info',
            subjectType: 'landing_page_version',
            subjectId: $result->id
        );

        return $this->getAdminState();
    }

    public function createPreviewToken(int $userId): array
    {
        $this->ensureBaselineSeeded($userId);
        $token = Str::random(48);
        $draft = LandingPageVersion::query()
            ->where('status', 'draft')
            ->orderByDesc('version_number')
            ->first() ?? $this->findPublishedVersion();

        $payload = [
            'source' => 'preview',
            'version' => [
                'id' => $draft?->id,
                'version_number' => $draft?->version_number ?? 1,
                'status' => $draft?->status ?? 'draft',
                'label' => $draft?->label ?? 'Preview Draft',
                'published_at' => $draft?->published_at?->toIso8601String(),
            ],
            'sections' => $this->normalizeSections($draft?->content ?? LandingPageDefaults::sections()),
            'seo' => $draft?->seo_snapshot ?? $this->getSeoSettingsMap(),
            'pricing_context' => $this->getOfficialPricingContext(),
        ];

        Cache::put("platform:landing_preview:{$token}", $payload, now()->addMinutes(30));

        return [
            'token' => $token,
            'expires_in_seconds' => 1800,
        ];
    }

    public function getPreviewByToken(string $token): ?array
    {
        if (strlen($token) < 32) {
            return null;
        }
        $payload = Cache::get("platform:landing_preview:{$token}");
        if (!is_array($payload)) {
            return null;
        }
        $payload['pricing_context'] = $this->getOfficialPricingContext();
        return $payload;
    }

    public function publish(?int $versionId, ?string $label, int $userId, Request $request): array
    {
        $published = DB::transaction(function () use ($versionId, $label, $userId) {
            $this->ensureBaselineSeeded($userId);

            $target = $versionId
                ? LandingPageVersion::query()->findOrFail($versionId)
                : LandingPageVersion::query()->where('status', 'draft')->orderByDesc('version_number')->first();

            if (!$target) {
                $target = $this->findPublishedVersion();
            }

            if (!$target) {
                throw ValidationException::withMessages([
                    'version_id' => ['Tidak ada versi landing page yang siap dipublikasikan.'],
                ]);
            }

            LandingPageVersion::query()
                ->where('status', 'published')
                ->where('id', '!=', $target->id)
                ->update(['status' => 'archived']);

            $seoMap = $this->getSeoSettingsMap();

            $target->update([
                'status' => 'published',
                'label' => $label ?: $target->label ?: "Release v{$target->version_number}",
                'seo_snapshot' => $seoMap,
                'published_by' => $userId,
                'published_at' => now(),
            ]);

            LandingPageSetting::query()->update([
                'published_version_id' => $target->id,
                'updated_by' => $userId,
            ]);

            return $target->fresh();
        });

        Cache::forget(self::CACHE_KEY_PUBLISHED);

        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: 1,
            action: 'landing_page.published',
            description: "Mempublikasikan landing page versi v{$published->version_number}",
            severity: 'important',
            subjectType: 'landing_page_version',
            subjectId: $published->id
        );

        return $this->getAdminState();
    }

    public function rollback(int $targetVersionId, int $userId, Request $request): array
    {
        $restored = DB::transaction(function () use ($targetVersionId, $userId) {
            $target = LandingPageVersion::query()->findOrFail($targetVersionId);

            LandingPageVersion::query()
                ->where('status', 'published')
                ->where('id', '!=', $target->id)
                ->update(['status' => 'archived']);

            if (is_array($target->seo_snapshot) && !empty($target->seo_snapshot)) {
                $this->upsertSeoSettings($target->seo_snapshot, $userId);
            }

            $target->update([
                'status' => 'published',
                'published_by' => $userId,
                'published_at' => now(),
            ]);

            LandingPageSetting::query()->update([
                'published_version_id' => $target->id,
                'updated_by' => $userId,
            ]);

            return $target->fresh();
        });

        Cache::forget(self::CACHE_KEY_PUBLISHED);

        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: 1,
            action: 'landing_page.rollback',
            description: "Melakukan rollback landing page ke versi v{$restored->version_number}",
            severity: 'important',
            subjectType: 'landing_page_version',
            subjectId: $restored->id
        );

        return $this->getAdminState();
    }

    public function uploadMedia(UploadedFile $file, int $userId, Request $request): array
    {
        $disk = 'public';
        $storedPath = $file->store('platform/landing', $disk);
        $url = '/storage/' . ltrim($storedPath, '/');

        $media = LandingPageMedia::query()->create([
            'disk' => $disk,
            'path' => $storedPath,
            'url' => $url,
            'original_name' => Str::limit($file->getClientOriginalName(), 200, ''),
            'mime_type' => $file->getMimeType() ?: 'image/jpeg',
            'size_bytes' => (int) $file->getSize(),
            'uploaded_by' => $userId,
        ]);

        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: 1,
            action: 'landing_page.media_uploaded',
            description: "Mengunggah gambar landing page: {$media->original_name}",
            severity: 'info',
            subjectType: 'landing_page_media',
            subjectId: $media->id
        );

        return [
            'id' => $media->id,
            'url' => $media->url,
            'original_name' => $media->original_name,
            'mime_type' => $media->mime_type,
            'size_bytes' => $media->size_bytes,
            'in_published_use' => false,
            'created_at' => $media->created_at?->toIso8601String(),
        ];
    }

    public function deleteMedia(int $mediaId, int $userId, Request $request): void
    {
        $media = LandingPageMedia::query()->findOrFail($mediaId);
        $referencedUrls = $this->collectAllReferencedMediaUrls();
        $seoMap = $this->getSeoSettingsMap();

        if (in_array($media->url, $referencedUrls, true)) {
            throw ValidationException::withMessages([
                'media' => ['Gambar ini masih digunakan pada versi publikasi aktif, draft, atau riwayat versi landing page dan tidak dapat dihapus.'],
            ]);
        }

        if (Storage::disk($media->disk)->exists($media->path)) {
            Storage::disk($media->disk)->delete($media->path);
        }

        $name = $media->original_name;
        $media->delete();

        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: 1,
            action: 'landing_page.media_deleted',
            description: "Menghapus gambar landing page: {$name}",
            severity: 'info',
            subjectType: 'landing_page_media',
            subjectId: $mediaId
        );
    }

    public function getOfficialPricingContext(): array
    {
        $plans = [];
        $addons = [
            'branchMonthly' => 50000,
            'cashierMonthly' => 25000,
            'product500Monthly' => 20000,
        ];

        try {
            if (Schema::hasTable('subscription_plans')) {
                $dbPlans = DB::table('subscription_plans')
                    ->where('is_active', true)
                    ->where('code', '!=', 'FREE')
                    ->when(
                        Schema::hasColumn('subscription_plans', 'is_available_for_new'),
                        fn ($q) => $q->where('is_available_for_new', true)
                    )
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get();

                $planIds = $dbPlans->pluck('id')->all();

                $entitlementsByPlan = Schema::hasTable('plan_entitlements') && !empty($planIds)
                    ? DB::table('plan_entitlements')
                        ->whereIn('subscription_plan_id', $planIds)
                        ->get()
                        ->groupBy('subscription_plan_id')
                    : collect();

                $featuresByPlan = (Schema::hasTable('plan_features') && Schema::hasTable('features') && !empty($planIds))
                    ? DB::table('plan_features')
                        ->join('features', 'features.id', '=', 'plan_features.feature_id')
                        ->whereIn('plan_features.subscription_plan_id', $planIds)
                        ->where('plan_features.is_enabled', true)
                        ->orderBy('features.sort_order')
                        ->select('plan_features.subscription_plan_id', 'features.feature_key', 'features.name')
                        ->get()
                        ->groupBy('subscription_plan_id')
                    : collect();

                foreach ($dbPlans as $p) {
                    $entMap = ($entitlementsByPlan->get($p->id) ?? collect())
                        ->pluck('entitlement_value', 'entitlement_key')
                        ->all();

                    $featureNames = ($featuresByPlan->get($p->id) ?? collect())
                        ->pluck('name')
                        ->values()
                        ->all();

                    if (empty($featureNames) && !empty($entMap['features'])) {
                        $decoded = json_decode((string) $entMap['features'], true);
                        if (is_array($decoded)) {
                            $featureNames = array_values(array_filter($decoded, 'is_string'));
                        }
                    }

                    $plans[] = [
                        'id' => (int) $p->id,
                        'code' => strtoupper((string) $p->code),
                        'name' => (string) $p->name,
                        'description' => (string) ($p->description ?? ''),
                        'price_monthly' => (float) $p->price_monthly,
                        'price_yearly' => (float) $p->price_yearly,
                        'sort_order' => (int) ($p->sort_order ?? 0),
                        'limits' => [
                            'max_branches' => isset($entMap['max_branches']) ? (int) $entMap['max_branches'] : 1,
                            'max_cashiers' => isset($entMap['max_cashiers']) ? (int) $entMap['max_cashiers'] : 2,
                            'max_products' => isset($entMap['max_products']) ? (int) $entMap['max_products'] : 500,
                            'trial_days' => isset($entMap['trial_days']) ? (int) $entMap['trial_days'] : 14,
                        ],
                        'features' => $featureNames,
                    ];
                }
            }

            if (Schema::hasTable('addon_products')) {
                $capAddons = DB::table('addon_products')
                    ->where('is_active', true)
                    ->whereIn('addon_code', ['CAP-BRANCH', 'CAP-CASHIER', 'CAP-PRODUCT'])
                    ->pluck('price_monthly', 'addon_code');

                if (isset($capAddons['CAP-BRANCH'])) {
                    $addons['branchMonthly'] = (int) round((float) $capAddons['CAP-BRANCH']);
                }
                if (isset($capAddons['CAP-CASHIER'])) {
                    $addons['cashierMonthly'] = (int) round((float) $capAddons['CAP-CASHIER']);
                }
                if (isset($capAddons['CAP-PRODUCT'])) {
                    $addons['product500Monthly'] = (int) round((float) $capAddons['CAP-PRODUCT']);
                }
            }
        } catch (\Throwable) {
            // Safe fallback if tables are unavailable during bootstrap
        }

        return [
            'plans' => $plans,
            'addons' => $addons,
            'billing_tiers' => [
                ['months' => 1, 'discountPct' => 0, 'label' => ['id' => '1 Bulan', 'en' => '1 Month']],
                ['months' => 3, 'discountPct' => 5, 'label' => ['id' => '3 Bulan', 'en' => '3 Months']],
                ['months' => 6, 'discountPct' => 10, 'label' => ['id' => '6 Bulan', 'en' => '6 Months']],
                ['months' => 12, 'discountPct' => 20, 'label' => ['id' => '1 Tahun', 'en' => '1 Year']],
            ],
        ];
    }

    private function findPublishedVersion(): ?LandingPageVersion
    {
        if (!Schema::hasTable('landing_page_versions')) {
            return null;
        }

        $settingVersionId = Schema::hasTable('landing_page_settings')
            ? LandingPageSetting::query()->whereNotNull('published_version_id')->value('published_version_id')
            : null;

        if ($settingVersionId) {
            $v = LandingPageVersion::query()->find($settingVersionId);
            if ($v) {
                return $v;
            }
        }

        return LandingPageVersion::query()
            ->where('status', 'published')
            ->orderByDesc('published_at')
            ->orderByDesc('version_number')
            ->first();
    }

    private function ensureBaselineSeeded(?int $userId = null): void
    {
        if (LandingPageVersion::query()->count() === 0) {
            $defaultSeo = LandingPageDefaults::seo();
            $v1 = LandingPageVersion::query()->create([
                'version_number' => 1,
                'status' => 'published',
                'label' => 'Initial Baseline',
                'content' => LandingPageDefaults::sections(),
                'seo_snapshot' => $defaultSeo,
                'created_by' => $userId,
                'published_by' => $userId,
                'published_at' => now(),
            ]);

            $this->upsertSeoSettings($defaultSeo, $userId, $v1->id);
        } elseif (LandingPageSetting::query()->count() === 0) {
            $published = $this->findPublishedVersion();
            $this->upsertSeoSettings(LandingPageDefaults::seo(), $userId, $published?->id);
        }
    }

    private function getSeoSettingsMap(): array
    {
        $defaults = LandingPageDefaults::seo();
        if (!Schema::hasTable('landing_page_settings')) {
            return $defaults;
        }

        $rows = LandingPageSetting::query()->get()->keyBy('locale');
        foreach (['id', 'en'] as $loc) {
            if ($rows->has($loc)) {
                $r = $rows->get($loc);
                $defaults[$loc] = [
                    'locale' => $loc,
                    'page_title' => $r->page_title,
                    'meta_description' => $r->meta_description,
                    'meta_keywords' => $r->meta_keywords,
                    'og_title' => $r->og_title,
                    'og_description' => $r->og_description,
                    'og_image' => $r->og_image,
                ];
            }
        }

        return $defaults;
    }

    private function upsertSeoSettings(array $seo, ?int $userId, ?int $publishedVersionId = null): void
    {
        $defaults = LandingPageDefaults::seo();
        $existingPublishedId = $publishedVersionId
            ?? LandingPageSetting::query()->whereNotNull('published_version_id')->value('published_version_id');

        foreach (['id', 'en'] as $loc) {
            if (!isset($seo[$loc]) || !is_array($seo[$loc])) {
                continue;
            }
            $input = $seo[$loc];
            $def = $defaults[$loc];

            LandingPageSetting::query()->updateOrCreate(
                ['locale' => $loc],
                [
                    'page_title' => Str::limit(strip_tags((string) ($input['page_title'] ?? $def['page_title'])), 255, ''),
                    'meta_description' => Str::limit(strip_tags((string) ($input['meta_description'] ?? $def['meta_description'])), 500, ''),
                    'meta_keywords' => Str::limit(strip_tags((string) ($input['meta_keywords'] ?? $def['meta_keywords'])), 500, ''),
                    'og_title' => Str::limit(strip_tags((string) ($input['og_title'] ?? $def['og_title'])), 255, ''),
                    'og_description' => Str::limit(strip_tags((string) ($input['og_description'] ?? $def['og_description'])), 500, ''),
                    'og_image' => $this->sanitizeImageUrl($input['og_image'] ?? null),
                    'published_version_id' => $existingPublishedId,
                    'updated_by' => $userId,
                ]
            );
        }
    }

    private function normalizeSections(array $incoming): array
    {
        $defaultsByKey = collect(LandingPageDefaults::sections())->keyBy('section_key');
        $incomingByKey = collect($incoming)
            ->filter(fn ($item) => is_array($item) && !empty($item['section_key']))
            ->keyBy('section_key');

        $result = [];
        foreach (LandingPageDefaults::SECTION_KEYS as $idx => $key) {
            $def = $defaultsByKey->get($key);
            $inc = $incomingByKey->get($key);

            if (!$inc) {
                $result[] = $def;
                continue;
            }

            $mergedContent = $this->sanitizeDeep(
                array_replace_recursive($def['content'] ?? [], is_array($inc['content'] ?? null) ? $inc['content'] : [])
            );

            // Preserve arrays cleanly (array_replace_recursive can leave extra items if incoming is shorter)
            foreach (['id', 'en'] as $loc) {
                if (isset($inc['content'][$loc]['items']) && is_array($inc['content'][$loc]['items'])) {
                    $mergedContent[$loc]['items'] = $this->sanitizeDeep($inc['content'][$loc]['items']);
                }
                if (isset($inc['content'][$loc]['modes']) && is_array($inc['content'][$loc]['modes'])) {
                    $mergedContent[$loc]['modes'] = $this->sanitizeDeep($inc['content'][$loc]['modes']);
                }
            }

            $result[] = [
                'section_key' => $key,
                'enabled' => array_key_exists('enabled', $inc) ? (bool) $inc['enabled'] : (bool) $def['enabled'],
                'order' => isset($inc['order']) ? (int) $inc['order'] : ($idx + 1),
                'content' => $mergedContent,
            ];
        }

        usort($result, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        return array_values($result);
    }

    private function sanitizeDeep(mixed $value, ?string $key = null): mixed
    {
        if (is_string($value)) {
            if ($key !== null && in_array($key, ['heroImageUrl', 'imageUrl', 'og_image'], true)) {
                return $this->sanitizeImageUrl($value);
            }
            return strip_tags($value);
        }
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $k => $v) {
                $clean[$k] = $this->sanitizeDeep($v, is_string($k) ? $k : null);
            }
            return $clean;
        }
        return $value;
    }

    private function sanitizeImageUrl(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim(strip_tags($value));
        if ($trimmed === '') {
            return null;
        }
        if (str_starts_with($trimmed, '/storage/platform/landing/')) {
            return Str::limit($trimmed, 500, '');
        }
        if (preg_match('#^https?://#i', $trimmed) === 1 && filter_var($trimmed, FILTER_VALIDATE_URL) !== false) {
            return Str::limit($trimmed, 500, '');
        }
        return null;
    }

    private function collectAllReferencedMediaUrls(): array
    {
        $urls = [];
        if (Schema::hasTable('landing_page_versions')) {
            $versions = LandingPageVersion::query()->get(['content', 'seo_snapshot']);
            foreach ($versions as $v) {
                $urls = array_merge($urls, $this->extractMediaUrls($v->content ?? []));
                if (is_array($v->seo_snapshot)) {
                    foreach ($v->seo_snapshot as $seoRow) {
                        if (!empty($seoRow['og_image'])) {
                            $urls[] = $seoRow['og_image'];
                        }
                    }
                }
            }
        }
        foreach ($this->getSeoSettingsMap() as $seoRow) {
            if (!empty($seoRow['og_image'])) {
                $urls[] = $seoRow['og_image'];
            }
        }
        return array_values(array_unique($urls));
    }

    private function extractMediaUrls(array $sections): array
    {
        $urls = [];
        $walk = function ($node) use (&$walk, &$urls): void {
            if (is_array($node)) {
                foreach ($node as $k => $v) {
                    if (is_string($v) && str_starts_with($v, '/storage/platform/landing/')) {
                        $urls[] = $v;
                    } elseif (is_array($v)) {
                        $walk($v);
                    }
                }
            }
        };
        $walk($sections);
        return array_values(array_unique($urls));
    }
}
