<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use App\Modules\SaaS\Application\Services\TenantEntitlementService;
use App\Modules\SaaS\Domain\Models\AddonProduct;
use App\Modules\SaaS\Domain\Models\Feature;
use App\Modules\SaaS\Domain\Models\SubscriptionPlan;
use App\Modules\SaaS\Domain\Models\TenantEntitlementOverride;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class PlatformCommercialController extends Controller
{
    private const UNMETERING_READY_CAPACITIES = [
        'CAP-STAFF',
        'CAP-STORAGE',
        'CAP-API',
        'CAP-TRANSACTION',
    ];

    public function __construct(
        protected TenantEntitlementService $entitlementService
    ) {
    }

    private function ensurePlatformReader(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (!$user || !in_array($user->role, ['super_admin', 'platform_finance', 'platform_support'], true)) {
            return ApiResponse::error(
                title: 'Akses Platform Ditolak',
                message: 'Hanya administrator Platform Console yang dapat mengakses resource ini.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_PLATFORM'
            );
        }

        return null;
    }

    private function ensureSuperAdmin(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (!$user || $user->role !== 'super_admin') {
            return ApiResponse::error(
                title: 'Akses Super Admin Diperlukan',
                message: 'Hanya Super Admin Platform yang berhak mengubah katalog komersial atau entitlement tenant.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_SUPER_ADMIN'
            );
        }

        return null;
    }

    private function recordAudit(Request $request, string $action, string $description, string $subjectType, int $subjectId, int $tenantId = 1): void
    {
        TenantAuditLogger::logPlatform(
            request: $request,
            tenantId: $tenantId,
            action: $action,
            description: $description,
            severity: 'important',
            subjectType: $subjectType,
            subjectId: $subjectId
        );
    }

    /**
     * Daftar paket langganan beserta sort_order, kuota, dan fitur yang terpetakan.
     */
    public function plans(Request $request): JsonResponse
    {
        if ($err = $this->ensurePlatformReader($request)) {
            return $err;
        }

        $plans = DB::table('subscription_plans')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function ($p) {
                $ent = DB::table('plan_entitlements')
                    ->where('subscription_plan_id', $p->id)
                    ->pluck('entitlement_value', 'entitlement_key');

                $featureIds = DB::table('plan_features')
                    ->where('subscription_plan_id', $p->id)
                    ->where('is_enabled', true)
                    ->pluck('feature_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $subscribersCount = DB::table('tenant_subscriptions')
                    ->where('subscription_plan_id', $p->id)
                    ->whereIn('status', ['active', 'trial'])
                    ->count();

                return [
                    'id' => (int) $p->id,
                    'code' => $p->code,
                    'name' => $p->name,
                    'description' => $p->description,
                    'price_monthly' => (float) $p->price_monthly,
                    'price_yearly' => (float) $p->price_yearly,
                    'is_active' => (bool) $p->is_active,
                    'sort_order' => (int) ($p->sort_order ?? 0),
                    'subscribers_count' => $subscribersCount,
                    'quotas' => [
                        'max_branches' => (int) ($ent['max_branches'] ?? 1),
                        'max_warehouses' => (int) ($ent['max_warehouses'] ?? 1),
                        'max_cashiers' => (int) ($ent['max_cashiers'] ?? 2),
                        'max_products' => (int) ($ent['max_products'] ?? 0),
                        'grace_period_days' => (int) ($ent['grace_period_days'] ?? 5),
                    ],
                    'feature_ids' => $featureIds,
                ];
            });

        return ApiResponse::success($plans, 'Daftar paket langganan komersial.');
    }

    public function updatePlan(Request $request, int $id): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $plan = SubscriptionPlan::find($id);
        if (!$plan) {
            return ApiResponse::error('Paket Tidak Ditemukan', 'Paket tidak ditemukan.', Response::HTTP_NOT_FOUND, 'ERR_PLAN_NOT_FOUND');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'price_monthly' => ['required', 'numeric', 'min:0'],
            'price_yearly' => ['required', 'numeric', 'min:0'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        DB::transaction(function () use ($plan, $validated) {
            $plan->update([
                'name' => trim($validated['name']),
                'description' => $validated['description'] ?? null,
                'price_monthly' => $validated['price_monthly'],
                'price_yearly' => $validated['price_yearly'],
                'is_active' => (bool) $validated['is_active'],
                'sort_order' => (int) ($validated['sort_order'] ?? $plan->sort_order ?? 0),
            ]);
        });

        $this->recordAudit(
            $request,
            'COMMERCIAL_PLAN_UPDATED',
            "Memperbarui paket {$plan->code} ({$plan->name}): Rp " . number_format((float) $plan->price_monthly, 0, ',', '.') . "/bln, Rp " . number_format((float) $plan->price_yearly, 0, ',', '.') . "/thn.",
            'SubscriptionPlan',
            (int) $plan->id
        );

        return ApiResponse::success($plan->fresh(), 'Paket langganan berhasil diperbarui.');
    }

    public function features(Request $request): JsonResponse
    {
        if ($err = $this->ensurePlatformReader($request)) {
            return $err;
        }

        $features = DB::table('features as f')
            ->leftJoin('modules as m', 'm.id', '=', 'f.module_id')
            ->orderBy('f.module_id')
            ->orderBy('f.id')
            ->select(
                'f.*',
                'm.code as module_code',
                'm.name as module_name'
            )
            ->get()
            ->map(function ($f) {
                return [
                    'id' => (int) $f->id,
                    'feature_key' => $f->feature_key,
                    'name' => $f->name,
                    'description' => $f->description,
                    'module_id' => (int) $f->module_id,
                    'module_code' => $f->module_code,
                    'module_name' => $f->module_name,
                    'feature_type' => $f->feature_type,
                    'is_core' => (bool) $f->is_core,
                    'is_active' => (bool) $f->is_active,
                    'implementation_status' => $f->feature_type === 'future' ? 'planned' : 'implemented',
                ];
            });

        return ApiResponse::success($features, 'Katalog Feature SalamPOS.');
    }

    public function updateFeature(Request $request, int $id): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $feature = Feature::find($id);
        if (!$feature) {
            return ApiResponse::error('Feature Tidak Ditemukan', 'Feature tidak ditemukan.', Response::HTTP_NOT_FOUND, 'ERR_FEATURE_NOT_FOUND');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['required', 'boolean'],
        ]);

        if ((bool) $feature->is_core && !(bool) $validated['is_active']) {
            return ApiResponse::error(
                title: 'Feature Core Dilindungi',
                message: 'Feature berjenis Core tidak dapat dinonaktifkan melalui katalog.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_CORE_FEATURE_LOCKED'
            );
        }

        if ($feature->feature_type === Feature::TYPE_FUTURE && (bool) $validated['is_active']) {
            return ApiResponse::error(
                title: 'Feature Belum Diimplementasikan',
                message: 'Feature berstatus Future tidak boleh diaktifkan sebelum implementasi bisnisnya tersedia.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_FUTURE_FEATURE_LOCKED'
            );
        }

        $feature->update([
            'name' => trim($validated['name']),
            'description' => $validated['description'] ?? null,
            'is_active' => (bool) $validated['is_active'],
        ]);

        $this->recordAudit(
            $request,
            'FEATURE_CATALOG_UPDATED',
            "Memperbarui feature {$feature->feature_key} (status aktif: " . ($feature->is_active ? 'Aktif' : 'Nonaktif') . ').',
            'Feature',
            (int) $feature->id
        );

        return ApiResponse::success($feature->fresh(), 'Data feature berhasil diperbarui.');
    }

    public function planMapping(Request $request): JsonResponse
    {
        if ($err = $this->ensurePlatformReader($request)) {
            return $err;
        }

        $plans = DB::table('subscription_plans')
            ->whereIn('code', ['STARTER', 'PRO', 'BUSINESS', 'ENTERPRISE'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($plans->isEmpty()) {
            $plans = DB::table('subscription_plans')->orderBy('sort_order')->orderBy('id')->get();
        }

        $features = DB::table('features as f')
            ->leftJoin('modules as m', 'm.id', '=', 'f.module_id')
            ->orderBy('f.module_id')
            ->orderBy('f.id')
            ->select('f.id', 'f.feature_key', 'f.name', 'f.feature_type', 'f.is_core', 'f.is_active', 'm.name as module_name')
            ->get();

        $mappings = DB::table('plan_features')
            ->where('is_enabled', true)
            ->get()
            ->groupBy('subscription_plan_id')
            ->map(fn ($rows) => $rows->pluck('feature_id')->map(fn ($fid) => (int) $fid)->values()->all());

        return ApiResponse::success([
            'plans' => $plans,
            'features' => $features,
            'mappings' => $mappings,
        ], 'Matriks pemetaan feature per paket.');
    }

    public function updatePlanMapping(Request $request, int $planId): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $plan = SubscriptionPlan::find($planId);
        if (!$plan) {
            return ApiResponse::error('Paket Tidak Ditemukan', 'Paket tidak ditemukan.', Response::HTTP_NOT_FOUND, 'ERR_PLAN_NOT_FOUND');
        }

        $validated = $request->validate([
            'feature_ids' => ['required', 'array'],
            'feature_ids.*' => ['integer', 'exists:features,id'],
        ]);

        $featureIds = array_values(array_unique(array_map('intval', $validated['feature_ids'])));

        if (!empty($featureIds)) {
            $invalidFeatures = DB::table('features')
                ->whereIn('id', $featureIds)
                ->where(function ($q) {
                    $q->where('is_active', false)->orWhere('feature_type', 'future');
                })
                ->pluck('feature_key')
                ->all();

            if (!empty($invalidFeatures)) {
                return ApiResponse::error(
                    title: 'Feature Tidak Valid untuk Mapping',
                    message: 'Feature inactive atau future tidak boleh diaktifkan pada paket: ' . implode(', ', $invalidFeatures),
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_INACTIVE_OR_FUTURE_FEATURE'
                );
            }
        }

        DB::transaction(function () use ($planId, $featureIds) {
            DB::table('plan_features')->where('subscription_plan_id', $planId)->delete();
            $now = now();
            if (!empty($featureIds)) {
                $rows = array_map(fn ($fid) => [
                    'subscription_plan_id' => $planId,
                    'feature_id' => $fid,
                    'is_enabled' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $featureIds);
                DB::table('plan_features')->insert($rows);
            }
        });

        $this->recordAudit(
            $request,
            'PLAN_FEATURE_MAPPING_UPDATED',
            "Memperbarui mapping feature untuk paket {$plan->code} (" . count($featureIds) . ' feature aktif).',
            'SubscriptionPlan',
            (int) $plan->id
        );

        return ApiResponse::success([
            'plan_id' => (int) $plan->id,
            'feature_ids' => $featureIds,
        ], 'Pemetaan feature paket berhasil disimpan.');
    }

    public function addons(Request $request): JsonResponse
    {
        if ($err = $this->ensurePlatformReader($request)) {
            return $err;
        }

        $addons = AddonProduct::with(['features', 'entitlements', 'dependencies.requiredAddon'])
            ->orderBy('addon_type')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (AddonProduct $addon) {
                $isCapacity = $addon->addon_type === AddonProduct::TYPE_CAPACITY;
                $quotaEnt = $addon->entitlements->firstWhere('entitlement_type', 'quota');
                $meteringReady = $isCapacity ? !in_array($addon->addon_code, self::UNMETERING_READY_CAPACITIES, true) : true;

                $featuresReady = !$isCapacity
                    ? $addon->features->isNotEmpty() && $addon->features->every(fn ($f) => (bool) $f->is_active && $f->feature_type !== 'future')
                    : true;

                return [
                    'id' => (int) $addon->id,
                    'addon_code' => $addon->addon_code,
                    'name' => $addon->name,
                    'description' => $addon->description,
                    'addon_type' => $addon->addon_type,
                    'unit' => $addon->unit,
                    'price_monthly' => (float) ($addon->price_monthly ?? 0),
                    'price_yearly' => (float) ($addon->price_yearly ?? 0),
                    'is_active' => (bool) $addon->is_active,
                    'is_sellable' => (bool) ($addon->is_sellable ?? false),
                    'metering_ready' => $meteringReady,
                    'implementation_ready' => $isCapacity ? $meteringReady : $featuresReady,
                    'entitlement_key' => $quotaEnt?->entitlement_key,
                    'entitlement_value' => $quotaEnt ? (float) $quotaEnt->entitlement_value : null,
                    'features' => $addon->features->map(fn ($f) => [
                        'id' => (int) $f->id,
                        'feature_key' => $f->feature_key,
                        'name' => $f->name,
                        'is_active' => (bool) $f->is_active,
                        'feature_type' => $f->feature_type,
                    ])->values()->all(),
                    'dependencies' => $addon->dependencies->map(fn ($d) => [
                        'dependency_type' => $d->dependency_type,
                        'required_addon_code' => $d->requiredAddon?->addon_code,
                        'required_addon_name' => $d->requiredAddon?->name,
                    ])->values()->all(),
                ];
            });

        return ApiResponse::success($addons, 'Daftar katalog Add-on komersial.');
    }

    public function updateAddon(Request $request, int $id): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $addon = AddonProduct::with('features')->find($id);
        if (!$addon) {
            return ApiResponse::error('Add-on Tidak Ditemukan', 'Add-on tidak ditemukan.', Response::HTTP_NOT_FOUND, 'ERR_ADDON_NOT_FOUND');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'price_monthly' => ['required', 'numeric', 'min:0'],
            'price_yearly' => ['required', 'numeric', 'min:0'],
            'is_active' => ['required', 'boolean'],
            'is_sellable' => ['required', 'boolean'],
        ]);

        $wantsActiveOrSellable = (bool) $validated['is_active'] || (bool) $validated['is_sellable'];

        if ($addon->addon_type === AddonProduct::TYPE_CAPACITY) {
            if (in_array($addon->addon_code, self::UNMETERING_READY_CAPACITIES, true) && $wantsActiveOrSellable) {
                return ApiResponse::error(
                    title: 'Kapasitas Belum Siap Dijual',
                    message: "Add-on kapasitas {$addon->addon_code} belum memiliki dukungan metering/enforcement yang siap.",
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_CAPACITY_METERING_NOT_READY'
                );
            }
        } else {
            $featuresReady = $addon->features->isNotEmpty()
                && $addon->features->every(fn ($f) => (bool) $f->is_active && $f->feature_type !== Feature::TYPE_FUTURE);
            if (!$featuresReady && $wantsActiveOrSellable) {
                return ApiResponse::error(
                    title: 'Feature Add-on Belum Siap',
                    message: "Functional Add-on {$addon->addon_code} belum memiliki feature aktif yang siap dijual.",
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_ADDON_FEATURES_NOT_READY'
                );
            }
        }

        DB::transaction(function () use ($addon, $validated) {
            $addon->update([
                'name' => trim($validated['name']),
                'description' => $validated['description'] ?? null,
                'price_monthly' => $validated['price_monthly'],
                'price_yearly' => $validated['price_yearly'],
                'is_active' => (bool) $validated['is_active'],
                'is_sellable' => (bool) $validated['is_sellable'],
            ]);
        });

        $this->recordAudit(
            $request,
            'ADDON_CATALOG_UPDATED',
            "Memperbarui add-on {$addon->addon_code} ({$addon->name}): Rp " . number_format((float) $addon->price_monthly, 0, ',', '.') . "/bln, sellable=" . ($addon->is_sellable ? 'Ya' : 'Tidak') . '.',
            'AddonProduct',
            (int) $addon->id
        );

        return ApiResponse::success($addon->fresh(), 'Konfigurasi Add-on berhasil diperbarui.');
    }

    public function subscriptions(Request $request): JsonResponse
    {
        if ($err = $this->ensurePlatformReader($request)) {
            return $err;
        }

        $tenants = DB::table('tenants as t')
            ->orderBy('t.id')
            ->get()
            ->map(function ($t) {
                $sub = DB::table('tenant_subscriptions as ts')
                    ->leftJoin('subscription_plans as sp', 'sp.id', '=', 'ts.subscription_plan_id')
                    ->where('ts.tenant_id', $t->id)
                    ->orderByDesc('ts.id')
                    ->select('ts.*', 'sp.code as plan_code', 'sp.name as plan_name')
                    ->first();

                $graceDays = $sub
                    ? (int) (DB::table('plan_entitlements')
                        ->where('subscription_plan_id', $sub->subscription_plan_id)
                        ->where('entitlement_key', 'grace_period_days')
                        ->value('entitlement_value') ?? TenantEntitlementService::DEFAULT_GRACE_PERIOD_DAYS)
                    : TenantEntitlementService::DEFAULT_GRACE_PERIOD_DAYS;

                $activeAddons = Schema::hasTable('tenant_addons')
                    ? DB::table('tenant_addons')
                        ->where('tenant_id', $t->id)
                        ->where('status', 'active')
                        ->where(function ($q) {
                            $q->whereNull('expires_at')->orWhere('expires_at', '>=', now());
                        })
                        ->count()
                    : 0;

                $lastInvoice = DB::table('saas_invoices')
                    ->where('tenant_id', $t->id)
                    ->orderByDesc('id')
                    ->select('invoice_number', 'status', 'total_payable', 'paid_at')
                    ->first();

                return [
                    'tenant_id' => (int) $t->id,
                    'tenant_name' => $t->name,
                    'tenant_status' => $t->status,
                    'plan_code' => $sub?->plan_code,
                    'plan_name' => $sub?->plan_name,
                    'subscription_status' => $sub?->status ?? 'none',
                    'start_date' => $sub?->start_date,
                    'end_date' => $sub?->end_date,
                    'grace_period_days' => $graceDays,
                    'active_addons_count' => $activeAddons,
                    'last_invoice' => $lastInvoice,
                ];
            });

        return ApiResponse::success($tenants, 'Daftar monitoring subscription tenant.');
    }

    public function invoices(Request $request): JsonResponse
    {
        if ($err = $this->ensurePlatformReader($request)) {
            return $err;
        }

        $invoices = DB::table('saas_invoices as inv')
            ->leftJoin('tenants as t', 't.id', '=', 'inv.tenant_id')
            ->leftJoin('subscription_plans as sp', 'sp.id', '=', 'inv.subscription_plan_id')
            ->orderByDesc('inv.id')
            ->limit(150)
            ->select(
                'inv.*',
                't.name as tenant_name',
                'sp.code as plan_code',
                'sp.name as plan_name'
            )
            ->get();

        $itemsByInv = Schema::hasTable('saas_invoice_items')
            ? DB::table('saas_invoice_items')
                ->whereIn('saas_invoice_id', $invoices->pluck('id')->all())
                ->orderBy('id')
                ->get()
                ->groupBy('saas_invoice_id')
            : collect();

        $result = $invoices->map(function ($inv) use ($itemsByInv) {
            return [
                'id' => (int) $inv->id,
                'invoice_number' => $inv->invoice_number,
                'tenant_id' => (int) $inv->tenant_id,
                'tenant_name' => $inv->tenant_name,
                'purchase_type' => $inv->purchase_type ?? 'subscription',
                'plan_code' => $inv->plan_code,
                'plan_name' => $inv->plan_name,
                'billing_cycle' => $inv->billing_cycle,
                'duration_months' => (int) $inv->duration_months,
                'total_payable' => (float) $inv->total_payable,
                'status' => $inv->status,
                'payment_mode' => $inv->payment_mode,
                'payment_channel' => $inv->payment_channel,
                'gateway_reference' => $inv->gateway_reference,
                'due_date' => $inv->due_date,
                'paid_at' => $inv->paid_at,
                'created_at' => $inv->created_at,
                'items' => ($itemsByInv->get($inv->id) ?? collect())->values()->all(),
            ];
        });

        return ApiResponse::success($result, 'Daftar monitoring invoice & snapshot pembayaran.');
    }

    public function tenantEntitlements(Request $request, int $tenantId): JsonResponse
    {
        if ($err = $this->ensurePlatformReader($request)) {
            return $err;
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        if (!$tenant) {
            return ApiResponse::error('Tenant Tidak Ditemukan', 'Tenant tidak ditemukan.', Response::HTTP_NOT_FOUND, 'ERR_TENANT_NOT_FOUND');
        }

        $details = $this->entitlementService->getEntitlementDetails($tenantId);
        $allOverrides = Schema::hasTable('tenant_entitlement_overrides')
            ? DB::table('tenant_entitlement_overrides as o')
                ->leftJoin('users as u', 'u.id', '=', 'o.created_by')
                ->where('o.tenant_id', $tenantId)
                ->orderByDesc('o.id')
                ->select('o.*', 'u.name as created_by_name')
                ->get()
            : collect();

        return ApiResponse::success([
            'tenant' => [
                'id' => (int) $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'status' => $tenant->status,
            ],
            'entitlements' => $details,
            'override_history' => $allOverrides,
        ], 'Detail Effective Entitlement Tenant.');
    }

    public function storeTenantOverride(Request $request, int $tenantId): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        if (!$tenant) {
            return ApiResponse::error('Tenant Tidak Ditemukan', 'Tenant tidak ditemukan.', Response::HTTP_NOT_FOUND, 'ERR_TENANT_NOT_FOUND');
        }

        $validated = $request->validate([
            'override_type' => ['required', 'in:feature_grant,feature_revoke,quota_adjustment'],
            'target_key' => ['required', 'string', 'max:100'],
            'value' => ['nullable', 'numeric'],
            'reason' => ['required', 'string', 'max:500'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        $featureId = null;
        if (in_array($validated['override_type'], ['feature_grant', 'feature_revoke'], true)) {
            $feature = Feature::where('feature_key', $validated['target_key'])->first();
            if (!$feature) {
                return ApiResponse::error(
                    title: 'Feature Key Tidak Valid',
                    message: "Feature key {$validated['target_key']} tidak ditemukan di katalog.",
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_FEATURE_NOT_FOUND'
                );
            }

            if ($validated['override_type'] === 'feature_grant' && (!$feature->is_active || $feature->feature_type === Feature::TYPE_FUTURE)) {
                return ApiResponse::error(
                    title: 'Feature Tidak Dapat Di-Grant',
                    message: 'Feature inactive atau future tidak boleh dibuka melalui override.',
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_FUTURE_OR_INACTIVE_FEATURE'
                );
            }

            $featureId = (int) $feature->id;
        }

        $override = TenantEntitlementOverride::create([
            'tenant_id' => $tenantId,
            'override_type' => $validated['override_type'],
            'target_key' => $validated['target_key'],
            'feature_id' => $featureId,
            'value' => $validated['override_type'] === 'quota_adjustment' ? ($validated['value'] ?? 0) : null,
            'reason' => trim($validated['reason']),
            'is_active' => true,
            'starts_at' => $validated['starts_at'] ?? null,
            'expires_at' => $validated['expires_at'] ?? null,
            'created_by' => $request->user()?->id,
        ]);

        $this->recordAudit(
            $request,
            'TENANT_ENTITLEMENT_OVERRIDE_CREATED',
            "Menambahkan override {$override->override_type} pada {$override->target_key} untuk tenant {$tenant->name}: {$override->reason}",
            'TenantEntitlementOverride',
            (int) $override->id,
            $tenantId
        );

        return ApiResponse::success($override, 'Override entitlement tenant berhasil disimpan.', Response::HTTP_CREATED);
    }

    public function toggleTenantOverride(Request $request, int $overrideId): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $override = TenantEntitlementOverride::find($overrideId);
        if (!$override) {
            return ApiResponse::error('Override Tidak Ditemukan', 'Override tidak ditemukan.', Response::HTTP_NOT_FOUND, 'ERR_OVERRIDE_NOT_FOUND');
        }

        $override->update(['is_active' => !$override->is_active]);

        $this->recordAudit(
            $request,
            'TENANT_ENTITLEMENT_OVERRIDE_TOGGLED',
            "Mengubah status override #{$override->id} ({$override->override_type}: {$override->target_key}) menjadi " . ($override->is_active ? 'Aktif' : 'Nonaktif') . '.',
            'TenantEntitlementOverride',
            (int) $override->id,
            (int) $override->tenant_id
        );

        return ApiResponse::success($override->fresh(), 'Status override berhasil diperbarui.');
    }
}
