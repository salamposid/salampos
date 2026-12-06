<?php

namespace App\Modules\Platform\Application\Services;

use App\Modules\SaaS\Application\Services\ExperienceConfigurationService;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use App\Modules\SaaS\Application\Services\TenantEntitlementService;
use App\Modules\SaaS\Application\Services\TenantOnboardingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class DemoTenantProvisioningService
{
    public const DEMO_SPECS = [
        [
            'name' => 'SalamPOS Demo Simple',
            'slug' => 'salampos-demo-simple',
            'business_code' => 'DEMO-SIMPLE',
            'experience_mode' => 'simple',
            'plan_code' => 'PRO',
            'city' => 'Jakarta',
            'business_type' => 'retail',
            'owner_name' => 'System Demo Simple',
            'owner_email' => 'demo-simple@platform.salampos.internal',
        ],
        [
            'name' => 'SalamPOS Demo Business',
            'slug' => 'salampos-demo-business',
            'business_code' => 'DEMO-BUSINESS',
            'experience_mode' => 'business',
            'plan_code' => 'BUSINESS',
            'city' => 'Bandung',
            'business_type' => 'retail',
            'owner_name' => 'System Demo Business',
            'owner_email' => 'demo-business@platform.salampos.internal',
        ],
        [
            'name' => 'SalamPOS Demo Professional',
            'slug' => 'salampos-demo-professional',
            'business_code' => 'DEMO-PRO',
            'experience_mode' => 'professional',
            'plan_code' => 'ENTERPRISE',
            'city' => 'Surabaya',
            'business_type' => 'retail',
            'owner_name' => 'System Demo Professional',
            'owner_email' => 'demo-professional@platform.salampos.internal',
        ],
    ];

    public function __construct(
        protected TenantOnboardingService $onboardingService,
        protected ExperienceConfigurationService $experienceService,
        protected TenantEntitlementService $entitlementService
    ) {}

    /**
     * Provisioning idempoten ketiga tenant Platform Demo Environment.
     * Aman dijalankan berulang kali tanpa menyentuh tenant pelanggan atau tenant ID 1.
     *
     * @return array<int, array<string, mixed>>
     */
    public function provisionAll(): array
    {
        $results = [];
        foreach (self::DEMO_SPECS as $spec) {
            $results[] = $this->provisionOne($spec);
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function provisionOne(array $spec): array
    {
        return DB::transaction(function () use ($spec) {
            $slug = (string) $spec['slug'];
            $businessCode = (string) $spec['business_code'];

            $existing = DB::table('tenants')
                ->where('slug', $slug)
                ->orWhere('business_code', $businessCode)
                ->first();

            if ($existing) {
                if ((int) $existing->id === 1 || !(bool) $existing->is_platform_demo) {
                    throw new RuntimeException(
                        "Konflik identitas demo: tenant #{$existing->id} ({$existing->slug}) bukan tenant demo platform resmi dan tidak boleh diubah."
                    );
                }

                $tenantId = (int) $existing->id;
                $this->ensureDemoBaseline($tenantId, $spec);
                $action = 'verified';
            } else {
                // Pastikan email owner demo belum dipakai user pelanggan
                $ownerEmail = (string) $spec['owner_email'];
                if (DB::table('users')->where('email', $ownerEmail)->exists()) {
                    $ownerEmail = str_replace('@', '+' . strtolower(Str::random(4)) . '@', $ownerEmail);
                }

                $onboarded = $this->onboardingService->registerTenant([
                    'owner_name' => $spec['owner_name'],
                    'email' => $ownerEmail,
                    'phone' => '08000000000',
                    'password' => Str::random(32),
                    'store_name' => $spec['name'],
                    'business_type' => $spec['business_type'],
                    'city' => $spec['city'],
                    'experience_mode' => $spec['experience_mode'],
                    'plan_code' => $spec['plan_code'],
                ]);

                $tenantId = (int) $onboarded['tenant']->id;
                if ($tenantId === 1) {
                    throw new RuntimeException('Tenant ID 1 tidak boleh ditandai sebagai tenant demo.');
                }

                DB::table('tenants')->where('id', $tenantId)->update([
                    'name' => $spec['name'],
                    'slug' => $slug,
                    'business_code' => $businessCode,
                    'status' => 'active',
                    'is_platform_demo' => true,
                    'updated_at' => now(),
                ]);

                $this->ensureDemoBaseline($tenantId, $spec);
                $action = 'created';

                TenantAuditLogger::logPlatform(
                    null,
                    $tenantId,
                    'DEMO_TENANT_PROVISIONED',
                    "Tenant demo \"{$spec['name']}\" ({$slug}) berhasil di-provision pada mode {$spec['experience_mode']}.",
                    'important',
                    'Tenant',
                    $tenantId,
                    [
                        'slug' => $slug,
                        'business_code' => $businessCode,
                        'experience_mode' => $spec['experience_mode'],
                        'plan_code' => $spec['plan_code'],
                    ]
                );
            }

            $tenant = DB::table('tenants')->where('id', $tenantId)->first();
            $mainBranch = DB::table('branches')->where('tenant_id', $tenantId)->orderByDesc('is_main_branch')->orderBy('id')->first();
            $mainWarehouse = DB::table('warehouses')->where('tenant_id', $tenantId)->orderByDesc('is_default')->orderBy('id')->first();
            $entitlements = $this->entitlementService->getEffectiveEntitlements($tenantId);

            return [
                'action' => $action,
                'id' => $tenantId,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'business_code' => $tenant->business_code,
                'is_platform_demo' => (bool) $tenant->is_platform_demo,
                'status' => $tenant->status,
                'experience_mode' => $this->experienceService->getTenantMode($tenantId),
                'plan_code' => $entitlements['plan']['code'] ?? null,
                'plan_name' => $entitlements['plan']['name'] ?? null,
                'main_branch_id' => $mainBranch ? (int) $mainBranch->id : null,
                'main_warehouse_id' => $mainWarehouse ? (int) $mainWarehouse->id : null,
            ];
        });
    }

    /**
     * Pastikan status aktif, Experience Mode, subscription aktif, dan relasi branch_warehouse konsisten.
     *
     * @param array<string, mixed> $spec
     */
    private function ensureDemoBaseline(int $tenantId, array $spec): void
    {
        if (DB::table('tenants')->where('id', $tenantId)->value('status') !== 'active') {
            DB::table('tenants')->where('id', $tenantId)->update([
                'status' => 'active',
                'updated_at' => now(),
            ]);
        }

        if ($this->experienceService->getTenantMode($tenantId) !== $spec['experience_mode']) {
            $this->experienceService->updateTenantMode($tenantId, (string) $spec['experience_mode']);
        }

        // Pastikan subscription aktif tanpa kedaluwarsa selama masa demo
        $plan = DB::table('subscription_plans')->where('code', $spec['plan_code'])->first()
            ?? DB::table('subscription_plans')->where('code', 'TRIAL')->first();

        if ($plan) {
            $sub = DB::table('tenant_subscriptions')
                ->where('tenant_id', $tenantId)
                ->orderByDesc('id')
                ->first();

            if ($sub) {
                DB::table('tenant_subscriptions')->where('id', $sub->id)->update([
                    'subscription_plan_id' => $plan->id,
                    'status' => 'active',
                    'end_date' => now()->addYears(10),
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('tenant_subscriptions')->insert([
                    'tenant_id' => $tenantId,
                    'subscription_plan_id' => $plan->id,
                    'start_date' => now(),
                    'end_date' => now()->addYears(10),
                    'billing_cycle' => 'yearly',
                    'status' => 'active',
                    'auto_renew' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // Pastikan gudang utama terhubung ke cabang utama via branch_warehouse
        $mainBranchId = DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_main_branch')
            ->orderBy('id')
            ->value('id');
        $mainWarehouseId = DB::table('warehouses')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->value('id');

        if ($mainBranchId && $mainWarehouseId) {
            $bwExists = DB::table('branch_warehouse')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $mainBranchId)
                ->where('warehouse_id', $mainWarehouseId)
                ->exists();

            if (!$bwExists) {
                DB::table('branch_warehouse')->insert([
                    'tenant_id' => $tenantId,
                    'branch_id' => $mainBranchId,
                    'warehouse_id' => $mainWarehouseId,
                    'is_default' => true,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
}
