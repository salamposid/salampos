<?php

namespace App\Modules\SaaS\Application\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class TenantEntitlementService
{
    public const DEFAULT_GRACE_PERIOD_DAYS = 5;

    public function ensureCanonicalModules(): void
    {
        if (DB::table('modules')->count() > 0) {
            return;
        }

        $defaults = [
            ['code' => 'pos_sales', 'name' => 'Kasir POS & Penjualan', 'description' => 'Transaksi kasir, shift, retur, dan struk thermal', 'is_core' => true],
            ['code' => 'catalog', 'name' => 'Master Katalog Produk', 'description' => 'Produk, varian, harga cabang, dan barcode', 'is_core' => true],
            ['code' => 'inventory', 'name' => 'Stok & Gudang FIFO', 'description' => 'Multi-gudang, kartu stok, dan stok opname', 'is_core' => true],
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
        $graceDays = $subscription
            ? max(0, (int) ($entitlements['grace_period_days'] ?? self::DEFAULT_GRACE_PERIOD_DAYS))
            : self::DEFAULT_GRACE_PERIOD_DAYS;

        $maxBranches = $baseBranches + $extraBranches;
        $maxWarehouses = $baseWarehouses > 0 ? ($baseWarehouses + $extraWarehouses) : 0;
        $maxCashiers = $baseCashiers + $extraCashiers;
        $maxProducts = $baseProducts > 0 ? ($baseProducts + $extraProducts) : 0;

        $usedBranches = DB::table('branches')->where('tenant_id', $tenantId)->count();
        $usedWarehouses = DB::table('warehouses')->where('tenant_id', $tenantId)->count();
        $usedCashiers = DB::table('tenant_users')
            ->where('tenant_id', $tenantId)
            ->where('membership_status', 'active')
            ->count();
        $usedProducts = DB::table('products')->where('tenant_id', $tenantId)->count();

        // Lifecycle & Grace Period calculation
        $lifecycleState = 'active';
        $graceUntil = null;
        $daysRemaining = null;

        if ($tenant && $tenant->status === 'suspended') {
            $lifecycleState = 'suspended';
        } elseif ($subscription) {
            if ($subscription->status === 'suspended') {
                $lifecycleState = 'suspended';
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
        $allModules = DB::table('modules')->where('is_active', true)->orderBy('id')->get();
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

        return null;
    }
}
