<?php

namespace App\Modules\Reporting\Application\Services;

use App\Modules\Finance\Domain\Models\Payable;
use App\Modules\Finance\Domain\Models\Receivable;
use App\Modules\Inventory\Domain\Models\InventoryBalance;
use App\Modules\Reporting\Domain\Models\AnalyticsDailyProduct;
use App\Modules\Reporting\Domain\Models\AnalyticsDailySales;
use App\Modules\Sales\Domain\Models\Payment;
use App\Modules\Sales\Domain\Models\Sale;
use App\Modules\Sales\Domain\Models\SaleItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AnalyticsAggregationService
{
    /**
     * Hitung & Proyeksikan Agregat Penjualan Harian (CQRS Read Projection)
     */
    public function aggregateDailySales(int $tenantId, ?string $targetDate = null, ?int $branchId = null): array
    {
        $date = $targetDate ? Carbon::parse($targetDate)->toDateString() : Carbon::today()->toDateString();

        $query = Sale::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereDate('sale_date', $date)
            ->where('status', 'completed');

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        $branches = $branchId
            ? [$branchId]
            : (clone $query)->distinct()->pluck('branch_id')->toArray();

        if (empty($branches)) {
            $defaultBranchId = DB::table('branches')
                ->where('tenant_id', $tenantId)
                ->orderByDesc('is_main_branch')
                ->orderBy('id')
                ->value('id');
            $branches = $defaultBranchId ? [(int) $defaultBranchId] : [];
        }

        $results = [];

        foreach ($branches as $bId) {
            $bQuery = Sale::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $bId)
                ->whereDate('sale_date', $date)
                ->where('status', 'completed');

            $totalOrders = (int) (clone $bQuery)->count();
            $grossSales = (float) (clone $bQuery)->sum('subtotal');
            $discounts = (float) (clone $bQuery)->sum('discount_amount');
            $taxes = (float) (clone $bQuery)->sum('tax_amount');
            $netSales = max(0.0, $grossSales - $discounts);

            // Hitung HPP COGS dari sale items
            $saleIds = (clone $bQuery)->pluck('id')->toArray();
            $cogs = 0.0;
            if (!empty($saleIds)) {
                $cogs = (float) SaleItem::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('sale_id', $saleIds)
                    ->select(DB::raw('SUM(quantity * unit_cost) as total_cogs'))
                    ->value('total_cogs');
            }

            $grossProfit = $netSales - $cogs;

            $record = AnalyticsDailySales::withoutGlobalScopes()->updateOrCreate(
                [
                    'branch_id' => $bId,
                    'date' => $date,
                ],
                [
                    'tenant_id' => $tenantId,
                    'total_orders' => $totalOrders,
                    'gross_sales' => $grossSales,
                    'discounts' => $discounts,
                    'taxes' => $taxes,
                    'net_sales' => $netSales,
                    'cogs' => $cogs,
                    'gross_profit' => $grossProfit,
                ]
            );

            $results[] = $record;
        }

        return $results;
    }

    /**
     * Hitung & Proyeksikan Agregat Kinerja Produk Harian
     */
    public function aggregateDailyProducts(int $tenantId, ?string $targetDate = null, ?int $branchId = null): array
    {
        $date = $targetDate ? Carbon::parse($targetDate)->toDateString() : Carbon::today()->toDateString();

        $query = SaleItem::withoutGlobalScopes()
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->where('sale_items.tenant_id', $tenantId)
            ->whereDate('sales.sale_date', $date)
            ->where('sales.status', 'completed');

        if ($branchId) {
            $query->where('sales.branch_id', $branchId);
        }

        $items = $query->select(
            'sales.branch_id',
            'sale_items.product_variant_id',
            DB::raw('SUM(sale_items.quantity) as total_qty'),
            DB::raw('SUM(sale_items.subtotal) as total_gross'),
            DB::raw('SUM(sale_items.discount_amount) as total_discount'),
            DB::raw('SUM(sale_items.quantity * sale_items.unit_cost) as total_cogs')
        )
        ->groupBy('sales.branch_id', 'sale_items.product_variant_id')
        ->get();

        $results = [];

        foreach ($items as $item) {
            $bId = (int) $item->branch_id;
            $pvId = (int) $item->product_variant_id;
            $qty = (float) $item->total_qty;
            $gross = (float) $item->total_gross;
            $disc = (float) $item->total_discount;
            $cogs = (float) $item->total_cogs;
            $net = max(0.0, $gross - $disc);
            $profit = $net - $cogs;

            $record = AnalyticsDailyProduct::withoutGlobalScopes()->updateOrCreate(
                [
                    'branch_id' => $bId,
                    'product_variant_id' => $pvId,
                    'date' => $date,
                ],
                [
                    'tenant_id' => $tenantId,
                    'quantity_sold' => $qty,
                    'gross_sales' => $gross,
                    'discounts' => $disc,
                    'net_sales' => $net,
                    'cogs' => $cogs,
                    'profit' => $profit,
                ]
            );

            $results[] = $record;
        }

        return $results;
    }

    /**
     * Dapatkan Ringkasan Dashboard Eksekutif Lengkap (Executive Dashboard KPIs)
     */
    public function getExecutiveDashboard(int $tenantId, ?int $branchId = null, ?string $targetDate = null, string $period = 'today'): array
    {
        $anchorDate = $targetDate ? Carbon::parse($targetDate) : Carbon::today();
        [$startDateObj, $endDateObj] = match ($period) {
            'yesterday' => [Carbon::yesterday(), Carbon::yesterday()],
            '7days' => [$anchorDate->copy()->subDays(6), $anchorDate->copy()],
            'month' => [$anchorDate->copy()->startOfMonth(), $anchorDate->copy()->endOfMonth()],
            'custom' => [$anchorDate->copy(), $anchorDate->copy()],
            default => [Carbon::today(), Carbon::today()],
        };

        $startDate = $startDateObj->toDateString();
        $endDate = $endDateObj->toDateString();
        $date = $endDate;

        // 1. Jalankan Agregasi Real-Time untuk tanggal target (bila single day)
        if ($startDate === $endDate) {
            $this->aggregateDailySales($tenantId, $date, $branchId);
            $this->aggregateDailyProducts($tenantId, $date, $branchId);
        } else {
            $this->aggregateDailySales($tenantId, Carbon::today()->toDateString(), $branchId);
        }

        // 2. Ambil KPI Penjualan langsung dari transaksi completed pada rentang tanggal
        $salesRangeQuery = Sale::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereBetween(DB::raw('DATE(sale_date)'), [$startDate, $endDate])
            ->where('status', 'completed');

        if ($branchId) {
            $salesRangeQuery->where('branch_id', $branchId);
        }

        $totalOrders = (int) (clone $salesRangeQuery)->count();
        $grossSales = (float) (clone $salesRangeQuery)->sum('subtotal');
        $discounts = (float) (clone $salesRangeQuery)->sum('discount_amount');
        $netSales = max(0.0, $grossSales - $discounts);

        $saleIds = (clone $salesRangeQuery)->pluck('id')->toArray();
        $cogs = 0.0;
        if (!empty($saleIds)) {
            $cogs = (float) SaleItem::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('sale_id', $saleIds)
                ->select(DB::raw('SUM(quantity * unit_cost) as total_cogs'))
                ->value('total_cogs');
        }
        $grossProfit = $netSales - $cogs;
        $aov = $totalOrders > 0 ? round($netSales / $totalOrders, 2) : 0.0;

        // 3. Produk Terlaris (Top 5 Best Sellers dalam rentang tanggal)
        $topProductsQuery = SaleItem::withoutGlobalScopes()
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->join('product_variants', 'sale_items.product_variant_id', '=', 'product_variants.id')
            ->join('products', 'product_variants.product_id', '=', 'products.id')
            ->where('sale_items.tenant_id', $tenantId)
            ->whereBetween(DB::raw('DATE(sales.sale_date)'), [$startDate, $endDate])
            ->where('sales.status', 'completed');

        if ($branchId) {
            $topProductsQuery->where('sales.branch_id', $branchId);
        }

        $topProductRows = $topProductsQuery
            ->select(
                'sale_items.product_variant_id',
                'products.product_name',
                'product_variants.variant_name',
                DB::raw('SUM(sale_items.quantity) as quantity_sold'),
                DB::raw('SUM(GREATEST(0, sale_items.subtotal - sale_items.discount_amount)) as net_sales'),
                DB::raw('SUM(sale_items.quantity * sale_items.unit_cost) as total_cogs')
            )
            ->groupBy('sale_items.product_variant_id', 'products.product_name', 'product_variants.variant_name')
            ->orderByDesc('quantity_sold')
            ->limit(5)
            ->get();

        $topProducts = [];
        foreach ($topProductRows as $p) {
            $pNet = (float) $p->net_sales;
            $pCogs = (float) $p->total_cogs;
            $topProducts[] = [
                'variant_id' => (int) $p->product_variant_id,
                'product_name' => $p->product_name ?: 'Produk',
                'variant_name' => $p->variant_name,
                'quantity_sold' => (float) $p->quantity_sold,
                'net_sales' => round($pNet, 2),
                'profit' => round($pNet - $pCogs, 2),
            ];
        }

        // 3b. Tren Penjualan 7 Hari Terakhir per Cabang
        $trendEnd = $endDateObj->copy();
        $trendStart = $trendEnd->copy()->subDays(6);

        $branchPalette = ['#0D9488', '#6366F1', '#F59E0B', '#EC4899', '#0EA5E9', '#8B5CF6', '#10B981'];
        $branchesList = DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->orderByDesc('is_main_branch')
            ->orderBy('id')
            ->get(['id', 'name']);

        $trendBranches = [];
        foreach ($branchesList as $idx => $b) {
            $trendBranches[] = [
                'id' => (int) $b->id,
                'name' => (string) $b->name,
                'color' => $branchPalette[$idx % count($branchPalette)],
            ];
        }

        $dailyBranchRows = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->whereBetween(DB::raw('DATE(sale_date)'), [$trendStart->toDateString(), $trendEnd->toDateString()])
            ->selectRaw('DATE(sale_date) as sale_day, branch_id, COUNT(*) as orders, SUM(GREATEST(0, subtotal - discount_amount)) as net_sales')
            ->groupBy(DB::raw('DATE(sale_date)'), 'branch_id')
            ->get();

        $salesMatrix = [];
        foreach ($dailyBranchRows as $row) {
            $salesMatrix[$row->sale_day][(int) $row->branch_id] = [
                'net_sales' => round((float) $row->net_sales, 2),
                'orders' => (int) $row->orders,
            ];
        }

        $dayShortNames = [
            0 => 'Min',
            1 => 'Sen',
            2 => 'Sel',
            3 => 'Rab',
            4 => 'Kam',
            5 => 'Jum',
            6 => 'Sab',
        ];

        $trendDays = [];
        $peakDay = null;
        for ($d = $trendStart->copy(); $d->lte($trendEnd); $d->addDay()) {
            $dStr = $d->toDateString();
            $dayTotal = 0.0;
            $dayOrders = 0;
            $byBranch = [];
            foreach ($trendBranches as $tb) {
                $cell = $salesMatrix[$dStr][$tb['id']] ?? ['net_sales' => 0.0, 'orders' => 0];
                $dayTotal += $cell['net_sales'];
                $dayOrders += $cell['orders'];
                $byBranch[] = [
                    'branch_id' => $tb['id'],
                    'branch_name' => $tb['name'],
                    'color' => $tb['color'],
                    'net_sales' => $cell['net_sales'],
                    'orders' => $cell['orders'],
                ];
            }

            $dayEntry = [
                'date' => $dStr,
                'day' => $dayShortNames[(int) $d->dayOfWeek],
                'label' => $d->translatedFormat('d M'),
                'total_sales' => round($dayTotal, 2),
                'total_orders' => $dayOrders,
                'by_branch' => $byBranch,
            ];
            $trendDays[] = $dayEntry;

            if ($peakDay === null || $dayEntry['total_sales'] > $peakDay['total_sales']) {
                $peakDay = [
                    'day' => $dayEntry['day'],
                    'label' => $dayEntry['label'],
                    'total_sales' => $dayEntry['total_sales'],
                ];
            }
        }

        // 4. Peringatan Stok Kritis (Low Stock Warning dari Modul 4)
        $lowStockQuery = InventoryBalance::withoutGlobalScopes()
            ->with('variant.product')
            ->where('tenant_id', $tenantId)
            ->whereRaw('available_qty <= reorder_point_qty')
            ->limit(5);

        $lowStockAlerts = [];
        foreach ($lowStockQuery->get() as $inv) {
            $lowStockAlerts[] = [
                'warehouse_id' => $inv->warehouse_id,
                'product_name' => $inv->variant && $inv->variant->product ? $inv->variant->product->product_name : 'Produk',
                'available_qty' => (float) $inv->available_qty,
                'reorder_point' => (float) $inv->reorder_point_qty,
            ];
        }

        // 5. Ringkasan Piutang (AR) & Utang (AP)
        $unpaidReceivables = (float) Receivable::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['unpaid', 'partially_paid'])
            ->sum('remaining_amount');

        $unpaidPayables = (float) Payable::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['unpaid', 'partially_paid'])
            ->sum('remaining_amount');

        return [
            'date' => $date,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'period' => $period,
            'branch_id' => $branchId,
            'kpis' => [
                'total_orders' => $totalOrders,
                'gross_sales' => round($grossSales, 2),
                'discounts' => round($discounts, 2),
                'net_sales' => round($netSales, 2),
                'cogs' => round($cogs, 2),
                'gross_profit' => round($grossProfit, 2),
                'average_order_value' => $aov,
                'margin_percent' => $netSales > 0 ? round(($grossProfit / $netSales) * 100, 2) : 0.0,
            ],
            'weekly_branch_trends' => [
                'branches' => $trendBranches,
                'days' => $trendDays,
                'peak_day' => $peakDay,
            ],
            'top_products' => $topProducts,
            'low_stock_alerts' => $lowStockAlerts,
            'finance_summary' => [
                'unpaid_receivables' => round($unpaidReceivables, 2),
                'unpaid_payables' => round($unpaidPayables, 2),
            ],
        ];
    }
}
