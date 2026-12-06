<?php

namespace Tests\Feature;

use App\Modules\SaaS\Application\Services\TenantEntitlementService;
use App\Modules\SaaS\Domain\Models\SubscriptionPlan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Stage7A44Tenant1MigrationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_tenant_1_migrated_to_enterprise_with_data_and_history_preserved_and_hyb2044_deactivated(): void
    {
        $entitlements = app(TenantEntitlementService::class);

        // 1 & 2 & 3 & 5. Subscription Tenant ID 1 berada pada ENTERPRISE, active, end_date 2027-04-04, tanpa duplikasi
        $subs = DB::table('tenant_subscriptions')->where('tenant_id', 1)->get();
        $this->assertCount(1, $subs);

        $sub = $subs->first();
        $enterprise = SubscriptionPlan::where('code', 'ENTERPRISE')->firstOrFail();
        $this->assertSame($enterprise->id, (int) $sub->subscription_plan_id);
        $this->assertSame('active', $sub->status);
        $this->assertStringStartsWith('2027-04-04', (string) $sub->end_date);
        $this->assertStringStartsWith('2026-12-02', (string) $sub->start_date);

        // 4. Tidak ada invoice baru (tetap 2 histori invoice)
        $this->assertSame(2, DB::table('saas_invoices')->where('tenant_id', 1)->count());

        // 6 & 7. Entitlement berasal dari plan ENTERPRISE, bukan legacy_plan_fallback; F&B, akuntansi, inventory, marketplace tersedia
        $details = $entitlements->getEntitlementDetails(1);
        $this->assertSame('ENTERPRISE', $details['plan']['code'] ?? null);

        $glSources = collect($details['features']['accounting.general_ledger']['sources'] ?? [])->pluck('source')->all();
        $this->assertContains('plan', $glSources);
        $this->assertNotContains('legacy_plan_fallback', $glSources);

        $this->assertTrue($entitlements->hasFeature(1, 'pos.fnb_tables'));
        $this->assertTrue($entitlements->hasFeature(1, 'accounting.general_ledger'));
        $this->assertTrue($entitlements->hasFeature(1, 'accounting.profit_loss'));
        $this->assertTrue($entitlements->hasFeature(1, 'accounting.balance_sheet'));
        $this->assertTrue($entitlements->hasFeature(1, 'inventory.multi_warehouse'));
        $this->assertTrue($entitlements->hasFeature(1, 'omnichannel.online_store'));
        $this->assertTrue($entitlements->hasFeature(1, 'omnichannel.marketplace_sync'));

        // 8. Seluruh data operasional lama tetap utuh
        $this->assertSame(2, DB::table('branches')->where('tenant_id', 1)->count());
        $this->assertSame(3, DB::table('warehouses')->where('tenant_id', 1)->count());
        $this->assertSame(20, DB::table('products')->where('tenant_id', 1)->count());
        $this->assertSame(59, DB::table('sales')->where('tenant_id', 1)->count());
        $this->assertSame(25, DB::table('journal_entries')->where('tenant_id', 1)->count());
        $this->assertSame(10, DB::table('restaurant_tables')->where('tenant_id', 1)->count());
        $this->assertSame(9, DB::table('sales_channels')->where('tenant_id', 1)->count());
        $this->assertSame(1, DB::table('online_stores')->where('tenant_id', 1)->count());

        // 9. HYB2044 tidak lagi aktif untuk penjualan baru dan record tetap tersimpan
        $hyb2044 = SubscriptionPlan::where('code', 'HYB2044')->first();
        $this->assertNotNull($hyb2044);
        $this->assertFalse((bool) $hyb2044->is_active);
        $this->assertSame(0, DB::table('tenant_subscriptions')->where('subscription_plan_id', $hyb2044->id)->count());
    }
}
