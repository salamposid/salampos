<?php

namespace App\Modules\SaaS\Application\Services;

use App\Core\Support\PhoneNumber;
use App\Models\User;
use App\Modules\CRM\Application\Services\LoyaltyPointService;
use App\Modules\Finance\Application\Services\StandardCoaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class TenantOnboardingService
{
    public function __construct(
        protected StandardCoaService $coaService,
        protected LoyaltyPointService $loyaltyService,
        protected ExperienceConfigurationService $experienceService
    ) {}

    /**
     * Daftarkan organisasi/toko baru beserta Owner, cabang utama, gudang,
     * paket langganan, dan data master awal agar toko langsung siap bertransaksi.
     */
    public function registerTenant(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $ownerName = trim((string) $data['owner_name']);
            $email = strtolower(trim((string) $data['email']));
            $rawPhone = isset($data['phone']) ? trim((string) $data['phone']) : '';
            $normalizedPhone = $rawPhone !== '' ? (PhoneNumber::normalizeE164($rawPhone) ?? $rawPhone) : null;
            $storeName = trim((string) $data['store_name']);
            $businessType = (string) ($data['business_type'] ?? 'retail');
            $city = trim((string) ($data['city'] ?? ''));
            $rawExperienceMode = isset($data['experience_mode']) ? strtolower(trim((string) $data['experience_mode'])) : '';
            $experienceMode = $rawExperienceMode !== '' ? $rawExperienceMode : 'simple';
            $planCode = strtoupper((string) ($data['plan_code'] ?? 'trial'));

            // 1. Buat akun Pemilik Toko (Owner)
            $owner = User::create([
                'name' => $ownerName,
                'email' => $email,
                'phone' => $normalizedPhone,
                'role' => 'owner',
                'status' => 'active',
                'password' => Hash::make((string) $data['password']),
                'email_verified_at' => now(),
            ]);

            // 2. Buat slug & business_code unik untuk toko (hindari subdomain terlarang)
            $reservedSlugs = config('app.reserved_subdomains', ['www', 'api', 'app', 'console', 'toko']);
            $baseSlug = Str::slug($storeName) ?: 'toko';
            $slug = in_array($baseSlug, $reservedSlugs, true) ? $baseSlug . '-store' : $baseSlug;
            while (
                in_array($slug, $reservedSlugs, true) ||
                DB::table('tenants')->where('slug', $slug)->exists()
            ) {
                $slug = $baseSlug . '-' . strtolower(Str::random(4));
            }

            do {
                $businessCode = 'SLM-' . strtoupper(Str::random(6));
            } while (DB::table('tenants')->where('business_code', $businessCode)->exists());

            $tenantId = DB::table('tenants')->insertGetId([
                'name' => $storeName,
                'slug' => $slug,
                'business_code' => $businessCode,
                'owner_user_id' => $owner->id,
                'email' => $email,
                'phone' => $normalizedPhone ?? '-',
                'address' => $city !== '' ? $city : null,
                'timezone' => 'Asia/Jakarta',
                'currency' => 'IDR',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 3. Cabang Utama & Gudang Utama
            $branchName = $city !== '' ? "Cabang Utama {$city}" : 'Cabang Utama';
            $branchId = DB::table('branches')->insertGetId([
                'tenant_id' => $tenantId,
                'branch_code' => 'BR-001',
                'name' => $branchName,
                'branch_type' => 'store',
                'phone' => $normalizedPhone,
                'email' => $email,
                'address' => $city !== '' ? $city : null,
                'timezone' => 'Asia/Jakarta',
                'is_main_branch' => true,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('warehouses')->insertGetId([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'warehouse_code' => 'WH-001',
                'name' => 'Gudang Toko Utama',
                'warehouse_type' => 'sales',
                'address' => $city !== '' ? $city : null,
                'is_default' => true,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 4. Keanggotaan Tenant, Akses Cabang & Role Standar
            DB::table('tenant_users')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $owner->id,
                'membership_status' => 'active',
                'joined_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('user_branch_access')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $owner->id,
                'branch_id' => $branchId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $rolesToSeed = [
                ['name' => 'owner', 'description' => 'Pemilik Utama Toko'],
                ['name' => 'admin', 'description' => 'Administrator Tenant'],
                ['name' => 'supervisor', 'description' => 'Supervisor / Kepala Cabang'],
                ['name' => 'cashier', 'description' => 'Kasir Operasional POS'],
            ];
            $ownerRoleId = null;
            foreach ($rolesToSeed as $roleRow) {
                $rid = DB::table('roles')->insertGetId([
                    'tenant_id' => $tenantId,
                    'name' => $roleRow['name'],
                    'description' => $roleRow['description'],
                    'is_system' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                if ($roleRow['name'] === 'owner') {
                    $ownerRoleId = $rid;
                }
            }

            if ($ownerRoleId !== null) {
                DB::table('user_role_assignments')->insert([
                    'tenant_id' => $tenantId,
                    'user_id' => $owner->id,
                    'role_id' => $ownerRoleId,
                    'branch_id' => $branchId,
                    'assigned_by' => $owner->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // 5. Paket Langganan (Subscription Plan & Tenant Subscription)
            $planCatalog = [
                'TRIAL' => [
                    'name' => 'Uji Coba Gratis 14 Hari',
                    'description' => 'Akses penuh fitur Pro selama 14 hari tanpa biaya.',
                    'price_monthly' => 0,
                    'price_yearly' => 0,
                ],
                'STARTER' => [
                    'name' => 'Paket Starter',
                    'description' => '1 Cabang Toko, 2 Kasir, POS Kasir Cepat.',
                    'price_monthly' => 150000,
                    'price_yearly' => 1500000,
                ],
                'PRO' => [
                    'name' => 'Paket Pro Bisnis',
                    'description' => 'Hingga 3 Cabang, Multi-gudang, CRM & Limit Tempo.',
                    'price_monthly' => 250000,
                    'price_yearly' => 2500000,
                ],
            ];

            if (!isset($planCatalog[$planCode])) {
                $planCode = 'TRIAL';
            }

            $plan = DB::table('subscription_plans')->where('code', $planCode)->first();
            if (!$plan) {
                $planMeta = $planCatalog[$planCode];
                $planId = DB::table('subscription_plans')->insertGetId([
                    'code' => $planCode,
                    'name' => $planMeta['name'],
                    'description' => $planMeta['description'],
                    'price_monthly' => $planMeta['price_monthly'],
                    'price_yearly' => $planMeta['price_yearly'],
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $plan = DB::table('subscription_plans')->where('id', $planId)->first();
            }

            $isTrial = $planCode === 'TRIAL';
            $trialDays = (int) (DB::table('plan_entitlements')
                ->where('subscription_plan_id', $plan->id)
                ->where('entitlement_key', 'trial_days')
                ->value('entitlement_value') ?? 14);
            $trialDays = max(1, $trialDays);
            $subStart = now();
            $subEnd = $isTrial ? now()->addDays($trialDays) : now()->addMonth();

            $subscriptionId = DB::table('tenant_subscriptions')->insertGetId([
                'tenant_id' => $tenantId,
                'subscription_plan_id' => $plan->id,
                'start_date' => $subStart,
                'end_date' => $subEnd,
                'billing_cycle' => 'monthly',
                'status' => $isTrial ? 'trial' : 'active',
                'auto_renew' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 6. Data Master Awal (Satuan, Harga, Guest, Laci Kasir, Metode Bayar, Pajak, COA, Loyalty, Kanal)
            $defaultUnits = [
                ['symbol' => 'PCS', 'name' => 'Pieces', 'category' => 'quantity'],
                ['symbol' => 'BTL', 'name' => 'Botol', 'category' => 'quantity'],
                ['symbol' => 'BKS', 'name' => 'Bungkus', 'category' => 'quantity'],
                ['symbol' => 'DUS', 'name' => 'Dus', 'category' => 'quantity'],
                ['symbol' => 'KG', 'name' => 'Kilogram', 'category' => 'weight'],
            ];
            foreach ($defaultUnits as $u) {
                DB::table('units')->insert([
                    'tenant_id' => $tenantId,
                    'unit_symbol' => $u['symbol'],
                    'unit_name' => $u['name'],
                    'unit_category' => $u['category'],
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('price_lists')->insert([
                'tenant_id' => $tenantId,
                'code' => 'PL-RETAIL',
                'name' => 'Harga Retail Toko',
                'currency' => 'IDR',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('customers')->insert([
                'tenant_id' => $tenantId,
                'customer_code' => 'CUST-GUEST',
                'customer_type' => 'individual',
                'name' => 'Pelanggan Umum',
                'display_name' => 'Guest',
                'is_general_guest' => true,
                'is_active' => true,
                'verification_status' => 'approved',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('cash_registers')->insert([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'code' => 'REG-01',
                'name' => 'Laci Kasir Utama 01',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $paymentMethods = [
                ['code' => 'CASH', 'name' => 'Tunai (Cash)', 'type' => 'cash', 'is_cash' => true, 'sort_order' => 1],
                ['code' => 'TRANSFER', 'name' => 'Transfer Bank', 'type' => 'bank_transfer', 'is_cash' => false, 'sort_order' => 2],
                ['code' => 'QRIS', 'name' => 'QRIS', 'type' => 'qr', 'is_cash' => false, 'sort_order' => 3],
                ['code' => 'TEMPO', 'name' => 'Tempo / Kredit B2B', 'type' => 'credit_tempo', 'is_cash' => false, 'sort_order' => 4],
            ];
            foreach ($paymentMethods as $pm) {
                DB::table('payment_methods')->insert([
                    'tenant_id' => $tenantId,
                    'code' => $pm['code'],
                    'name' => $pm['name'],
                    'type' => $pm['type'],
                    'is_cash' => $pm['is_cash'],
                    'sort_order' => $pm['sort_order'],
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $taxCatId = DB::table('tax_categories')->insertGetId([
                'tenant_id' => $tenantId,
                'code' => 'PPN',
                'name' => 'Pajak Pertambahan Nilai',
                'description' => 'Pajak Pertambahan Nilai Standar',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $taxRateId = DB::table('tax_rates')->insertGetId([
                'tenant_id' => $tenantId,
                'tax_category_id' => $taxCatId,
                'name' => $businessType === 'fnb' ? 'PB1 10%' : 'PPN 11%',
                'rate' => $businessType === 'fnb' ? 10.0000 : 11.0000,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('tax_rules')->insert([
                'tenant_id' => $tenantId,
                'tax_rate_id' => $taxRateId,
                'name' => 'Aturan Pajak Penjualan',
                'scope' => 'sales',
                'is_inclusive' => false,
                'priority' => 1,
                'is_compound' => false,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('calculation_rounding_rules')->insert([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'currency_code' => 'IDR',
                'rounding_method' => 'nearest',
                'rounding_unit' => 100.0000,
                'apply_to_cash_only' => true,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Pengaturan operasional awal sesuai karakteristik usaha
            DB::table('tenant_settings')->insert([
                'tenant_id' => $tenantId,
                'setting_key' => 'store_operational_settings',
                'setting_value' => json_encode([
                    'business_type' => $businessType,
                    'city' => $city,
                    'slogan' => '',
                    'receipt_footer' => 'Terima kasih atas kunjungan Anda!',
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Simpan Experience Mode awal dalam transaksi database yang sama (default: simple untuk tenant baru)
            $this->experienceService->updateTenantMode($tenantId, $experienceMode, $owner->id);

            // Kanal POS & Webstore + Program Loyalty + COA SAK EMKM
            DB::table('sales_channels')->insert([
                [
                    'tenant_id' => $tenantId,
                    'code' => 'POS-STORE',
                    'name' => 'Kanal Kasir Toko Fisik',
                    'channel_type' => 'pos',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'tenant_id' => $tenantId,
                    'code' => 'WEBSTORE',
                    'name' => 'Webstore SalamPOS',
                    'channel_type' => 'webstore',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ]);

            $this->coaService->setupStandardAccounts($tenantId, $branchId);
            $this->loyaltyService->getActiveProgram($tenantId);

            $tenant = DB::table('tenants')->where('id', $tenantId)->first();
            $branch = DB::table('branches')->where('id', $branchId)->first();
            $subscription = DB::table('tenant_subscriptions')->where('id', $subscriptionId)->first();

            return [
                'user' => $owner,
                'tenant' => $tenant,
                'branch' => $branch,
                'plan' => $plan,
                'subscription' => $subscription,
                'business_type' => $businessType,
                'experience_mode' => $experienceMode,
            ];
        });
    }
}
