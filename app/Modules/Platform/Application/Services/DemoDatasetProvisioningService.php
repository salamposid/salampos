<?php

namespace App\Modules\Platform\Application\Services;

use App\Models\User;
use App\Modules\Finance\Application\Services\AccountsPayableService;
use App\Modules\Inventory\Application\Services\InventoryService;
use App\Modules\Inventory\Application\Services\StockOpnameService;
use App\Modules\Procurement\Application\Services\GoodsReceiptService;
use App\Modules\Procurement\Application\Services\PurchaseOrderService;
use App\Modules\Procurement\Application\Services\QuickPurchaseService;
use App\Modules\SaaS\Application\Services\ExperienceConfigurationService;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use App\Modules\Sales\Application\Services\CashierShiftService;
use App\Modules\Sales\Application\Services\PosSalesService;
use App\Modules\Sales\Application\Services\SalesReturnService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

class DemoDatasetProvisioningService
{
    public const DATASET_VERSION = '2026.12.05.v1';
    public const SETTING_KEY = 'demo_dataset_state';

    public const PROFILE_TARGETS = [
        'salampos-demo-simple' => [
            'branches' => 1,
            'warehouses' => 1,
            'shared_warehouse' => false,
            'cashiers' => 2,
            'products' => 100,
            'suppliers' => 5,
            'customers' => 30,
            'sales' => 100,
            'quick_purchases' => 2,
            'po_purchases' => 2,
            'partial_po' => 0,
            'transfers' => 0,
            'returns' => 3,
            'ap_settlements' => 0,
            'opnames' => 0,
            'adjustments' => 2,
            'low_stock_items' => 5,
            'shift_changes' => 2,
        ],
        'salampos-demo-business' => [
            'branches' => 3,
            'warehouses' => 3,
            'shared_warehouse' => false,
            'cashiers' => 5,
            'products' => 300,
            'suppliers' => 10,
            'customers' => 100,
            'sales' => 500,
            'quick_purchases' => 4,
            'po_purchases' => 4,
            'partial_po' => 0,
            'transfers' => 4,
            'returns' => 5,
            'ap_settlements' => 2,
            'opnames' => 0,
            'adjustments' => 4,
            'low_stock_items' => 10,
            'shift_changes' => 3,
        ],
        'salampos-demo-professional' => [
            'branches' => 5,
            'warehouses' => 6,
            'shared_warehouse' => true,
            'cashiers' => 10,
            'products' => 500,
            'suppliers' => 20,
            'customers' => 200,
            'sales' => 1000,
            'quick_purchases' => 5,
            'po_purchases' => 5,
            'partial_po' => 2,
            'transfers' => 6,
            'returns' => 8,
            'ap_settlements' => 4,
            'opnames' => 3,
            'adjustments' => 5,
            'low_stock_items' => 15,
            'shift_changes' => 5,
        ],
    ];

    public function __construct(
        protected InventoryService $inventoryService,
        protected StockOpnameService $stockOpnameService,
        protected PurchaseOrderService $poService,
        protected GoodsReceiptService $grnService,
        protected QuickPurchaseService $quickPurchaseService,
        protected AccountsPayableService $apService,
        protected CashierShiftService $shiftService,
        protected PosSalesService $posSalesService,
        protected SalesReturnService $salesReturnService,
        protected ExperienceConfigurationService $experienceService
    ) {}

    /**
     * Jalankan provisioning dataset untuk semua (atau satu) tenant demo secara idempoten.
     *
     * @return array<int, array<string, mixed>>
     */
    public function seedAll(?string $tenantFilter = null): array
    {
        $tenants = $this->resolveTargetDemoTenants($tenantFilter);
        $results = [];
        foreach ($tenants as $tenant) {
            $results[] = $this->seedTenantDataset((int) $tenant->id);
        }

        return $results;
    }

    /**
     * Periksa status dataset tanpa mengubah data.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getDatasetStatus(?string $tenantFilter = null): array
    {
        $tenants = $this->resolveTargetDemoTenants($tenantFilter);
        $statuses = [];

        foreach ($tenants as $tenant) {
            $tid = (int) $tenant->id;
            $stateRow = DB::table('tenant_settings')
                ->where('tenant_id', $tid)
                ->where('setting_key', self::SETTING_KEY)
                ->first();
            $state = $stateRow && $stateRow->setting_value
                ? json_decode((string) $stateRow->setting_value, true)
                : null;

            $statuses[] = [
                'tenant_id' => $tid,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'experience_mode' => $this->experienceService->getTenantMode($tid),
                'is_seeded' => is_array($state) && !empty($state['seeded_at']),
                'version' => $state['version'] ?? null,
                'seeded_at' => $state['seeded_at'] ?? null,
                'counts' => $this->collectTenantCounts($tid),
            ];
        }

        return $statuses;
    }

    /**
     * Reset dataset tenant demo dengan validasi ketat (hanya is_platform_demo = true, butuh konfirmasi).
     * Tidak menghapus identitas tenant, platform_demo_access, atau subscription.
     *
     * @return array<string, mixed>
     */
    public function resetTenantDataset(int $tenantId, bool $confirmed): array
    {
        if (!$confirmed) {
            throw new RuntimeException('Reset dataset memerlukan konfirmasi eksplisit ($confirmed = true / --confirm).');
        }

        $tenant = $this->assertValidDemoTenant($tenantId);

        DB::transaction(function () use ($tenantId) {
            // Hapus data transaksional & master tambahan milik tenant demo ini (urutan aman FK)
            $tablesToClean = [
                'journal_entry_lines',
                'journal_entries',
                'financial_transactions',
                'payable_payments',
                'payables',
                'receivable_collections',
                'receivables',
                'customer_credit_profiles',
                'sales_return_items',
                'sales_returns',
                'payment_refunds',
                'payment_allocations',
                'payments',
                'sale_payments',
                'sale_items',
                'sales',
                'cash_movements',
                'cashier_shift_payments',
                'cashier_shifts',
                'stock_count_items',
                'stock_counts',
                'stock_transfer_receipt_items',
                'stock_transfer_receipts',
                'stock_transfer_items',
                'stock_transfers',
                'goods_receipt_items',
                'goods_receipts',
                'purchase_order_items',
                'purchase_orders',
                'inventory_transaction_items',
                'inventory_transactions',
                'inventory_cost_balances',
                'inventory_balances',
                'price_list_items',
                'product_barcodes',
                'product_variants',
                'products',
                'product_categories',
                'suppliers',
            ];

            foreach ($tablesToClean as $table) {
                if (DB::getSchemaBuilder()->hasTable($table)) {
                    DB::table($table)->where('tenant_id', $tenantId)->delete();
                }
            }

            // Hapus pelanggan non-guest
            DB::table('customers')
                ->where('tenant_id', $tenantId)
                ->where('is_general_guest', false)
                ->delete();

            // Hapus kasir demo (bukan owner) & akses cabang/gudangnya
            $cashierIds = DB::table('tenant_users as tu')
                ->join('users as u', 'u.id', '=', 'tu.user_id')
                ->where('tu.tenant_id', $tenantId)
                ->where('u.role', 'cashier')
                ->pluck('u.id')
                ->all();

            if (!empty($cashierIds)) {
                DB::table('user_warehouse_access')->where('tenant_id', $tenantId)->whereIn('user_id', $cashierIds)->delete();
                DB::table('user_branch_access')->where('tenant_id', $tenantId)->whereIn('user_id', $cashierIds)->delete();
                DB::table('user_role_assignments')->where('tenant_id', $tenantId)->whereIn('user_id', $cashierIds)->delete();
                DB::table('tenant_users')->where('tenant_id', $tenantId)->whereIn('user_id', $cashierIds)->delete();
            }

            // Hapus cabang & gudang tambahan selain BR-001 dan WH-001
            $mainBranchId = DB::table('branches')->where('tenant_id', $tenantId)->where('branch_code', 'BR-001')->value('id');
            $mainWhId = DB::table('warehouses')->where('tenant_id', $tenantId)->where('warehouse_code', 'WH-001')->value('id');

            DB::table('branch_warehouse')
                ->where('tenant_id', $tenantId)
                ->where(function ($q) use ($mainBranchId, $mainWhId) {
                    if ($mainBranchId) {
                        $q->where('branch_id', '!=', $mainBranchId);
                    }
                    if ($mainWhId) {
                        $q->orWhere('warehouse_id', '!=', $mainWhId);
                    }
                })
                ->delete();

            if ($mainBranchId) {
                DB::table('cash_registers')->where('tenant_id', $tenantId)->where('branch_id', '!=', $mainBranchId)->delete();
                DB::table('branches')->where('tenant_id', $tenantId)->where('id', '!=', $mainBranchId)->delete();
            }
            if ($mainWhId) {
                DB::table('warehouses')->where('tenant_id', $tenantId)->where('id', '!=', $mainWhId)->delete();
            }

            DB::table('tenant_settings')
                ->where('tenant_id', $tenantId)
                ->where('setting_key', self::SETTING_KEY)
                ->delete();
        });

        TenantAuditLogger::logPlatform(
            null,
            $tenantId,
            'DEMO_DATASET_RESET',
            "Dataset tenant demo \"{$tenant->name}\" (#{$tenantId}) telah direset tanpa menghapus identitas tenant maupun izin platform.",
            'important',
            'Tenant',
            $tenantId
        );

        return [
            'tenant_id' => $tenantId,
            'slug' => $tenant->slug,
            'reset' => true,
            'counts' => $this->collectTenantCounts($tenantId),
        ];
    }

    /**
     * Seed dataset operasional lengkap untuk satu tenant demo secara idempoten.
     *
     * @return array<string, mixed>
     */
    public function seedTenantDataset(int $tenantId): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $tenant = $this->assertValidDemoTenant($tenantId);
        $slug = (string) $tenant->slug;
        $spec = self::PROFILE_TARGETS[$slug] ?? self::PROFILE_TARGETS['salampos-demo-simple'];

        $existingState = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', self::SETTING_KEY)
            ->value('setting_value');
        $decodedState = is_string($existingState) ? json_decode($existingState, true) : null;

        if (
            is_array($decodedState)
            && ($decodedState['version'] ?? null) === self::DATASET_VERSION
            && DB::table('sales')->where('tenant_id', $tenantId)->count() >= $spec['sales']
        ) {
            return [
                'action' => 'skipped_already_seeded',
                'tenant_id' => $tenantId,
                'name' => $tenant->name,
                'slug' => $slug,
                'seeded_at' => $decodedState['seeded_at'] ?? null,
                'counts' => $this->collectTenantCounts($tenantId),
            ];
        }

        $ownerUser = User::findOrFail((int) $tenant->owner_user_id);

        // 1. Master Data (Cabang, Gudang, Shared Warehouse, Kasir, Kategori, Produk, Varian, Harga, Supplier, Pelanggan)
        $master = DB::transaction(function () use ($tenantId, $tenant, $ownerUser, $spec) {
            return $this->ensureMasterData($tenantId, $tenant, $ownerUser, $spec);
        });

        // 2. Stok Awal melalui InventoryService::recordStockIn (menghasilkan inventory_balances, cost_balances/MAC, & ledger)
        $this->ensureInitialStock($tenantId, $ownerUser->id, $master, $spec);

        // 3. Pembelian Cepat & PO/GRN (termasuk partial GRN & pelunasan AP)
        $this->seedProcurementAndPayables($tenantId, $ownerUser, $master, $spec);

        // 4. Transfer Stok Antargudang, Penyesuaian Stok & Stock Opname
        $this->seedInventoryOperations($tenantId, $ownerUser->id, $master, $spec);

        // 5. Shift Kasir, Transaksi Penjualan (Tunai, Non-Tunai, Diskon, Tempo) & Retur Penjualan
        $this->seedSalesShiftsAndReturns($tenantId, $master, $spec);

        $counts = $this->collectTenantCounts($tenantId);
        $seededAt = now()->toIso8601String();

        DB::table('tenant_settings')->updateOrInsert(
            ['tenant_id' => $tenantId, 'setting_key' => self::SETTING_KEY],
            [
                'setting_value' => json_encode([
                    'version' => self::DATASET_VERSION,
                    'seeded_at' => $seededAt,
                    'counts' => $counts,
                ], JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        TenantAuditLogger::logPlatform(
            null,
            $tenantId,
            'DEMO_DATASET_SEEDED',
            "Dataset demo \"{$tenant->name}\" berhasil diprovision ({$counts['products']} produk, {$counts['sales']} penjualan).",
            'normal',
            'Tenant',
            $tenantId,
            ['version' => self::DATASET_VERSION, 'counts' => $counts]
        );

        return [
            'action' => 'seeded',
            'tenant_id' => $tenantId,
            'name' => $tenant->name,
            'slug' => $slug,
            'seeded_at' => $seededAt,
            'counts' => $counts,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ensureMasterData(int $tenantId, object $tenant, User $ownerUser, array $spec): array
    {
        $slugPrefix = strtoupper(str_replace('salampos-demo-', '', (string) $tenant->slug));
        $shortCode = substr($slugPrefix, 0, 3); // SIM, BUS, PRO

        // Pastikan saldo kas & bank cukup serta dapat diakses seluruh cabang demo
        DB::table('financial_accounts')
            ->where('tenant_id', $tenantId)
            ->update(['branch_id' => null, 'updated_at' => now()]);
        DB::table('financial_accounts')
            ->where('tenant_id', $tenantId)
            ->where('current_balance', '<', 50000000)
            ->update(['current_balance' => 250000000, 'updated_at' => now()]);

        $cashAccountId = (int) DB::table('financial_accounts')
            ->where('tenant_id', $tenantId)
            ->where('account_type', 'cash')
            ->value('id');
        $bankAccountId = (int) DB::table('financial_accounts')
            ->where('tenant_id', $tenantId)
            ->where('account_type', 'bank')
            ->value('id');

        // A. Branches (BR-001 sudah ada; tambah sampai $spec['branches'])
        $branchNames = ['Cabang Pusat', 'Cabang Timur', 'Cabang Barat', 'Cabang Selatan', 'Cabang Utara'];
        $branches = [];
        for ($i = 1; $i <= $spec['branches']; $i++) {
            $code = sprintf('BR-%03d', $i);
            $branch = DB::table('branches')->where('tenant_id', $tenantId)->where('branch_code', $code)->first();
            if (!$branch) {
                $bid = DB::table('branches')->insertGetId([
                    'tenant_id' => $tenantId,
                    'branch_code' => $code,
                    'name' => $branchNames[$i - 1] ?? "Cabang {$i}",
                    'branch_type' => 'store',
                    'phone' => '0215550' . sprintf('%03d', $i),
                    'email' => strtolower("{$code}.{$shortCode}@demo.salampos.internal"),
                    'address' => "Jl. Niaga Demo No. {$i}",
                    'timezone' => 'Asia/Jakarta',
                    'is_main_branch' => $i === 1,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $branch = DB::table('branches')->where('id', $bid)->first();
            }
            $branches[] = $branch;

            // Pastikan setiap cabang punya cash register REG-01
            $regExists = DB::table('cash_registers')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branch->id)
                ->exists();
            if (!$regExists) {
                DB::table('cash_registers')->insert([
                    'tenant_id' => $tenantId,
                    'branch_id' => $branch->id,
                    'code' => sprintf('REG-%02d', $i),
                    'name' => "Laci Kasir {$branch->name}",
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // B. Warehouses & branch_warehouse mapping (termasuk Central + Shared Warehouse untuk Professional)
        $warehouses = [];
        for ($i = 1; $i <= $spec['warehouses']; $i++) {
            $whCode = sprintf('WH-%03d', $i);
            $wh = DB::table('warehouses')->where('tenant_id', $tenantId)->where('warehouse_code', $whCode)->first();
            $targetBranch = $branches[min($i - 1, count($branches) - 1)];
            $whType = ($spec['shared_warehouse'] && $i === $spec['warehouses']) ? 'storage' : 'sales';
            $whName = ($spec['shared_warehouse'] && $i === $spec['warehouses'])
                ? 'Gudang Bersama Regional'
                : ($i === 1 ? 'Gudang Toko Utama' : "Gudang {$targetBranch->name}");

            if (!$wh) {
                $wid = DB::table('warehouses')->insertGetId([
                    'tenant_id' => $tenantId,
                    'branch_id' => $targetBranch->id,
                    'warehouse_code' => $whCode,
                    'name' => $whName,
                    'warehouse_type' => $whType,
                    'address' => "Area Gudang Demo {$i}",
                    'is_default' => $i === 1,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $wh = DB::table('warehouses')->where('id', $wid)->first();
            }
            $warehouses[] = $wh;

            // Map ke cabang masing-masing
            if ($i <= count($branches)) {
                $this->ensureBranchWarehouse($tenantId, (int) $branches[$i - 1]->id, (int) $wh->id, true);
            }
        }

        // Untuk Professional: WH-001 (Gudang Pusat) melayani cabang 1..3, dan WH-006 (Gudang Bersama) melayani cabang 2..5
        if ($spec['shared_warehouse'] && count($branches) >= 5 && count($warehouses) >= 6) {
            $centralWhId = (int) $warehouses[0]->id;
            $sharedWhId = (int) $warehouses[5]->id;
            foreach ([1, 2] as $bIdx) {
                $this->ensureBranchWarehouse($tenantId, (int) $branches[$bIdx]->id, $centralWhId, false);
            }
            foreach ([1, 2, 3, 4] as $bIdx) {
                $this->ensureBranchWarehouse($tenantId, (int) $branches[$bIdx]->id, $sharedWhId, false);
            }
        }

        // C. Cashiers & Role Assignments
        $cashierRoleId = (int) DB::table('roles')->where('tenant_id', $tenantId)->where('name', 'cashier')->value('id');
        $cashiers = [];
        for ($i = 1; $i <= $spec['cashiers']; $i++) {
            $email = sprintf('kasir%02d.%s@demo.salampos.internal', $i, strtolower($shortCode));
            $user = User::where('email', $email)->first();
            if (!$user) {
                $user = User::create([
                    'name' => "Kasir Demo {$shortCode} #{$i}",
                    'email' => $email,
                    'phone' => '0813000' . sprintf('%04d', $i),
                    'role' => 'cashier',
                    'status' => 'active',
                    'password' => Hash::make('DemoKasir123!'),
                    'email_verified_at' => now(),
                ]);
            }

            $assignedBranch = $branches[($i - 1) % count($branches)];
            $assignedWh = $warehouses[($i - 1) % count($branches)];

            DB::table('tenant_users')->updateOrInsert(
                ['tenant_id' => $tenantId, 'user_id' => $user->id],
                ['membership_status' => 'active', 'joined_at' => now(), 'updated_at' => now(), 'created_at' => now()]
            );
            DB::table('user_branch_access')->updateOrInsert(
                ['tenant_id' => $tenantId, 'user_id' => $user->id, 'branch_id' => $assignedBranch->id],
                ['updated_at' => now(), 'created_at' => now()]
            );
            DB::table('user_warehouse_access')->updateOrInsert(
                ['tenant_id' => $tenantId, 'user_id' => $user->id, 'warehouse_id' => $assignedWh->id],
                ['updated_at' => now(), 'created_at' => now()]
            );
            if ($cashierRoleId > 0) {
                DB::table('user_role_assignments')->updateOrInsert(
                    ['tenant_id' => $tenantId, 'user_id' => $user->id, 'role_id' => $cashierRoleId, 'branch_id' => $assignedBranch->id],
                    ['assigned_by' => $ownerUser->id, 'updated_at' => now(), 'created_at' => now()]
                );
            }
            $cashiers[] = ['user' => $user, 'branch' => $assignedBranch, 'warehouse' => $assignedWh];
        }

        // D. Categories & Subcategories (10 utama + 10 subkategori)
        $categoryDefs = [
            'Makanan & Snack' => ['Biskuit & Wafer', 'Keripik & Kacang'],
            'Minuman Kemasan' => ['Air Mineral & Teh', 'Kopi & Susu'],
            'Bahan Pokok' => ['Beras & Tepung', 'Minyak & Gula'],
            'Perawatan Diri' => ['Sabun & Sampo', 'Pasta & Sikat Gigi'],
            'Rumah Tangga' => ['Deterjen & Pewangi', 'Pembersih Lantai'],
        ];
        $subCategoryIds = [];
        foreach ($categoryDefs as $parentName => $children) {
            $parentSlug = Str::slug($parentName);
            $parent = DB::table('product_categories')->where('tenant_id', $tenantId)->where('slug', $parentSlug)->first();
            $parentId = $parent ? (int) $parent->id : DB::table('product_categories')->insertGetId([
                'tenant_id' => $tenantId,
                'parent_id' => null,
                'name' => $parentName,
                'slug' => $parentSlug,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($children as $childName) {
                $childSlug = Str::slug($childName);
                $child = DB::table('product_categories')->where('tenant_id', $tenantId)->where('slug', $childSlug)->first();
                $subCategoryIds[] = $child ? (int) $child->id : DB::table('product_categories')->insertGetId([
                    'tenant_id' => $tenantId,
                    'parent_id' => $parentId,
                    'name' => $childName,
                    'slug' => $childSlug,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // E. Products, Variants & Price List Items
        $pcsUnitId = (int) DB::table('units')->where('tenant_id', $tenantId)->where('unit_symbol', 'PCS')->value('id');
        $priceListId = (int) DB::table('price_lists')->where('tenant_id', $tenantId)->where('code', 'PL-RETAIL')->value('id');
        $variants = [];

        $existingVariants = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('price_list_items as pli', function ($join) use ($priceListId) {
                $join->on('pli.product_variant_id', '=', 'pv.id')
                    ->where('pli.price_list_id', $priceListId);
            })
            ->where('pv.tenant_id', $tenantId)
            ->orderBy('pv.id')
            ->get(['pv.id', 'pv.sku', 'pli.unit_price as base_price', 'p.product_name'])
            ->map(function ($v, $idx) {
                $sellPrice = (float) ($v->base_price ?? (5000 + (($idx % 25) * 2000)));
                $v->base_price = $sellPrice;
                $v->cost_price = round($sellPrice / 1.35, 2);
                return $v;
            })
            ->all();

        if (count($existingVariants) >= $spec['products']) {
            $variants = $existingVariants;
        } else {
            $adjectives = ['Segar', 'Premium', 'Hemat', 'Spesial', 'Original', 'Klasik', 'Ekstra', 'Favorit', 'Pilihan', 'Praktis'];
            $nouns = ['Biskuit', 'Teh Botol', 'Kopi Susu', 'Minyak Goreng', 'Gula Pasir', 'Sabun Mandi', 'Deterjen', 'Mie Instan', 'Air Mineral', 'Keripik'];

            for ($i = 1; $i <= $spec['products']; $i++) {
                $pCode = sprintf('PRD-%s-%04d', $shortCode, $i);
                $sku = sprintf('SKU-%s-%04d', $shortCode, $i);
                $existingVar = DB::table('product_variants')->where('tenant_id', $tenantId)->where('sku', $sku)->first();

                if ($existingVar) {
                    $variants[] = $existingVar;
                    continue;
                }

                $adj = $adjectives[($i - 1) % count($adjectives)];
                $noun = $nouns[(int) floor(($i - 1) / count($adjectives)) % count($nouns)];
                $pName = "{$noun} {$adj} #{$i}";
                $pSlug = Str::slug("{$pCode}-{$pName}");
                $catId = $subCategoryIds[($i - 1) % count($subCategoryIds)];

                $costPrice = 3000 + (($i % 25) * 1500);
                $sellPrice = (int) round($costPrice * 1.35 / 500) * 500;

                $prodId = DB::table('products')->insertGetId([
                    'tenant_id' => $tenantId,
                    'product_category_id' => $catId,
                    'product_code' => $pCode,
                    'product_name' => $pName,
                    'slug' => $pSlug,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $variantId = DB::table('product_variants')->insertGetId([
                    'tenant_id' => $tenantId,
                    'product_id' => $prodId,
                    'variant_name' => 'Default',
                    'sku' => $sku,
                    'base_unit_id' => $pcsUnitId,
                    'cost_method' => 'moving_average',
                    'is_default' => true,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if (DB::getSchemaBuilder()->hasTable('product_barcodes')) {
                    DB::table('product_barcodes')->insert([
                        'tenant_id' => $tenantId,
                        'product_variant_id' => $variantId,
                        'unit_id' => $pcsUnitId,
                        'barcode' => '899' . sprintf('%03d', $tenantId % 1000) . sprintf('%06d', $i),
                        'is_primary' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                if ($priceListId > 0) {
                    DB::table('price_list_items')->insert([
                        'tenant_id' => $tenantId,
                        'price_list_id' => $priceListId,
                        'product_variant_id' => $variantId,
                        'unit_id' => $pcsUnitId,
                        'min_quantity' => 1,
                        'unit_price' => $sellPrice,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $variants[] = (object) [
                    'id' => $variantId,
                    'sku' => $sku,
                    'cost_price' => $costPrice,
                    'base_price' => $sellPrice,
                    'product_name' => $pName,
                ];
            }
        }

        // F. Suppliers
        $suppliers = [];
        for ($i = 1; $i <= $spec['suppliers']; $i++) {
            $supCode = sprintf('SUP-%s-%03d', $shortCode, $i);
            $sup = DB::table('suppliers')->where('tenant_id', $tenantId)->where('code', $supCode)->first();
            if (!$sup) {
                $sid = DB::table('suppliers')->insertGetId([
                    'tenant_id' => $tenantId,
                    'code' => $supCode,
                    'name' => "PT Pemasok Ritel {$shortCode} {$i}",
                    'phone' => '0218880' . sprintf('%03d', $i),
                    'email' => strtolower("{$supCode}@supplier.demo.internal"),
                    'address' => "Kawasan Industri Blok {$i}",
                    'payment_terms_days' => ($i % 2 === 0) ? 14 : 30,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $sup = DB::table('suppliers')->where('id', $sid)->first();
            }
            $suppliers[] = $sup;
        }

        // G. Customers (selain Guest)
        $customers = [];
        for ($i = 1; $i <= $spec['customers']; $i++) {
            $custCode = sprintf('CUST-%s-%04d', $shortCode, $i);
            $cust = DB::table('customers')->where('tenant_id', $tenantId)->where('customer_code', $custCode)->first();
            if (!$cust) {
                $cid = DB::table('customers')->insertGetId([
                    'tenant_id' => $tenantId,
                    'customer_code' => $custCode,
                    'customer_type' => ($i % 5 === 0) ? 'business' : 'individual',
                    'name' => "Pelanggan Demo {$shortCode} #{$i}",
                    'display_name' => "Pelanggan #{$i}",
                    'phone' => '0852000' . sprintf('%04d', $i),
                    'is_general_guest' => false,
                    'is_active' => true,
                    'verification_status' => 'approved',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $cust = DB::table('customers')->where('id', $cid)->first();
            }
            if ($i % 5 === 0 && DB::getSchemaBuilder()->hasTable('customer_credit_profiles')) {
                DB::table('customer_credit_profiles')->updateOrInsert(
                    ['tenant_id' => $tenantId, 'customer_id' => $cust->id],
                    [
                        'credit_limit' => 5000000,
                        'payment_term_days' => 14,
                        'allow_overdue_sales' => false,
                        'status' => 'active',
                        'approved_by' => $ownerUser->id,
                        'approved_at' => now(),
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
            }
            $customers[] = $cust;
        }

        $paymentMethods = DB::table('payment_methods')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get()
            ->keyBy('code');

        return [
            'branches' => $branches,
            'warehouses' => $warehouses,
            'cashiers' => $cashiers,
            'variants' => $variants,
            'suppliers' => $suppliers,
            'customers' => $customers,
            'pcsUnitId' => $pcsUnitId,
            'cashAccountId' => $cashAccountId,
            'bankAccountId' => $bankAccountId,
            'paymentMethods' => $paymentMethods,
        ];
    }

    /**
     * Stok awal melalui InventoryService::recordStockIn() agar MAC dan ledger konsisten.
     */
    private function ensureInitialStock(int $tenantId, int $userId, array $master, array $spec): void
    {
        $existingBalances = DB::table('inventory_balances')
            ->where('tenant_id', $tenantId)
            ->get(['warehouse_id', 'product_variant_id'])
            ->mapWithKeys(fn ($b) => ["{$b->warehouse_id}:{$b->product_variant_id}" => true])
            ->all();

        foreach ($master['warehouses'] as $wh) {
            foreach ($master['variants'] as $idx => $variant) {
                $key = "{$wh->id}:{$variant->id}";
                if (isset($existingBalances[$key])) {
                    continue;
                }

                $isLowStock = $idx < $spec['low_stock_items'];
                $qty = $isLowStock ? 4.0 : 80.0;

                $this->inventoryService->recordStockIn(
                    tenantId: $tenantId,
                    warehouseId: (int) $wh->id,
                    productVariantId: (int) $variant->id,
                    quantity: $qty,
                    unitCost: (float) $variant->cost_price,
                    transactionType: 'opening_balance',
                    referenceType: 'DemoInitialStock',
                    referenceId: $tenantId,
                    userId: $userId,
                    notes: 'Stok Awal Demo Environment'
                );

                if ($isLowStock) {
                    $this->inventoryService->updateReorderPoint(
                        tenantId: $tenantId,
                        warehouseId: (int) $wh->id,
                        productVariantId: (int) $variant->id,
                        minStock: 10.0,
                        reorderPoint: 15.0
                    );
                }
            }
        }
    }

    /**
     * Pembelian Cepat (tunai, bank, sebagian/kredit) & PO -> Approve -> GRN (penuh & parsial) -> Pelunasan AP.
     */
    private function seedProcurementAndPayables(int $tenantId, User $ownerUser, array $master, array $spec): void
    {
        $existingGrCount = DB::table('goods_receipts')->where('tenant_id', $tenantId)->count();
        if ($existingGrCount >= ($spec['quick_purchases'] + $spec['po_purchases'])) {
            return;
        }

        $variants = $master['variants'];
        $suppliers = $master['suppliers'];
        $branches = $master['branches'];
        $warehouses = $master['warehouses'];
        $pcsUnitId = $master['pcsUnitId'];
        $cashPm = $master['paymentMethods']->get('CASH') ?? $master['paymentMethods']->first();

        // A. Quick Purchases
        for ($i = 0; $i < $spec['quick_purchases']; $i++) {
            $uuid = $this->deterministicUuid($tenantId, "qp-{$i}");
            $branch = $branches[$i % count($branches)];
            $wh = $warehouses[$i % count($branches)];
            $sup = $suppliers[$i % count($suppliers)];
            $v1 = $variants[$i % count($variants)];
            $v2 = $variants[($i + 1) % count($variants)];

            $isPartial = ($spec['ap_settlements'] > 0 && $i === 0) || ($i % 3 === 2);
            $isBank = !$isPartial && ($i % 2 === 1);
            $unit1 = round((float) $v1->cost_price * 1.05, 2);
            $unit2 = round((float) $v2->cost_price * 1.02, 2);
            $lineTotal = ($unit1 * 10) + ($unit2 * 10);

            $purchaseDate = now()->subDays($i);
            if (!$purchaseDate->isSameMonth(now())) {
                $purchaseDate = now()->startOfMonth();
            }

            $this->quickPurchaseService->createQuickPurchase($tenantId, $ownerUser, [
                'client_purchase_uuid' => $uuid,
                'branch_id' => (int) $branch->id,
                'warehouse_id' => (int) $wh->id,
                'supplier_id' => (int) $sup->id,
                'purchase_date' => $purchaseDate->toDateString(),
                'payment_method' => $isPartial ? 'partial' : ($isBank ? 'bank' : 'cash'),
                'financial_account_id' => $isBank ? $master['bankAccountId'] : $master['cashAccountId'],
                'paid_amount' => $isPartial ? round($lineTotal * 0.4, 2) : null,
                'notes' => 'Pembelian Cepat Demo #' . ($i + 1),
                'items' => [
                    ['product_variant_id' => (int) $v1->id, 'quantity' => 10, 'unit_price' => $unit1, 'discount_amount' => 0],
                    ['product_variant_id' => (int) $v2->id, 'quantity' => 10, 'unit_price' => $unit2, 'discount_amount' => 0],
                ],
            ]);
        }

        // B. PO -> Approve -> GRN (termasuk Partial GRN untuk Professional)
        for ($i = 0; $i < $spec['po_purchases']; $i++) {
            $branch = $branches[$i % count($branches)];
            $wh = $warehouses[$i % count($branches)];
            $sup = $suppliers[$i % count($suppliers)];
            $v1 = $variants[($i + 10) % count($variants)];

            $po = $this->poService->createPurchaseOrder(
                tenantId: $tenantId,
                branchId: (int) $branch->id,
                supplierId: (int) $sup->id,
                items: [[
                    'product_variant_id' => (int) $v1->id,
                    'unit_id' => $pcsUnitId,
                    'ordered_qty' => 20,
                    'unit_price' => (float) $v1->cost_price,
                ]],
                expectedDeliveryDate: now()->addDays(3)->toDateString(),
                notes: 'PO Demo #' . ($i + 1),
                userId: $ownerUser->id
            );

            if ($po->status !== 'approved') {
                $po = $this->poService->approvePurchaseOrder($tenantId, $po->id, $ownerUser->id);
            }
            $poItem = $po->items()->first();

            $isPartialPo = $i < $spec['partial_po'];
            $receiveQty = $isPartialPo ? 12 : 20;

            $this->grnService->receiveFromPurchaseOrder(
                tenantId: $tenantId,
                purchaseOrderId: $po->id,
                warehouseId: (int) $wh->id,
                receivedItems: [[
                    'purchase_order_item_id' => $poItem->id,
                    'received_qty' => $receiveQty,
                    'rejected_qty' => 0,
                    'unit_cost' => (float) $v1->cost_price,
                ]],
                deliveryOrderNumber: 'SJ-DEMO-' . ($i + 1),
                userId: $ownerUser->id,
                notes: $isPartialPo ? 'Penerimaan Parsial Demo' : 'Penerimaan Penuh Demo'
            );
        }

        // C. Pelunasan Utang Usaha Supplier (AccountsPayableService)
        if ($spec['ap_settlements'] > 0 && $cashPm) {
            $openPayables = DB::table('payables')
                ->where('tenant_id', $tenantId)
                ->whereIn('status', ['unpaid', 'partially_paid'])
                ->limit($spec['ap_settlements'])
                ->get();

            foreach ($openPayables as $payable) {
                $settleAmt = round((float) $payable->remaining_amount * 0.5, 2);
                if ($settleAmt > 0) {
                    $this->apService->settlePayment(
                        tenantId: $tenantId,
                        payableId: (int) $payable->id,
                        amount: $settleAmt,
                        paymentMethodId: (int) $cashPm->id,
                        financialAccountId: $master['cashAccountId'],
                        userId: $ownerUser->id,
                        notes: 'Pelunasan Utang Demo'
                    );
                }
            }
        }
    }

    /**
     * Transfer stok antargudang, penyesuaian stok, dan stock opname.
     */
    private function seedInventoryOperations(int $tenantId, int $userId, array $master, array $spec): void
    {
        $warehouses = $master['warehouses'];
        $variants = $master['variants'];

        // A. Stock Transfers (create -> approve -> ship -> receive)
        if ($spec['transfers'] > 0 && count($warehouses) >= 2 && DB::table('stock_transfers')->where('tenant_id', $tenantId)->count() === 0) {
            for ($i = 0; $i < $spec['transfers']; $i++) {
                $srcWh = $warehouses[0];
                $dstWh = $warehouses[1 + ($i % (count($warehouses) - 1))];
                $variant = $variants[($i + 20) % count($variants)];

                $transfer = $this->inventoryService->createStockTransfer(
                    tenantId: $tenantId,
                    sourceWarehouseId: (int) $srcWh->id,
                    destWarehouseId: (int) $dstWh->id,
                    items: [['product_variant_id' => (int) $variant->id, 'quantity' => 5]],
                    notes: 'Transfer Demo #' . ($i + 1),
                    userId: $userId
                );
                $this->inventoryService->approveTransfer($tenantId, $transfer->id, $userId);
                $this->inventoryService->shipTransfer($tenantId, $transfer->id, $userId);
                $trItem = $transfer->items()->first();
                $this->inventoryService->receiveTransfer(
                    tenantId: $tenantId,
                    transferId: $transfer->id,
                    receivedItems: [['item_id' => $trItem->id, 'received_qty' => 5]],
                    userId: $userId
                );
            }
        }

        // B. Penyesuaian stok terkendali
        if ($spec['adjustments'] > 0 && DB::table('inventory_transactions')->where('tenant_id', $tenantId)->where('transaction_type', 'adjustment_out')->count() === 0) {
            for ($i = 0; $i < $spec['adjustments']; $i++) {
                $wh = $warehouses[$i % count($warehouses)];
                $variant = $variants[($i + 30) % count($variants)];
                $this->inventoryService->recordStockOut(
                    tenantId: $tenantId,
                    warehouseId: (int) $wh->id,
                    productVariantId: (int) $variant->id,
                    quantity: 2.0,
                    transactionType: 'adjustment_out',
                    referenceType: 'DemoAdjustment',
                    referenceId: $tenantId,
                    userId: $userId,
                    notes: 'Penyesuaian Barang Rusak Demo #' . ($i + 1)
                );
            }
        }

        // C. Stock Opname (StockOpnameService)
        if ($spec['opnames'] > 0 && DB::table('stock_counts')->where('tenant_id', $tenantId)->count() === 0) {
            for ($i = 0; $i < $spec['opnames']; $i++) {
                $wh = $warehouses[$i % count($warehouses)];
                $vSlice = array_slice($variants, $i * 3, 2);
                $variantIds = array_map(fn ($v) => (int) $v->id, $vSlice);

                $session = $this->stockOpnameService->createSession(
                    tenantId: $tenantId,
                    warehouseId: (int) $wh->id,
                    countType: 'partial',
                    scheduledDate: now()->toDateString(),
                    notes: 'Stock Opname Demo #' . ($i + 1),
                    userId: $userId,
                    variantIds: $variantIds
                );

                $countItemsPayload = [];
                foreach ($session->items as $scItem) {
                    $countItemsPayload[] = [
                        'item_id' => (int) $scItem->id,
                        'counted_qty' => max(0.0, (float) $scItem->system_qty - 1.0),
                        'notes' => 'Selisih opname demo',
                    ];
                }
                $this->stockOpnameService->updateCountItems($tenantId, $session->id, $countItemsPayload);
                $this->stockOpnameService->reconcileAndAdjust($tenantId, $session->id, $userId);
            }
        }
    }

    /**
     * Shift kasir, pergantian shift, transaksi penjualan POS, dan retur penjualan.
     */
    private function seedSalesShiftsAndReturns(int $tenantId, array $master, array $spec): void
    {
        $existingSalesCount = DB::table('sales')->where('tenant_id', $tenantId)->count();
        if ($existingSalesCount >= $spec['sales']) {
            return;
        }

        $cashiers = $master['cashiers'];
        $allVariants = $master['variants'];
        $variants = array_values(array_slice($allVariants, (int) ($spec['low_stock_items'] ?? 0)));
        if (empty($variants)) {
            $variants = $allVariants;
        }
        $customers = $master['customers'];
        $cashPm = $master['paymentMethods']->get('CASH');
        $qrisPm = $master['paymentMethods']->get('QRIS') ?? $cashPm;
        $transferPm = $master['paymentMethods']->get('TRANSFER') ?? $cashPm;
        $tempoPm = $master['paymentMethods']->get('TEMPO');

        // Buka shift awal per cabang/kasir pertama
        $activeShiftsByBranch = [];
        foreach ($cashiers as $idx => $cInfo) {
            $bid = (int) $cInfo['branch']->id;
            if (isset($activeShiftsByBranch[$bid])) {
                continue;
            }
            $regId = (int) DB::table('cash_registers')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $bid)
                ->value('id');

            $existingShift = $this->shiftService->getCurrentShift($tenantId, $bid, (int) $cInfo['user']->id);
            $shift = $existingShift ?? $this->shiftService->openShift(
                tenantId: $tenantId,
                branchId: $bid,
                cashRegisterId: $regId,
                userId: (int) $cInfo['user']->id,
                openingCash: 500000.0,
                notes: 'Shift Demo Awal'
            );

            $activeShiftsByBranch[$bid] = [
                'shift' => $shift,
                'cashier' => $cInfo['user'],
                'warehouse' => $cInfo['warehouse'],
                'register_id' => $regId,
            ];
        }

        $shiftChangeEvery = max(15, (int) floor($spec['sales'] / max(1, $spec['shift_changes'])));
        $createdSales = [];

        for ($i = $existingSalesCount; $i < $spec['sales']; $i++) {
            $cInfo = $cashiers[$i % count($cashiers)];
            $bid = (int) $cInfo['branch']->id;
            $shiftSlot = $activeShiftsByBranch[$bid];

            // Simulasikan pergantian shift berkala
            if ($i > 0 && ($i % $shiftChangeEvery === 0)) {
                $closed = $this->shiftService->closeShift(
                    tenantId: $tenantId,
                    shiftId: (int) $shiftSlot['shift']->id,
                    actualCash: (float) $shiftSlot['shift']->opening_cash,
                    notes: 'Tutup shift pergantian demo'
                );
                $nextShift = $this->shiftService->openShift(
                    tenantId: $tenantId,
                    branchId: $bid,
                    cashRegisterId: $shiftSlot['register_id'],
                    userId: (int) $shiftSlot['cashier']->id,
                    openingCash: 500000.0,
                    notes: 'Shift lanjutan demo'
                );
                $activeShiftsByBranch[$bid]['shift'] = $nextShift;
                $shiftSlot = $activeShiftsByBranch[$bid];
            }

            $v1 = $variants[$i % count($variants)];
            $qty = ($i % 3) + 1;
            $hasDiscount = ($i % 5 === 0);
            $grossEst = (float) $v1->base_price * $qty;
            $discountAmt = $hasDiscount ? round($grossEst * 0.1, 0) : 0.0;
            $tenderEst = round(($grossEst - $discountAmt) * 1.25 + 5000, 0);

            $businessCustomers = array_values(array_filter($customers, fn ($c) => ($c->customer_type ?? '') === 'business'));
            $useTempo = ($tempoPm && !empty($businessCustomers) && $i % 20 === 19);
            $useQris = !$useTempo && ($i % 4 === 1);
            $useTransfer = !$useTempo && !$useQris && ($i % 4 === 2);

            $customerId = $useTempo
                ? (int) $businessCustomers[$i % count($businessCustomers)]->id
                : (($i % 3 === 0) ? (int) $customers[$i % count($customers)]->id : null);

            $paymentEntry = $useTempo
                ? ['payment_method_id' => (int) $tempoPm->id, 'tender_amount' => $tenderEst, 'is_tempo' => true]
                : [
                    'payment_method_id' => (int) ($useQris ? $qrisPm->id : ($useTransfer ? $transferPm->id : $cashPm->id)),
                    'tender_amount' => $tenderEst,
                ];

            $sale = $this->posSalesService->checkout([
                'tenant_id' => $tenantId,
                'branch_id' => $bid,
                'warehouse_id' => (int) $shiftSlot['warehouse']->id,
                'user_id' => (int) $shiftSlot['cashier']->id,
                'cashier_shift_id' => (int) $shiftSlot['shift']->id,
                'customer_id' => $customerId,
                'offline_sale_uuid' => "demo-sale-{$tenantId}-{$i}",
                'transaction_discount_amount' => $discountAmt,
                'items' => [[
                    'product_variant_id' => (int) $v1->id,
                    'quantity' => $qty,
                    'unit_id' => $master['pcsUnitId'],
                ]],
                'payments' => [$paymentEntry],
                'notes' => 'Transaksi Demo #' . ($i + 1),
            ]);

            if (!$useTempo && count($createdSales) < $spec['returns']) {
                $createdSales[] = ['sale' => $sale, 'user_id' => (int) $shiftSlot['cashier']->id];
            }
        }

        // Retur Penjualan melalui SalesReturnService
        $existingReturns = DB::table('sales_returns')->where('tenant_id', $tenantId)->count();
        foreach ($createdSales as $idx => $entry) {
            if ($idx < $existingReturns) {
                continue;
            }
            $sale = $entry['sale']->load('items');
            $firstItem = $sale->items->first();
            if (!$firstItem || (float) $firstItem->quantity < 1) {
                continue;
            }

            $this->salesReturnService->processReturn([
                'tenant_id' => $tenantId,
                'sale_id' => $sale->id,
                'refund_method' => 'cash',
                'reason' => 'Retur Demo Pelanggan',
                'items' => [[
                    'sale_item_id' => $firstItem->id,
                    'quantity' => 1,
                    'return_reason' => 'Barang ditukar/rusak (Demo)',
                ]],
            ], $entry['user_id']);
        }
    }

    /**
     * @return array<int, object>
     */
    private function resolveTargetDemoTenants(?string $tenantFilter = null): array
    {
        $query = DB::table('tenants')
            ->where('is_platform_demo', true)
            ->where('id', '!=', 1)
            ->orderBy('id');

        if ($tenantFilter !== null && trim($tenantFilter) !== '') {
            $filter = trim($tenantFilter);
            $query->where(function ($q) use ($filter) {
                if (ctype_digit($filter)) {
                    $q->where('id', (int) $filter);
                }
                $q->orWhere('slug', $filter);
            });
        }

        $tenants = $query->get()->all();
        if (empty($tenants)) {
            throw new RuntimeException('Tenant demo yang diminta tidak ditemukan atau belum di-provision.');
        }

        return $tenants;
    }

    private function assertValidDemoTenant(int $tenantId): object
    {
        if ($tenantId <= 1) {
            throw new RuntimeException('Operasi dataset demo dilarang pada tenant ID 1.');
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        if (!$tenant || !(bool) $tenant->is_platform_demo) {
            throw new RuntimeException("Tenant #{$tenantId} bukan Platform Demo Environment yang sah.");
        }

        return $tenant;
    }

    private function ensureBranchWarehouse(int $tenantId, int $branchId, int $warehouseId, bool $isDefault): void
    {
        $exists = DB::table('branch_warehouse')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('warehouse_id', $warehouseId)
            ->exists();

        if (!$exists) {
            DB::table('branch_warehouse')->insert([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'is_default' => $isDefault,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function deterministicUuid(int $tenantId, string $seed): string
    {
        $hash = md5("{$tenantId}:{$seed}");
        return sprintf(
            '%s-%s-4%s-8%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            substr($hash, 17, 3),
            substr($hash, 20, 12)
        );
    }

    /**
     * @return array<string, int>
     */
    public function collectTenantCounts(int $tenantId): array
    {
        return [
            'branches' => DB::table('branches')->where('tenant_id', $tenantId)->count(),
            'warehouses' => DB::table('warehouses')->where('tenant_id', $tenantId)->count(),
            'cashiers' => DB::table('tenant_users as tu')
                ->join('users as u', 'u.id', '=', 'tu.user_id')
                ->where('tu.tenant_id', $tenantId)
                ->where('u.role', 'cashier')
                ->count(),
            'products' => DB::table('products')->where('tenant_id', $tenantId)->count(),
            'suppliers' => DB::table('suppliers')->where('tenant_id', $tenantId)->count(),
            'customers' => DB::table('customers')->where('tenant_id', $tenantId)->where('is_general_guest', false)->count(),
            'sales' => DB::table('sales')->where('tenant_id', $tenantId)->count(),
            'goods_receipts' => DB::table('goods_receipts')->where('tenant_id', $tenantId)->count(),
            'stock_transfers' => DB::table('stock_transfers')->where('tenant_id', $tenantId)->count(),
            'sales_returns' => DB::table('sales_returns')->where('tenant_id', $tenantId)->count(),
            'stock_counts' => DB::table('stock_counts')->where('tenant_id', $tenantId)->count(),
            'journal_entries' => DB::table('journal_entries')->where('tenant_id', $tenantId)->count(),
        ];
    }
}
