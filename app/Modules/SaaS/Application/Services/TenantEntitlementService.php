<?php

namespace App\Modules\SaaS\Application\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TenantEntitlementService
{
    public const DEFAULT_GRACE_PERIOD_DAYS = 5;

    private static bool $canonicalModulesEnsured = false;

    public static function forgetCache(): void
    {
        self::$canonicalModulesEnsured = false;
        Cache::forget('salampos:modules:canonical_seeded');
        Cache::forget('salampos:modules:active_list');
    }

    public function ensureCanonicalModules(): void
    {
        if (self::$canonicalModulesEnsured) {
            return;
        }

        if (Cache::remember('salampos:modules:canonical_seeded', 3600, fn () => DB::table('modules')->count() > 0)) {
            self::$canonicalModulesEnsured = true;
            return;
        }

        $defaults = [
            ['code' => 'pos_sales', 'name' => 'Kasir POS & Penjualan', 'description' => 'Transaksi kasir, shift, retur, dan struk thermal', 'is_core' => true],
            ['code' => 'catalog', 'name' => 'Master Katalog Produk', 'description' => 'Produk, varian, harga cabang, dan barcode', 'is_core' => true],
            ['code' => 'inventory', 'name' => 'Stok & Gudang Moving Average (MAC)', 'description' => 'Multi-gudang, kartu stok, dan stok opname', 'is_core' => true],
            ['code' => 'crm', 'name' => 'CRM & Loyalitas Pelanggan', 'description' => 'Member, poin loyalitas, dan piutang B2B', 'is_core' => false],
            ['code' => 'finance_sak', 'name' => 'Akuntansi SAK EMKM', 'description' => 'Buku kas, jurnal double-entry, laba rugi, dan neraca', 'is_core' => false],
            ['code' => 'procurement', 'name' => 'Pengadaan & PO Supplier', 'description' => 'Purchase order, penerimaan barang, dan hutang supplier', 'is_core' => false],
            ['code' => 'omnichannel', 'name' => 'Webstore & Omnichannel', 'description' => 'Toko online publik dan sinkronisasi order', 'is_core' => false],
            ['code' => 'tax', 'name' => 'Pajak & Pembulatan', 'description' => 'PPN, pajak daerah, dan aturan pembulatan struk', 'is_core' => false],
            ['code' => 'reporting', 'name' => 'Executive BI & Ekspor', 'description' => 'Analitik margin dan ekspor CSV/laporan', 'is_core' => false],
        ];

        $now = now();
        foreach ($defaults as $mod) {
            DB::table('modules')->insert([
                'code' => $mod['code'],
                'name' => $mod['name'],
                'description' => $mod['description'],
                'is_core' => $mod['is_core'],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        self::$canonicalModulesEnsured = true;
        Cache::put('salampos:modules:canonical_seeded', true, 3600);
    }

    public function getEffectiveEntitlements(int $tenantId): array
    {
        $this->ensureCanonicalModules();

        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        $subscription = DB::table('tenant_subscriptions as ts')
            ->leftJoin('subscription_plans as sp', 'sp.id', '=', 'ts.subscription_plan_id')
            ->where('ts.tenant_id', $tenantId)
            ->orderByDesc('ts.id')
            ->select(
                'ts.*',
                'sp.code as plan_code',
                'sp.name as plan_name',
                'sp.price_monthly',
                'sp.price_yearly'
            )
            ->first();

        $entitlements = $subscription
            ? DB::table('plan_entitlements')
                ->where('subscription_plan_id', $subscription->subscription_plan_id)
                ->pluck('entitlement_value', 'entitlement_key')
            : collect();

        $addonSettings = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->whereIn('setting_key', [
                'addon_extra_branches',
                'addon_extra_warehouses',
                'addon_extra_cashiers',
                'addon_extra_products',
            ])
            ->pluck('setting_value', 'setting_key');

        $extraBranches = max(0, (int) ($addonSettings['addon_extra_branches'] ?? 0));
        $extraWarehouses = max(0, (int) ($addonSettings['addon_extra_warehouses'] ?? 0));
        $extraCashiers = max(0, (int) ($addonSettings['addon_extra_cashiers'] ?? 0));
        $extraProducts = max(0, (int) ($addonSettings['addon_extra_products'] ?? 0));

        // Jika tenant belum terikat subscription (mis. demo store lama), beri kuota longgar agar tidak memutus operasional
        $baseBranches = $subscription ? (int) ($entitlements['max_branches'] ?? 1) : 10;
        $baseWarehouses = $subscription
            ? (int) ($entitlements['max_warehouses'] ?? max(1, $baseBranches))
            : 10;
        $baseCashiers = $subscription ? (int) ($entitlements['max_cashiers'] ?? 2) : 20;
        $baseProducts = $subscription ? (int) ($entitlements['max_products'] ?? 0) : 0; // 0 = unlimited
        $baseStaff = $subscription ? (int) ($entitlements['max_staff'] ?? 0) : 0; // 0 = unlimited unless configured
        $graceDays = $subscription
            ? max(0, (int) ($entitlements['grace_period_days'] ?? self::DEFAULT_GRACE_PERIOD_DAYS))
            : self::DEFAULT_GRACE_PERIOD_DAYS;

        $capacityResolution = $this->resolveCapacityAddonDeltas($tenantId);
        $capacityDeltas = $capacityResolution['deltas'];
        $replacesLegacyKeys = $capacityResolution['replaces_legacy_keys'];
        $quotaOverrideDeltas = $this->getQuotaOverrideDeltas($tenantId);

        if (!empty($replacesLegacyKeys['max_branches'])) {
            $extraBranches = 0;
        }
        if (!empty($replacesLegacyKeys['max_warehouses'])) {
            $extraWarehouses = 0;
        }
        if (!empty($replacesLegacyKeys['max_cashiers'])) {
            $extraCashiers = 0;
        }
        if (!empty($replacesLegacyKeys['max_products'])) {
            $extraProducts = 0;
        }

        $addonBranches = (int) round($capacityDeltas['max_branches'] ?? 0);
        $addonWarehouses = (int) round($capacityDeltas['max_warehouses'] ?? 0);
        $addonCashiers = (int) round($capacityDeltas['max_cashiers'] ?? 0);
        $addonProducts = (int) round($capacityDeltas['max_products'] ?? 0);
        $addonStaff = (int) round($capacityDeltas['max_staff'] ?? 0);

        $overrideBranches = (int) round($quotaOverrideDeltas['max_branches'] ?? 0);
        $overrideWarehouses = (int) round($quotaOverrideDeltas['max_warehouses'] ?? 0);
        $overrideCashiers = (int) round($quotaOverrideDeltas['max_cashiers'] ?? 0);
        $overrideProducts = (int) round($quotaOverrideDeltas['max_products'] ?? 0);
        $overrideStaff = (int) round($quotaOverrideDeltas['max_staff'] ?? 0);

        $maxBranches = max(0, $baseBranches + $extraBranches + $addonBranches + $overrideBranches);
        $maxWarehouses = $baseWarehouses > 0
            ? max(0, $baseWarehouses + $extraWarehouses + $addonWarehouses + $overrideWarehouses)
            : 0;
        $maxCashiers = max(0, $baseCashiers + $extraCashiers + $addonCashiers + $overrideCashiers);
        $maxProducts = $baseProducts > 0
            ? max(0, $baseProducts + $extraProducts + $addonProducts + $overrideProducts)
            : 0;
        $maxStaff = ($baseStaff > 0 || $addonStaff > 0 || $overrideStaff !== 0)
            ? max(0, $baseStaff + $addonStaff + $overrideStaff)
            : 0;

        $usedBranches = DB::table('branches')->where('tenant_id', $tenantId)->count();
        $usedWarehouses = DB::table('warehouses')->where('tenant_id', $tenantId)->count();
        [$usedCashiers, $usedStaff] = $this->countActiveMembersByRoleGroup($tenantId);
        $usedProducts = DB::table('products')->where('tenant_id', $tenantId)->count();

        // Lifecycle & Grace Period calculation
        $lifecycleState = 'active';
        $graceUntil = null;
        $daysRemaining = null;

        if ($tenant && $tenant->status === 'suspended') {
            $lifecycleState = 'suspended';
        } elseif ($subscription) {
            $isFreePlan = strtoupper((string) ($subscription->plan_code ?? '')) === 'FREE';
            if ($isFreePlan) {
                $lifecycleState = 'active';
                $daysRemaining = null;
            } elseif (in_array((string) $subscription->status, ['suspended', 'expired', 'cancelled'], true)) {
                $lifecycleState = 'suspended';
                $daysRemaining = 0;
            } elseif (!empty($subscription->end_date)) {
                $end = Carbon::parse($subscription->end_date);
                $graceEnd = $end->copy()->addDays($graceDays);
                $graceUntil = $graceEnd->toDateTimeString();
                $now = now();

                if ($now->lte($end)) {
                    $lifecycleState = $subscription->status === 'trial' ? 'trial' : 'active';
                    $daysRemaining = (int) ceil($now->diffInSeconds($end, false) / 86400);
                } elseif ($graceDays > 0 && $now->lte($graceEnd)) {
                    $lifecycleState = 'grace_period';
                    $daysRemaining = (int) ceil($now->diffInSeconds($graceEnd, false) / 86400);
                } else {
                    $lifecycleState = 'suspended';
                    $daysRemaining = 0;
                }
            }
        }

        // Effective Modules: plan_modules + tenant_modules overrides
        $allModules = Cache::remember(
            'salampos:modules:active_list',
            3600,
            fn () => DB::table('modules')->where('is_active', true)->orderBy('id')->get()
        );
        $planModuleIds = $subscription
            ? DB::table('plan_modules')->where('subscription_plan_id', $subscription->subscription_plan_id)->pluck('module_id')->all()
            : [];
        $hasPlanModuleRules = count($planModuleIds) > 0;
        $tenantOverrides = DB::table('tenant_modules')
            ->where('tenant_id', $tenantId)
            ->pluck('is_enabled', 'module_id');

        $modulesMap = [];
        foreach ($allModules as $m) {
            if (isset($tenantOverrides[$m->id])) {
                $enabled = (bool) $tenantOverrides[$m->id];
            } elseif ($m->is_core) {
                $enabled = true;
            } elseif ($hasPlanModuleRules) {
                $enabled = in_array($m->id, $planModuleIds, true);
            } else {
                // Backward-compatible default jika paket lama belum punya aturan plan_modules
                $enabled = true;
            }
            $modulesMap[$m->code] = $enabled;
        }

        $metering = app(CapacityMeteringService::class);
        $usedStorageGb = round($metering->getStorageUsedBytes($tenantId) / (1024 * 1024 * 1024), 4);
        $maxStorageGb = $subscription ? (float) ($entitlements['max_storage_gb'] ?? 0) : 0;
        $maxStorageGb = max(0, $maxStorageGb + (float) ($capacityDeltas['max_storage_gb'] ?? 0) + (float) ($quotaOverrideDeltas['max_storage_gb'] ?? 0));
        $usedTransactions = $metering->getMonthlyTransactionCount($tenantId);
        $maxTransactions = $subscription ? (int) ($entitlements['max_transactions'] ?? 0) : 0;
        $maxTransactions = max(0, $maxTransactions + (int) round($capacityDeltas['max_transactions'] ?? 0) + (int) round($quotaOverrideDeltas['max_transactions'] ?? 0));

        return [
            'tenant_id' => $tenantId,
            'lifecycle_state' => $lifecycleState,
            'grace_period_days' => $graceDays,
            'grace_until' => $graceUntil,
            'days_remaining' => $daysRemaining,
            'plan' => $subscription ? [
                'id' => (int) $subscription->subscription_plan_id,
                'code' => $subscription->plan_code,
                'name' => $subscription->plan_name,
                'billing_cycle' => $subscription->billing_cycle,
                'status' => $subscription->status,
                'start_date' => $subscription->start_date,
                'end_date' => $subscription->end_date,
            ] : null,
            'quotas' => [
                'max_branches' => $maxBranches,
                'used_branches' => $usedBranches,
                'addon_extra_branches' => $extraBranches,
                'max_warehouses' => $maxWarehouses,
                'used_warehouses' => $usedWarehouses,
                'addon_extra_warehouses' => $extraWarehouses,
                'max_cashiers' => $maxCashiers,
                'used_cashiers' => $usedCashiers,
                'addon_extra_cashiers' => $extraCashiers,
                'max_products' => $maxProducts,
                'used_products' => $usedProducts,
                'addon_extra_products' => $extraProducts,
                'max_staff' => $maxStaff,
                'used_staff' => $usedStaff,
                'addon_extra_staff' => 0,
                'max_storage_gb' => $this->normalizeNumber($maxStorageGb),
                'used_storage_gb' => $usedStorageGb,
                'max_transactions' => $maxTransactions,
                'used_transactions' => $usedTransactions,
            ],
            'modules' => $modulesMap,
        ];
    }

    /**
     * Cek apakah tenant boleh menambah resource tertentu ('branches' | 'cashiers' | 'products').
     * Mengembalikan null jika diizinkan, atau array error info jika kuota penuh / suspended.
     */
    public function checkQuota(int $tenantId, string $resource): ?array
    {
        $info = $this->getEffectiveEntitlements($tenantId);

        if ($info['lifecycle_state'] === 'suspended') {
            return [
                'code' => 'ERR_SUBSCRIPTION_SUSPENDED',
                'title' => 'Langganan Ditangguhkan',
                'message' => 'Masa langganan & masa tenggang toko Anda telah berakhir. Silakan perpanjang paket untuk menambah data baru.',
            ];
        }

        $q = $info['quotas'];
        if ($resource === 'branches' && $q['used_branches'] >= $q['max_branches']) {
            return [
                'code' => 'ERR_QUOTA_BRANCH_EXCEEDED',
                'title' => 'Kuota Cabang Tercapai',
                'message' => "Batas maksimal cabang untuk paket Anda adalah {$q['max_branches']} cabang (terpakai {$q['used_branches']}). Silakan upgrade paket atau tambah Add-On cabang.",
            ];
        }

        if ($resource === 'warehouses' && $q['max_warehouses'] > 0 && $q['used_warehouses'] >= $q['max_warehouses']) {
            return [
                'code' => 'ERR_QUOTA_WAREHOUSE_EXCEEDED',
                'title' => 'Kuota Gudang Tercapai',
                'message' => "Batas maksimal gudang untuk paket Anda adalah {$q['max_warehouses']} gudang (terpakai {$q['used_warehouses']}). Silakan upgrade paket atau tambah Add-On gudang.",
            ];
        }

        if ($resource === 'cashiers' && $q['used_cashiers'] >= $q['max_cashiers']) {
            return [
                'code' => 'ERR_QUOTA_CASHIER_EXCEEDED',
                'title' => 'Kuota Kasir / Pengguna Tercapai',
                'message' => "Batas maksimal pengguna/kasir untuk paket Anda adalah {$q['max_cashiers']} akun (terpakai {$q['used_cashiers']}). Silakan upgrade paket atau tambah Add-On kasir.",
            ];
        }

        if ($resource === 'products' && $q['max_products'] > 0 && $q['used_products'] >= $q['max_products']) {
            return [
                'code' => 'ERR_QUOTA_PRODUCT_EXCEEDED',
                'title' => 'Kuota Produk Tercapai',
                'message' => "Batas maksimal produk untuk paket Anda adalah {$q['max_products']} SKU (terpakai {$q['used_products']}). Silakan upgrade paket Anda.",
            ];
        }

        if ($resource === 'staff' && $q['max_staff'] > 0 && $q['used_staff'] >= $q['max_staff']) {
            return [
                'code' => 'ERR_QUOTA_STAFF_EXCEEDED',
                'title' => 'Kuota Staf Tercapai',
                'message' => "Batas maksimal staf non-kasir untuk paket Anda adalah {$q['max_staff']} akun (terpakai {$q['used_staff']}). Silakan upgrade paket atau tambah Add-On staf.",
            ];
        }

        if ($resource === 'storage' && ($q['max_storage_gb'] ?? 0) > 0) {
            if ($storageErr = app(CapacityMeteringService::class)->checkStorageQuota($tenantId, 0, (float) $q['max_storage_gb'])) {
                return $storageErr;
            }
        }

        if ($resource === 'transactions' && ($q['max_transactions'] ?? 0) > 0) {
            $usedTx = app(CapacityMeteringService::class)->getMonthlyTransactionCount($tenantId);
            if ($usedTx >= (int) $q['max_transactions']) {
                return [
                    'code' => 'ERR_QUOTA_TRANSACTION_EXCEEDED',
                    'title' => 'Kuota Transaksi Bulanan Tercapai',
                    'message' => "Kuota transaksi bulanan toko Anda telah mencapai batas paket ({$usedTx} / {$q['max_transactions']} transaksi). Silakan upgrade paket atau tambah Add-On transaksi.",
                ];
            }
        }

        return null;
    }

    /**
     * Cek apakah tenant memiliki akses efektif terhadap sebuah feature_key.
     */
    public function hasFeature(int $tenantId, string $featureKey): bool
    {
        $details = $this->getEntitlementDetails($tenantId);

        return (bool) ($details['features'][$featureKey]['enabled'] ?? false);
    }

    /**
     * Daftar feature_key yang efektif aktif untuk tenant (sudah terdeduplikasi).
     *
     * @return array<int, string>
     */
    public function getFeatures(int $tenantId): array
    {
        $details = $this->getEntitlementDetails($tenantId);

        return $details['effective_features'];
    }

    /**
     * Kembalikan detail sumber entitlement untuk satu feature_key pada tenant.
     */
    public function getFeatureSources(int $tenantId, string $featureKey): array
    {
        $details = $this->getEntitlementDetails($tenantId);

        return $details['features'][$featureKey] ?? [
            'feature_key' => $featureKey,
            'enabled' => false,
            'feature_type' => null,
            'is_core' => false,
            'is_active' => false,
            'sources' => [],
            'revoked_by_override' => false,
            'blocked_reason' => 'unknown_feature',
        ];
    }

    /**
     * Kembalikan nilai kuota efektif untuk quota_key tertentu.
     */
    public function getQuota(int $tenantId, string $quotaKey): int|float
    {
        $summary = $this->getQuotasSummary($tenantId);

        return $summary[$quotaKey]['effective'] ?? 0;
    }

    /**
     * Ringkasan seluruh kuota efektif tenant beserta rincian sumbernya
     * (base_plan, capacity_addons, legacy_settings_extra, override_adjustment, effective).
     */
    public function getQuotasSummary(int $tenantId): array
    {
        $subscription = $this->getLatestSubscription($tenantId);
        $planEntitlements = $subscription
            ? DB::table('plan_entitlements')
                ->where('subscription_plan_id', $subscription->subscription_plan_id)
                ->pluck('entitlement_value', 'entitlement_key')
            : collect();

        $legacyMap = [
            'max_branches' => 'addon_extra_branches',
            'max_warehouses' => 'addon_extra_warehouses',
            'max_cashiers' => 'addon_extra_cashiers',
            'max_products' => 'addon_extra_products',
        ];

        $legacySettings = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->whereIn('setting_key', array_values($legacyMap))
            ->pluck('setting_value', 'setting_key');

        $capacityResolution = $this->resolveCapacityAddonDeltas($tenantId);
        $capacityDeltas = $capacityResolution['deltas'];
        $replacesLegacyKeys = $capacityResolution['replaces_legacy_keys'];
        $overrideDeltas = $this->getQuotaOverrideDeltas($tenantId);

        $defaultBases = [
            'max_branches' => $subscription ? 1 : 10,
            'max_warehouses' => $subscription ? max(1, (int) ($planEntitlements['max_branches'] ?? 1)) : 10,
            'max_cashiers' => $subscription ? 2 : 20,
            'max_products' => 0,
            'max_staff' => 0,
            'max_storage_gb' => 0,
            'max_api_requests' => 0,
            'max_transactions' => 0,
        ];

        $meteringReadyKeys = [
            'max_branches' => true,
            'max_warehouses' => true,
            'max_cashiers' => true,
            'max_products' => true,
            'max_staff' => true,
            'max_storage_gb' => true,
            'max_api_requests' => false,
            'max_transactions' => true,
        ];

        $metering = app(CapacityMeteringService::class);
        $storageBytes = $metering->getStorageUsedBytes($tenantId);
        $storageGbUsed = round($storageBytes / (1024 * 1024 * 1024), 4);
        $monthlyTxUsed = $metering->getMonthlyTransactionCount($tenantId);
        $monthlyApiUsed = $metering->getMonthlyApiRequests($tenantId);

        [$usedCashiersCount, $usedStaffCount] = $this->countActiveMembersByRoleGroup($tenantId);

        $usedCounts = [
            'max_branches' => DB::table('branches')->where('tenant_id', $tenantId)->count(),
            'max_warehouses' => DB::table('warehouses')->where('tenant_id', $tenantId)->count(),
            'max_cashiers' => $usedCashiersCount,
            'max_staff' => $usedStaffCount,
            'max_products' => DB::table('products')->where('tenant_id', $tenantId)->count(),
            'max_storage_gb' => $storageGbUsed,
            'max_transactions' => $monthlyTxUsed,
            'max_api_requests' => $monthlyApiUsed,
        ];

        $allKeys = collect(array_keys($defaultBases))
            ->merge($planEntitlements->keys()->filter(fn ($k) => str_starts_with((string) $k, 'max_')))
            ->merge(array_keys($capacityDeltas))
            ->merge(array_keys($overrideDeltas))
            ->unique()
            ->values();

        $summary = [];
        foreach ($allKeys as $key) {
            $base = $subscription && isset($planEntitlements[$key])
                ? $this->toNumeric($planEntitlements[$key])
                : ($defaultBases[$key] ?? 0);

            $legacyKey = $legacyMap[$key] ?? null;
            $legacyExtra = ($legacyKey && empty($replacesLegacyKeys[$key]))
                ? max(0, (int) ($legacySettings[$legacyKey] ?? 0))
                : 0;
            $addonExtra = $capacityDeltas[$key] ?? 0;
            $overrideAdj = $overrideDeltas[$key] ?? 0;

            $isUnlimited = in_array($key, ['max_warehouses', 'max_products', 'max_staff'], true)
                && $base == 0
                && $addonExtra == 0
                && $overrideAdj == 0;

            $rawEffective = $isUnlimited
                ? 0
                : max(0, $base + $legacyExtra + $addonExtra + $overrideAdj);

            $usedVal = $usedCounts[$key] ?? 0;
            $effectiveNorm = $this->normalizeNumber($rawEffective);
            $pct = (!$isUnlimited && $effectiveNorm > 0)
                ? round(($usedVal / $effectiveNorm) * 100, 1)
                : 0;
            $status = $isUnlimited || $effectiveNorm <= 0
                ? 'unlimited'
                : ($usedVal >= $effectiveNorm ? 'exceeded' : ($pct >= 80 ? 'warning' : 'normal'));

            $summary[$key] = [
                'quota_key' => $key,
                'base_plan' => $this->normalizeNumber($base),
                'capacity_addons' => $this->normalizeNumber($addonExtra),
                'legacy_settings_extra' => $legacyExtra,
                'override_adjustment' => $this->normalizeNumber($overrideAdj),
                'is_unlimited' => $isUnlimited,
                'metering_ready' => $meteringReadyKeys[$key] ?? false,
                'effective' => $effectiveNorm,
                'used' => $usedVal,
                'percentage' => $pct,
                'status' => $status,
            ];
        }

        return $summary;
    }

    /**
     * Hitung seluruh Effective Entitlements (Core + Plan + Add-on + Dependencies + Overrides + Quotas + Legacy fallback).
     */
    public function getEntitlementDetails(int $tenantId): array
    {
        $legacy = $this->getEffectiveEntitlements($tenantId);
        $subscription = $this->getLatestSubscription($tenantId);
        $lifecycleState = $legacy['lifecycle_state'];
        $planIsUsable = $subscription !== null
            && in_array($lifecycleState, ['active', 'trial', 'grace_period'], true)
            && !in_array((string) $subscription->status, ['cancelled', 'expired', 'suspended'], true);

        $allFeatures = Schema::hasTable('features')
            ? DB::table('features')->orderBy('id')->get()
            : collect();

        $coreConfigRows = Schema::hasTable('core_feature_configurations')
            ? DB::table('core_feature_configurations')->pluck('is_enabled', 'feature_id')
            : collect();
        $hasDynamicCoreConfig = $coreConfigRows->isNotEmpty();

        $planFeatureIds = ($planIsUsable && Schema::hasTable('plan_features'))
            ? DB::table('plan_features')
                ->where('subscription_plan_id', $subscription->subscription_plan_id)
                ->where('is_enabled', true)
                ->pluck('feature_id')
                ->all()
            : [];
        $hasPlanFeatureRules = $planIsUsable && Schema::hasTable('plan_features')
            && DB::table('plan_features')
                ->where('subscription_plan_id', $subscription->subscription_plan_id)
                ->exists();
        $planFeatureSet = array_flip($planFeatureIds);

        $addonResolution = $this->resolveTenantAddons($tenantId);
        $addonFeatureSources = $addonResolution['feature_sources'];

        $activeOverrides = $this->getActiveOverrides($tenantId);
        $grantOverrides = $activeOverrides
            ->where('override_type', 'feature_grant')
            ->groupBy('target_key');
        $revokeOverrides = $activeOverrides
            ->where('override_type', 'feature_revoke')
            ->groupBy('target_key');

        $featuresMap = [];
        $effectiveFeatures = [];

        foreach ($allFeatures as $feature) {
            $key = $feature->feature_key;
            $sources = [];

            $isEligible = $lifecycleState !== 'suspended'
                && (bool) $feature->is_active
                && $feature->feature_type !== 'future';
            $isCoreFeature = $hasDynamicCoreConfig
                ? (bool) ($coreConfigRows[$feature->id] ?? false)
                : (bool) $feature->is_core;

            if ($isEligible && $isCoreFeature) {
                $sources[] = [
                    'source' => 'core',
                    'label' => $hasDynamicCoreConfig ? 'Core Feature Configuration' : 'Core System',
                ];
            }

            if ($isEligible && isset($planFeatureSet[$feature->id])) {
                $sources[] = [
                    'source' => 'plan',
                    'plan_code' => $subscription->plan_code,
                    'plan_name' => $subscription->plan_name,
                ];
            } elseif (
                $isEligible
                && $planIsUsable
                && !$hasPlanFeatureRules
                && !$isCoreFeature
                && strtoupper((string) ($subscription->plan_code ?? '')) !== 'FREE'
            ) {
                $sources[] = [
                    'source' => 'legacy_plan_fallback',
                    'plan_code' => $subscription->plan_code,
                    'plan_name' => $subscription->plan_name,
                ];
            }

            if ($isEligible && isset($addonFeatureSources[$feature->id])) {
                foreach ($addonFeatureSources[$feature->id] as $addonSrc) {
                    $sources[] = $addonSrc;
                }
            }

            if ($isEligible && $grantOverrides->has($key)) {
                foreach ($grantOverrides->get($key) as $ov) {
                    $sources[] = [
                        'source' => 'override',
                        'override_id' => (int) $ov->id,
                        'override_type' => 'feature_grant',
                        'reason' => $ov->reason,
                        'starts_at' => $ov->starts_at,
                        'expires_at' => $ov->expires_at,
                    ];
                }
            }

            $revokedByOverride = false;
            if ($revokeOverrides->has($key)) {
                $revokedByOverride = true;
                foreach ($revokeOverrides->get($key) as $ov) {
                    $sources[] = [
                        'source' => 'override',
                        'override_id' => (int) $ov->id,
                        'override_type' => 'feature_revoke',
                        'reason' => $ov->reason,
                        'starts_at' => $ov->starts_at,
                        'expires_at' => $ov->expires_at,
                    ];
                }
            }

            $blockedReason = null;
            if ($feature->feature_type === 'future') {
                $blockedReason = 'future_feature';
            } elseif (!(bool) $feature->is_active) {
                $blockedReason = 'inactive_feature';
            } elseif ($revokedByOverride) {
                $blockedReason = 'revoked_by_override';
            }

            $hasGrantSource = collect($sources)->contains(function ($s) {
                return ($s['source'] ?? '') !== 'override' || ($s['override_type'] ?? '') === 'feature_grant';
            });

            $enabled = $isEligible && !$revokedByOverride && $hasGrantSource;

            if ($enabled) {
                $effectiveFeatures[] = $key;
            }

            $featuresMap[$key] = [
                'feature_key' => $key,
                'name' => $feature->name,
                'feature_type' => $feature->feature_type,
                'is_core' => $isCoreFeature,
                'is_legacy_core' => (bool) $feature->is_core,
                'is_active' => (bool) $feature->is_active,
                'enabled' => $enabled,
                'sources' => $sources,
                'revoked_by_override' => $revokedByOverride,
                'blocked_reason' => $blockedReason,
            ];
        }

        sort($effectiveFeatures);

        $hasPlanModuleRules = $subscription
            ? DB::table('plan_modules')->where('subscription_plan_id', $subscription->subscription_plan_id)->exists()
            : false;

        return [
            'tenant_id' => $tenantId,
            'lifecycle_state' => $lifecycleState,
            'plan' => $legacy['plan'],
            'effective_features' => $effectiveFeatures,
            'features' => $featuresMap,
            'addons' => $addonResolution['addons'],
            'quotas' => $this->getQuotasSummary($tenantId),
            'overrides' => $activeOverrides->map(fn ($ov) => [
                'id' => (int) $ov->id,
                'override_type' => $ov->override_type,
                'target_key' => $ov->target_key,
                'value' => $ov->value !== null ? $this->normalizeNumber((float) $ov->value) : null,
                'reason' => $ov->reason,
                'starts_at' => $ov->starts_at,
                'expires_at' => $ov->expires_at,
            ])->values()->all(),
            'legacy_fallback' => [
                'used_plan_modules_fallback' => !$hasPlanModuleRules,
                'modules' => $legacy['modules'],
            ],
        ];
    }

    private function getLatestSubscription(int $tenantId): ?object
    {
        return DB::table('tenant_subscriptions as ts')
            ->leftJoin('subscription_plans as sp', 'sp.id', '=', 'ts.subscription_plan_id')
            ->where('ts.tenant_id', $tenantId)
            ->orderByDesc('ts.id')
            ->select(
                'ts.*',
                'sp.code as plan_code',
                'sp.name as plan_name',
                'sp.price_monthly',
                'sp.price_yearly'
            )
            ->first();
    }

    private function getActiveTenantAddonsRaw(int $tenantId): Collection
    {
        if (!Schema::hasTable('tenant_addons') || !Schema::hasTable('addon_products')) {
            return collect();
        }

        $now = now();

        return DB::table('tenant_addons as ta')
            ->join('addon_products as ap', 'ap.id', '=', 'ta.addon_product_id')
            ->where('ta.tenant_id', $tenantId)
            ->where('ta.status', 'active')
            ->where('ap.is_active', true)
            ->where(function ($q) use ($now) {
                $q->whereNull('ta.starts_at')->orWhere('ta.starts_at', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('ta.expires_at')->orWhere('ta.expires_at', '>=', $now);
            })
            ->select(
                'ta.id as tenant_addon_id',
                'ta.addon_product_id',
                'ta.quantity',
                'ta.metadata as tenant_addon_metadata',
                'ta.starts_at',
                'ta.expires_at',
                'ap.addon_code',
                'ap.name as addon_name',
                'ap.addon_type'
            )
            ->get();
    }

    /**
     * Resolusi add-on aktif tenant beserta validasi dependency (`requires` vs `recommended`).
     */
    private function resolveTenantAddons(int $tenantId): array
    {
        $rawAddons = $this->getActiveTenantAddonsRaw($tenantId);
        if ($rawAddons->isEmpty()) {
            return [
                'addons' => [],
                'valid_addon_ids' => [],
                'feature_sources' => [],
            ];
        }

        $assignedIds = $rawAddons->pluck('addon_product_id')->unique()->values()->all();

        $dependencies = Schema::hasTable('addon_dependencies')
            ? DB::table('addon_dependencies as ad')
                ->join('addon_products as req', 'req.id', '=', 'ad.required_addon_product_id')
                ->whereIn('ad.addon_product_id', $assignedIds)
                ->select(
                    'ad.addon_product_id',
                    'ad.required_addon_product_id',
                    'ad.dependency_type',
                    'req.addon_code as required_addon_code',
                    'req.name as required_addon_name',
                    'req.is_active as required_is_active'
                )
                ->get()
                ->groupBy('addon_product_id')
            : collect();

        // Iteratively resolve valid add-ons so chained `requires` dependencies work deterministically
        $validSet = array_flip($assignedIds);
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach (array_keys($validSet) as $addonId) {
                $reqs = ($dependencies->get($addonId) ?? collect())
                    ->where('dependency_type', 'requires');

                foreach ($reqs as $req) {
                    if (!isset($validSet[$req->required_addon_product_id]) || !(bool) $req->required_is_active) {
                        unset($validSet[$addonId]);
                        $changed = true;
                        break;
                    }
                }
            }
        }

        $validAddonIds = array_keys($validSet);
        $featureSources = [];

        if (!empty($validAddonIds) && Schema::hasTable('addon_entitlements')) {
            $entitlementRows = DB::table('addon_entitlements as ae')
                ->join('addon_products as ap', 'ap.id', '=', 'ae.addon_product_id')
                ->whereIn('ae.addon_product_id', $validAddonIds)
                ->where('ae.entitlement_type', 'feature')
                ->whereNotNull('ae.feature_id')
                ->select('ae.feature_id', 'ap.id as addon_product_id', 'ap.addon_code', 'ap.name as addon_name')
                ->get();

            foreach ($entitlementRows as $row) {
                $featureSources[$row->feature_id][] = [
                    'source' => 'addon',
                    'addon_product_id' => (int) $row->addon_product_id,
                    'addon_code' => $row->addon_code,
                    'addon_name' => $row->addon_name,
                ];
            }
        }

        $addonsSummary = $rawAddons->map(function ($row) use ($dependencies, $validSet) {
            $deps = $dependencies->get($row->addon_product_id) ?? collect();
            $missingReqs = $deps->where('dependency_type', 'requires')
                ->filter(fn ($d) => !isset($validSet[$d->required_addon_product_id]) || !(bool) $d->required_is_active)
                ->map(fn ($d) => [
                    'addon_code' => $d->required_addon_code,
                    'addon_name' => $d->required_addon_name,
                ])
                ->values()
                ->all();

            $recommended = $deps->where('dependency_type', 'recommended')
                ->map(fn ($d) => [
                    'addon_code' => $d->required_addon_code,
                    'addon_name' => $d->required_addon_name,
                    'is_active_on_tenant' => isset($validSet[$d->required_addon_product_id]),
                ])
                ->values()
                ->all();

            return [
                'tenant_addon_id' => (int) $row->tenant_addon_id,
                'addon_product_id' => (int) $row->addon_product_id,
                'addon_code' => $row->addon_code,
                'addon_name' => $row->addon_name,
                'addon_type' => $row->addon_type,
                'quantity' => (int) $row->quantity,
                'dependency_status' => empty($missingReqs) ? 'satisfied' : 'blocked',
                'missing_requirements' => $missingReqs,
                'recommended_addons' => $recommended,
                'starts_at' => $row->starts_at,
                'expires_at' => $row->expires_at,
            ];
        })->values()->all();

        return [
            'addons' => $addonsSummary,
            'valid_addon_ids' => $validAddonIds,
            'feature_sources' => $featureSources,
        ];
    }

    /**
     * @return array{deltas: array<string, float>, replaces_legacy_keys: array<string, bool>}
     */
    private function resolveCapacityAddonDeltas(int $tenantId): array
    {
        $rawAddons = $this->getActiveTenantAddonsRaw($tenantId)
            ->where('addon_type', 'capacity');

        if ($rawAddons->isEmpty() || !Schema::hasTable('addon_entitlements')) {
            return [
                'deltas' => [],
                'replaces_legacy_keys' => [],
            ];
        }

        $addonIds = $rawAddons->pluck('addon_product_id')->unique()->values()->all();
        $qtyByAddonId = $rawAddons->groupBy('addon_product_id')
            ->map(fn ($rows) => (int) $rows->sum('quantity'));

        $replacesLegacyByAddonId = $rawAddons->groupBy('addon_product_id')
            ->map(function ($rows) {
                return $rows->contains(function ($r) {
                    $meta = is_string($r->tenant_addon_metadata ?? null)
                        ? json_decode($r->tenant_addon_metadata, true)
                        : ($r->tenant_addon_metadata ?? []);

                    return !empty($meta['replaces_legacy_setting']);
                });
            });

        $entitlements = DB::table('addon_entitlements')
            ->whereIn('addon_product_id', $addonIds)
            ->where('entitlement_type', 'quota')
            ->get();

        $deltas = [];
        $replacesLegacyKeys = [];
        foreach ($entitlements as $ent) {
            $qty = $qtyByAddonId[$ent->addon_product_id] ?? 1;
            $val = (float) ($ent->entitlement_value ?? 0) * $qty;
            $deltas[$ent->entitlement_key] = ($deltas[$ent->entitlement_key] ?? 0.0) + $val;

            if (!empty($replacesLegacyByAddonId[$ent->addon_product_id])) {
                $replacesLegacyKeys[$ent->entitlement_key] = true;
            }
        }

        return [
            'deltas' => $deltas,
            'replaces_legacy_keys' => $replacesLegacyKeys,
        ];
    }

    /**
     * @return array<string, float>
     */
    private function getCapacityAddonDeltas(int $tenantId): array
    {
        return $this->resolveCapacityAddonDeltas($tenantId)['deltas'];
    }

    private function getActiveOverrides(int $tenantId): Collection
    {
        if (!Schema::hasTable('tenant_entitlement_overrides')) {
            return collect();
        }

        $now = now();

        return DB::table('tenant_entitlement_overrides')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($q) use ($now) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>=', $now);
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<string, float>
     */
    private function getQuotaOverrideDeltas(int $tenantId): array
    {
        $overrides = $this->getActiveOverrides($tenantId)
            ->where('override_type', 'quota_adjustment');

        $deltas = [];
        foreach ($overrides as $ov) {
            $deltas[$ov->target_key] = ($deltas[$ov->target_key] ?? 0.0) + (float) ($ov->value ?? 0);
        }

        return $deltas;
    }

    /**
     * Hitung jumlah anggota aktif kasir vs staf non-kasir berdasarkan peran per-tenant
     * (user_role_assignments), dengan fallback ke users.role jika belum ada assignment.
     *
     * @return array{0: int, 1: int} [usedCashiers, usedStaff]
     */
    private function countActiveMembersByRoleGroup(int $tenantId): array
    {
        $members = DB::table('tenant_users as tu')
            ->join('users as u', 'u.id', '=', 'tu.user_id')
            ->where('tu.tenant_id', $tenantId)
            ->where('tu.membership_status', 'active')
            ->whereRaw("LOWER(COALESCE(u.status, 'active')) = 'active'")
            ->select('u.id as user_id', 'u.role as global_role')
            ->get();

        if ($members->isEmpty()) {
            return [0, 0];
        }

        $assignedRolesByUser = DB::table('user_role_assignments as ura')
            ->join('roles as r', 'r.id', '=', 'ura.role_id')
            ->where('ura.tenant_id', $tenantId)
            ->whereIn('ura.user_id', $members->pluck('user_id')->all())
            ->select('ura.user_id', 'r.name as role_name')
            ->get()
            ->groupBy('user_id');

        $cashiers = 0;
        $staff = 0;

        foreach ($members as $member) {
            $assignments = $assignedRolesByUser->get($member->user_id);
            if ($assignments && $assignments->isNotEmpty()) {
                $roles = $assignments->pluck('role_name')->map(fn ($r) => strtolower((string) $r))->all();
                $isCashierOnly = count($roles) === 1 && $roles[0] === 'cashier';
            } else {
                $isCashierOnly = strtolower((string) ($member->global_role ?? '')) === 'cashier';
            }

            if ($isCashierOnly) {
                $cashiers++;
            } else {
                $staff++;
            }
        }

        return [$cashiers, $staff];
    }

    private function toNumeric(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    private function normalizeNumber(float $value): int|float
    {
        return fmod($value, 1.0) === 0.0 ? (int) $value : round($value, 4);
    }
}
