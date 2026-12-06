<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Platform\Application\Services\SubscriptionBillingService;
use App\Modules\SaaS\Domain\Models\AddonProduct;
use App\Modules\SaaS\Domain\Models\Feature;
use App\Modules\SaaS\Domain\Models\SubscriptionPlan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformCommercialConsoleTest extends TestCase
{
    use DatabaseTransactions;

    private function createUserWithRole(string $role, ?int $tenantId = null): User
    {
        $email = $role . '-' . Str::lower(Str::random(8)) . '@example.test';
        $user = User::create([
            'name' => ucfirst($role) . ' User',
            'email' => $email,
            'phone' => '081200000011',
            'role' => $role,
            'status' => 'active',
            'password' => Hash::make('secret123'),
        ]);

        if ($tenantId !== null) {
            DB::table('tenant_users')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'membership_status' => 'active',
                'joined_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $user;
    }

    private function createTenant(string $planCode = 'STARTER'): int
    {
        $slug = 'comm-' . Str::lower(Str::random(8));
        $tenantId = (int) DB::table('tenants')->insertGetId([
            'name' => 'Tenant ' . $slug,
            'slug' => $slug,
            'business_code' => 'BC' . strtoupper(Str::random(6)),
            'email' => $slug . '@example.test',
            'phone' => '081200000000',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plan = SubscriptionPlan::where('code', $planCode)->firstOrFail();
        DB::table('tenant_subscriptions')->insert([
            'tenant_id' => $tenantId,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'start_date' => now()->subDay(),
            'end_date' => now()->addDays(29),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $tenantId;
    }

    public function test_permissions_block_regular_tenant_and_restrict_mutations_to_super_admin(): void
    {
        $tenantId = $this->createTenant();
        $tenantOwner = $this->createUserWithRole('owner', $tenantId);
        $support = $this->createUserWithRole('platform_support');

        // 12. Tenant biasa tidak dapat mengakses Platform Console
        Sanctum::actingAs($tenantOwner, ['*']);
        $this->getJson('/api/v2/platform/commercial/plans')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_FORBIDDEN_PLATFORM');

        // 11. Platform support boleh membaca, tetapi tidak boleh mengubah katalog/override
        Sanctum::actingAs($support, ['*']);
        $this->getJson('/api/v2/platform/commercial/plans')->assertStatus(200);
        $starter = SubscriptionPlan::where('code', 'STARTER')->firstOrFail();
        $this->putJson("/api/v2/platform/commercial/plans/{$starter->id}", [
            'name' => 'Hacked',
            'price_monthly' => 1,
            'price_yearly' => 1,
            'is_active' => true,
        ])->assertStatus(403)->assertJsonPath('error_code', 'ERR_FORBIDDEN_SUPER_ADMIN');
    }

    public function test_plan_pricing_update_does_not_alter_historical_invoices_and_logs_audit(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin');
        $tenantId = $this->createTenant('STARTER');
        $starter = SubscriptionPlan::where('code', 'STARTER')->firstOrFail();

        $billing = app(SubscriptionBillingService::class);
        $invoice = $billing->createSubscriptionInvoice($tenantId, $starter->id, 1, 'manual_transfer');
        $originalAmount = (float) $invoice->amount;

        // 1 & 13. Update harga paket melalui Platform Console -> invoice lama tetap utuh
        Sanctum::actingAs($superAdmin, ['*']);
        $this->putJson("/api/v2/platform/commercial/plans/{$starter->id}", [
            'name' => 'Paket Starter Updated',
            'description' => 'Deskripsi baru',
            'price_monthly' => 275000,
            'price_yearly' => 2750000,
            'is_active' => true,
            'sort_order' => 1,
        ])->assertStatus(200);

        $reloadedInv = DB::table('saas_invoices')->where('id', $invoice->id)->first();
        $this->assertEquals($originalAmount, (float) $reloadedInv->amount);

        // 14. Audit log tercatat
        $this->assertTrue(DB::table('activity_logs')
            ->where('action', 'COMMERCIAL_PLAN_UPDATED')
            ->where('subject_id', $starter->id)
            ->exists());
    }

    public function test_feature_catalog_and_plan_mapping_guards(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin');
        Sanctum::actingAs($superAdmin, ['*']);

        // 5. Core feature tidak boleh dinonaktifkan, future feature tidak boleh diaktifkan
        $coreFeature = Feature::where('is_core', true)->firstOrFail();
        $this->putJson("/api/v2/platform/commercial/features/{$coreFeature->id}", [
            'name' => $coreFeature->name,
            'is_active' => false,
        ])->assertStatus(422)->assertJsonPath('error_code', 'ERR_CORE_FEATURE_LOCKED');

        $futureFeature = Feature::where('feature_type', Feature::TYPE_FUTURE)->firstOrFail();
        $this->putJson("/api/v2/platform/commercial/features/{$futureFeature->id}", [
            'name' => $futureFeature->name,
            'is_active' => true,
        ])->assertStatus(422)->assertJsonPath('error_code', 'ERR_FUTURE_FEATURE_LOCKED');

        // 4. Plan Feature Mapping menolak feature future/inactive dan menerima feature valid
        $starter = SubscriptionPlan::where('code', 'STARTER')->firstOrFail();
        $this->putJson("/api/v2/platform/commercial/plan-mapping/{$starter->id}", [
            'feature_ids' => [$futureFeature->id],
        ])->assertStatus(422)->assertJsonPath('error_code', 'ERR_INACTIVE_OR_FUTURE_FEATURE');

        $validFeature = Feature::where('feature_key', 'crm.customer_merge')->firstOrFail();
        $this->putJson("/api/v2/platform/commercial/plan-mapping/{$starter->id}", [
            'feature_ids' => [$validFeature->id],
        ])->assertStatus(200);
    }

    public function test_addons_pricing_dependency_and_unmetered_capacity_guards(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin');
        Sanctum::actingAs($superAdmin, ['*']);

        // 6. Dependency ADD-MKT -> ADD-ECOM tampil di katalog
        $res = $this->getJson('/api/v2/platform/commercial/addons')->assertStatus(200);
        $mkt = collect($res->json('data'))->firstWhere('addon_code', 'ADD-MKT');
        $this->assertSame('ADD-ECOM', $mkt['dependencies'][0]['required_addon_code']);

        // 2 & 3. Update harga & status add-on siap pakai berhasil
        $addWh = AddonProduct::where('addon_code', 'ADD-WH')->firstOrFail();
        $this->putJson("/api/v2/platform/commercial/addons/{$addWh->id}", [
            'name' => $addWh->name,
            'description' => $addWh->description,
            'price_monthly' => 90000,
            'price_yearly' => 900000,
            'is_active' => true,
            'is_sellable' => true,
        ])->assertStatus(200);

        // 7. Capacity Add-on tanpa metering & Functional Add-on tanpa implementasi tidak bisa diaktifkan untuk dijual
        foreach (['CAP-STAFF', 'CAP-STORAGE', 'CAP-API', 'CAP-TRANSACTION'] as $code) {
            $cap = AddonProduct::where('addon_code', $code)->firstOrFail();
            $this->putJson("/api/v2/platform/commercial/addons/{$cap->id}", [
                'name' => $cap->name,
                'price_monthly' => 50000,
                'price_yearly' => 500000,
                'is_active' => true,
                'is_sellable' => true,
            ])->assertStatus(422)->assertJsonPath('error_code', 'ERR_CAPACITY_METERING_NOT_READY');
        }

        $addAuto = AddonProduct::where('addon_code', 'ADD-AUTO')->firstOrFail();
        $this->putJson("/api/v2/platform/commercial/addons/{$addAuto->id}", [
            'name' => $addAuto->name,
            'price_monthly' => 50000,
            'price_yearly' => 500000,
            'is_active' => true,
            'is_sellable' => true,
        ])->assertStatus(422)->assertJsonPath('error_code', 'ERR_ADDON_FEATURES_NOT_READY');
    }

    public function test_tenant_entitlement_inspector_and_overrides_with_audit_log(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin');
        $tenantId = $this->createTenant('STARTER');
        Sanctum::actingAs($superAdmin, ['*']);

        // 9. Feature grant, future rejection, revoke, and 10. Quota adjustment
        $futureFeature = Feature::where('feature_type', Feature::TYPE_FUTURE)->firstOrFail();
        $this->postJson("/api/v2/platform/commercial/tenants/{$tenantId}/overrides", [
            'override_type' => 'feature_grant',
            'target_key' => $futureFeature->feature_key,
            'reason' => 'Should fail',
        ])->assertStatus(422)->assertJsonPath('error_code', 'ERR_FUTURE_OR_INACTIVE_FEATURE');

        $this->postJson("/api/v2/platform/commercial/tenants/{$tenantId}/overrides", [
            'override_type' => 'feature_grant',
            'target_key' => 'inventory.multi_warehouse',
            'reason' => 'Trial VIP multi gudang',
        ])->assertStatus(201);

        $this->postJson("/api/v2/platform/commercial/tenants/{$tenantId}/overrides", [
            'override_type' => 'quota_adjustment',
            'target_key' => 'max_branches',
            'value' => 4,
            'reason' => 'Bonus 4 cabang',
        ])->assertStatus(201);

        // 8. Inspector memaparkan sumber entitlement & kuota efektif
        $inspector = $this->getJson("/api/v2/platform/commercial/tenants/{$tenantId}/entitlements")
            ->assertStatus(200);

        $payload = $inspector->json('data');
        $this->assertTrue($payload['entitlements']['features']['inventory.multi_warehouse']['enabled']);
        $this->assertSame(5, $payload['entitlements']['quotas']['max_branches']['effective']);
        $this->assertGreaterThanOrEqual(2, count($payload['override_history']));

        // Feature Revoke & toggle override
        $revokeRes = $this->postJson("/api/v2/platform/commercial/tenants/{$tenantId}/overrides", [
            'override_type' => 'feature_revoke',
            'target_key' => 'inventory.multi_warehouse',
            'reason' => 'Cabut sementara',
        ])->assertStatus(201);

        $afterRevoke = $this->getJson("/api/v2/platform/commercial/tenants/{$tenantId}/entitlements")->json('data');
        $this->assertFalse($afterRevoke['entitlements']['features']['inventory.multi_warehouse']['enabled']);

        $overrideId = (int) $revokeRes->json('data.id');
        $this->postJson("/api/v2/platform/commercial/overrides/{$overrideId}/toggle")->assertStatus(200);

        // 14. Audit log tercatat untuk override
        $this->assertTrue(DB::table('activity_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'TENANT_ENTITLEMENT_OVERRIDE_CREATED')
            ->exists());
    }

    public function test_delete_plan_allows_unused_inactive_custom_plan_and_protects_active_or_core_plans(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin');
        Sanctum::actingAs($superAdmin);

        $starter = SubscriptionPlan::where('code', 'STARTER')->firstOrFail();
        $this->deleteJson("/api/v2/platform/commercial/plans/{$starter->id}")
            ->assertStatus(422);

        $custom = SubscriptionPlan::create([
            'code' => 'CUSTOM_TEMP_' . strtoupper(Str::random(4)),
            'name' => 'Temp Plan',
            'description' => 'Unused test plan',
            'price_monthly' => 50000,
            'price_yearly' => 500000,
            'is_active' => false,
            'sort_order' => 999,
        ]);

        $this->deleteJson("/api/v2/platform/commercial/plans/{$custom->id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('subscription_plans', ['id' => $custom->id]);
    }
}
