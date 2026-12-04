<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantReportsController extends Controller
{
    public function center(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }
        if ($user && !$user->canAccessTenant($tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke tenant ini.');
        }

        $group = trim((string) $request->query('group', 'sales'));
        $report = trim((string) $request->query('report', 'sales_summary'));
        $startDate = $request->query('start_date')
            ? Carbon::parse((string) $request->query('start_date'))->toDateString()
            : Carbon::now()->startOfMonth()->toDateString();
        $endDate = $request->query('end_date')
            ? Carbon::parse((string) $request->query('end_date'))->toDateString()
            : Carbon::now()->toDateString();

        $rawBranch = $request->query('branch_id');
        $branchId = ($rawBranch && $rawBranch !== 'all') ? (int) $rawBranch : null;
        if ($branchId !== null && $user && !$user->canAccessBranch($branchId, $tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke laporan cabang ini.');
        }

        $rawWh = $request->query('warehouse_id');
        $warehouseId = ($rawWh && $rawWh !== 'all') ? (int) $rawWh : null;

        $search = strtolower(trim((string) $request->query('search', '')));

        $branches = DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->orderByDesc('is_main_branch')
            ->orderBy('id')
            ->get(['id', 'name']);

        $warehouses = DB::table('warehouses')
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get(['id', 'name', 'warehouse_code']);

        $payload = match ($report) {
            // 1. PENJUALAN
            'sales_by_payment' => $this->salesByPayment($tenantId, $startDate, $endDate, $branchId, $search),
            'sales_by_cashier' => $this->salesByCashier($tenantId, $startDate, $endDate, $branchId, $search),
            'sales_by_product' => $this->salesByProduct($tenantId, $startDate, $endDate, $branchId, $search),
            'sales_by_customer' => $this->salesByCustomer($tenantId, $startDate, $endDate, $branchId, $search),
            'sales_discounts_returns' => $this->salesDiscountsTax($tenantId, $startDate, $endDate, $branchId, $search),

            // 2. STOK & GUDANG
            'inventory_valuation' => $this->inventoryValuation($tenantId, $warehouseId, $search),
            'inventory_stock_card' => $this->inventoryStockCard($tenantId, $startDate, $endDate, $warehouseId, $search),
            'inventory_turnover' => $this->inventoryTurnover($tenantId, $startDate, $endDate, $warehouseId, $search),
            'inventory_critical' => $this->inventoryCritical($tenantId, $warehouseId, $search),
            'inventory_opname' => $this->inventoryOpname($tenantId, $startDate, $endDate, $warehouseId, $search),

            // 3. PEMBELIAN & SUPPLIER
            'procurement_orders' => $this->procurementOrders($tenantId, $startDate, $endDate, $branchId, $search),
            'procurement_by_supplier' => $this->procurementBySupplier($tenantId, $startDate, $endDate, $branchId, $search),

            // 4. KEUANGAN & PAJAK
            'finance_pnl' => $this->financePnl($tenantId, $startDate, $endDate, $branchId),
            'finance_cashflow' => $this->financeCashflow($tenantId, $startDate, $endDate, $branchId, $search),
            'finance_ar_ap' => $this->financeArAp($tenantId, $branchId, $search),
            'finance_tax' => $this->financeTax($tenantId, $startDate, $endDate, $branchId, $search),

            default => $this->salesSummary($tenantId, $startDate, $endDate, $branchId, $search),
        };

        $payload['group'] = $group;
        $payload['report'] = $report;
        $payload['start_date'] = $startDate;
        $payload['end_date'] = $endDate;
        $payload['branches'] = $branches;
        $payload['warehouses'] = $warehouses;

        return ApiResponse::success($payload, 'Laporan berhasil dimuat.');
    }

    private function salesSummary(int $tenantId, string $start, string $end, ?int $branchId, string $search): array
    {
        $q = DB::table('sales as s')
            ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->where('s.tenant_id', $tenantId)
            ->where('s.status', 'completed')
            ->whereBetween(DB::raw('DATE(s.sale_date)'), [$start, $end]);

        if ($branchId) {
            $q->where('s.branch_id', $branchId);
        }
        if ($search !== '') {
            $q->where('b.name', 'like', "%{$search}%");
        }

        $rows = $q->selectRaw('DATE(s.sale_date) as sale_day, COALESCE(b.name, "-") as branch_name, COUNT(*) as orders, SUM(s.subtotal) as gross_sales, SUM(s.discount_amount) as discounts, SUM(s.tax_amount) as taxes, SUM(s.grand_total) as net_sales')
            ->groupBy(DB::raw('DATE(s.sale_date)'), 'b.name')
            ->orderByDesc('sale_day')
            ->get()
            ->map(fn ($r) => [
                'sale_day' => $r->sale_day,
                'branch_name' => $r->branch_name,
                'orders' => (int) $r->orders,
                'gross_sales' => round((float) $r->gross_sales, 2),
                'discounts' => round((float) $r->discounts, 2),
                'taxes' => round((float) $r->taxes, 2),
                'net_sales' => round((float) $r->net_sales, 2),
            ])->values()->all();

        $totalOrders = array_sum(array_column($rows, 'orders'));
        $totalGross = array_sum(array_column($rows, 'gross_sales'));
        $totalNet = array_sum(array_column($rows, 'net_sales'));
        $totalDisc = array_sum(array_column($rows, 'discounts'));

        return [
            'title' => 'Rekap Penjualan Harian & Per Cabang',
            'subtitle' => 'Ringkasan transaksi penjualan selesai per hari dan cabang',
            'kpis' => [
                ['label' => 'Total Nota', 'value' => $totalOrders, 'format' => 'number'],
                ['label' => 'Penjualan Kotor', 'value' => $totalGross, 'format' => 'currency'],
                ['label' => 'Total Diskon', 'value' => $totalDisc, 'format' => 'currency'],
                ['label' => 'Total Penjualan Bersih', 'value' => $totalNet, 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'sale_day', 'label' => 'Tanggal', 'align' => 'left'],
                ['key' => 'branch_name', 'label' => 'Cabang', 'align' => 'left'],
                ['key' => 'orders', 'label' => 'Nota', 'align' => 'right', 'format' => 'number'],
                ['key' => 'gross_sales', 'label' => 'Kotor', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'discounts', 'label' => 'Diskon', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'taxes', 'label' => 'Pajak', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'net_sales', 'label' => 'Penjualan Bersih', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function salesByPayment(int $tenantId, string $start, string $end, ?int $branchId, string $search): array
    {
        $q = DB::table('payment_allocations as pa')
            ->join('payments as p', 'p.id', '=', 'pa.payment_id')
            ->join('payment_methods as pm', 'pm.id', '=', 'p.payment_method_id')
            ->join('sales as s', 's.id', '=', 'pa.allocatable_id')
            ->where('pa.allocatable_type', 'like', '%Sale%')
            ->where('s.tenant_id', $tenantId)
            ->where('s.status', 'completed')
            ->whereBetween(DB::raw('DATE(s.sale_date)'), [$start, $end]);

        if ($branchId) {
            $q->where('s.branch_id', $branchId);
        }
        if ($search !== '') {
            $q->where('pm.name', 'like', "%{$search}%");
        }

        $raw = $q->selectRaw('pm.name as method_name, COUNT(DISTINCT s.id) as tx_count, SUM(pa.amount) as total_amount')
            ->groupBy('pm.name')
            ->orderByDesc('total_amount')
            ->get();

        $grand = max(1.0, (float) $raw->sum('total_amount'));
        $rows = $raw->map(fn ($r) => [
            'method_name' => $r->method_name,
            'tx_count' => (int) $r->tx_count,
            'total_amount' => round((float) $r->total_amount, 2),
            'share_pct' => round(((float) $r->total_amount / $grand) * 100, 1),
        ])->values()->all();

        $totalNominal = array_sum(array_column($rows, 'total_amount'));
        $totalTx = array_sum(array_column($rows, 'tx_count'));

        return [
            'title' => 'Penjualan per Metode Pembayaran',
            'subtitle' => 'Pembagian penerimaan kasir berdasarkan metode bayar (Tunai, QRIS, Transfer, dll.)',
            'kpis' => [
                ['label' => 'Metode Aktif Terpakai', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Transaksi', 'value' => $totalTx, 'format' => 'number'],
                ['label' => 'Total Penerimaan', 'value' => $totalNominal, 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'method_name', 'label' => 'Metode Pembayaran', 'align' => 'left'],
                ['key' => 'tx_count', 'label' => 'Jumlah Nota', 'align' => 'right', 'format' => 'number'],
                ['key' => 'total_amount', 'label' => 'Total Nominal', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'share_pct', 'label' => 'Porsi (%)', 'align' => 'right', 'format' => 'percent'],
            ],
            'rows' => $rows,
        ];
    }

    private function salesByCashier(int $tenantId, string $start, string $end, ?int $branchId, string $search): array
    {
        $q = DB::table('sales as s')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->where('s.tenant_id', $tenantId)
            ->where('s.status', 'completed')
            ->whereBetween(DB::raw('DATE(s.sale_date)'), [$start, $end]);

        if ($branchId) {
            $q->where('s.branch_id', $branchId);
        }
        if ($search !== '') {
            $q->where('u.name', 'like', "%{$search}%");
        }

        $rows = $q->selectRaw('COALESCE(u.name, "Kasir") as cashier_name, COALESCE(b.name, "-") as branch_name, COUNT(*) as orders, SUM(s.grand_total) as total_sales')
            ->groupBy('u.name', 'b.name')
            ->orderByDesc('total_sales')
            ->get()
            ->map(fn ($r) => [
                'cashier_name' => $r->cashier_name,
                'branch_name' => $r->branch_name,
                'orders' => (int) $r->orders,
                'total_sales' => round((float) $r->total_sales, 2),
                'aov' => (int) $r->orders > 0 ? round((float) $r->total_sales / (int) $r->orders, 2) : 0,
            ])->values()->all();

        $totalSales = array_sum(array_column($rows, 'total_sales'));
        $totalOrders = array_sum(array_column($rows, 'orders'));

        return [
            'title' => 'Rekap Kinerja Kasir',
            'subtitle' => 'Perbandingan jumlah transaksi dan omzet per kasir',
            'kpis' => [
                ['label' => 'Jumlah Kasir Aktif', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Nota', 'value' => $totalOrders, 'format' => 'number'],
                ['label' => 'Total Omzet Kasir', 'value' => $totalSales, 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'cashier_name', 'label' => 'Nama Kasir', 'align' => 'left'],
                ['key' => 'branch_name', 'label' => 'Cabang', 'align' => 'left'],
                ['key' => 'orders', 'label' => 'Jumlah Nota', 'align' => 'right', 'format' => 'number'],
                ['key' => 'aov', 'label' => 'Rata-rata / Nota', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'total_sales', 'label' => 'Total Penjualan', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function salesByProduct(int $tenantId, string $start, string $end, ?int $branchId, string $search): array
    {
        $q = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->leftJoin('product_variants as pv', 'pv.id', '=', 'si.product_variant_id')
            ->leftJoin('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('product_categories as pc', 'pc.id', '=', 'p.product_category_id')
            ->where('s.tenant_id', $tenantId)
            ->where('s.status', 'completed')
            ->whereBetween(DB::raw('DATE(s.sale_date)'), [$start, $end]);

        if ($branchId) {
            $q->where('s.branch_id', $branchId);
        }
        if ($search !== '') {
            $q->where(function ($sub) use ($search) {
                $sub->where('si.product_name', 'like', "%{$search}%")
                    ->orWhere('pv.sku', 'like', "%{$search}%")
                    ->orWhere('pc.name', 'like', "%{$search}%");
            });
        }

        $rows = $q->selectRaw('COALESCE(pv.sku, "-") as sku, si.product_name, COALESCE(pc.name, "Umum") as category_name, SUM(si.quantity) as qty_sold, SUM(GREATEST(0, si.subtotal - si.discount_amount)) as net_sales, SUM(si.quantity * si.unit_cost) as cogs')
            ->groupBy('pv.sku', 'si.product_name', 'pc.name')
            ->orderByDesc('net_sales')
            ->limit(200)
            ->get()
            ->map(function ($r) {
                $net = (float) $r->net_sales;
                $cogs = (float) $r->cogs;
                $profit = $net - $cogs;
                return [
                    'sku' => $r->sku,
                    'product_name' => $r->product_name,
                    'category_name' => $r->category_name,
                    'qty_sold' => round((float) $r->qty_sold, 2),
                    'net_sales' => round($net, 2),
                    'cogs' => round($cogs, 2),
                    'gross_profit' => round($profit, 2),
                    'margin_pct' => $net > 0 ? round(($profit / $net) * 100, 1) : 0,
                ];
            })->values()->all();

        $totalQty = array_sum(array_column($rows, 'qty_sold'));
        $totalNet = array_sum(array_column($rows, 'net_sales'));
        $totalProfit = array_sum(array_column($rows, 'gross_profit'));

        return [
            'title' => 'Penjualan per Produk & Laba Kotor',
            'subtitle' => 'Volume penjualan, omzet, HPP (FIFO), dan margin kotor per produk',
            'kpis' => [
                ['label' => 'Varian Terjual', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Unit Terjual', 'value' => $totalQty, 'format' => 'number'],
                ['label' => 'Total Omzet Produk', 'value' => $totalNet, 'format' => 'currency'],
                ['label' => 'Total Laba Kotor', 'value' => $totalProfit, 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'sku', 'label' => 'SKU', 'align' => 'left'],
                ['key' => 'product_name', 'label' => 'Produk', 'align' => 'left'],
                ['key' => 'category_name', 'label' => 'Kategori', 'align' => 'left'],
                ['key' => 'qty_sold', 'label' => 'Qty', 'align' => 'right', 'format' => 'number'],
                ['key' => 'net_sales', 'label' => 'Omzet', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'cogs', 'label' => 'HPP', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'gross_profit', 'label' => 'Laba Kotor', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'margin_pct', 'label' => 'Margin (%)', 'align' => 'right', 'format' => 'percent'],
            ],
            'rows' => $rows,
        ];
    }

    private function salesByCustomer(int $tenantId, string $start, string $end, ?int $branchId, string $search): array
    {
        $q = DB::table('sales as s')
            ->join('customers as c', 'c.id', '=', 's.customer_id')
            ->where('s.tenant_id', $tenantId)
            ->where('s.status', 'completed')
            ->whereBetween(DB::raw('DATE(s.sale_date)'), [$start, $end]);

        if ($branchId) {
            $q->where('s.branch_id', $branchId);
        }
        if ($search !== '') {
            $q->where(function ($sub) use ($search) {
                $sub->where('c.name', 'like', "%{$search}%")
                    ->orWhere('c.phone', 'like', "%{$search}%");
            });
        }

        $rows = $q->selectRaw('c.name as customer_name, COALESCE(c.phone, "-") as phone, COUNT(*) as orders, SUM(s.grand_total) as total_spent')
            ->groupBy('c.id', 'c.name', 'c.phone')
            ->orderByDesc('total_spent')
            ->limit(100)
            ->get()
            ->map(fn ($r) => [
                'customer_name' => $r->customer_name,
                'phone' => $r->phone,
                'orders' => (int) $r->orders,
                'total_spent' => round((float) $r->total_spent, 2),
                'avg_spent' => (int) $r->orders > 0 ? round((float) $r->total_spent / (int) $r->orders, 2) : 0,
            ])->values()->all();

        $totalSpent = array_sum(array_column($rows, 'total_spent'));

        return [
            'title' => 'Pelanggan Terbaik (Top Customers)',
            'subtitle' => 'Peringkat pelanggan terdaftar berdasarkan nilai belanja',
            'kpis' => [
                ['label' => 'Pelanggan Bertransaksi', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Belanja Member', 'value' => $totalSpent, 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'customer_name', 'label' => 'Nama Pelanggan', 'align' => 'left'],
                ['key' => 'phone', 'label' => 'No. HP', 'align' => 'left'],
                ['key' => 'orders', 'label' => 'Frekuensi', 'align' => 'right', 'format' => 'number'],
                ['key' => 'avg_spent', 'label' => 'Rata-rata / Nota', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'total_spent', 'label' => 'Total Belanja', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function salesDiscountsTax(int $tenantId, string $start, string $end, ?int $branchId, string $search): array
    {
        $q = DB::table('sales as s')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->where('s.tenant_id', $tenantId)
            ->where('s.status', 'completed')
            ->whereBetween(DB::raw('DATE(s.sale_date)'), [$start, $end])
            ->where(function ($w) {
                $w->where('s.discount_amount', '>', 0)->orWhere('s.tax_amount', '>', 0);
            });

        if ($branchId) {
            $q->where('s.branch_id', $branchId);
        }
        if ($search !== '') {
            $q->where(function ($sub) use ($search) {
                $sub->where('s.invoice_number', 'like', "%{$search}%")
                    ->orWhere('c.name', 'like', "%{$search}%");
            });
        }

        $rows = $q->orderByDesc('s.id')
            ->limit(200)
            ->get([
                DB::raw('DATE(s.sale_date) as sale_day'),
                's.invoice_number',
                DB::raw('COALESCE(c.name, "Pelanggan Umum") as customer_name'),
                's.subtotal',
                's.discount_amount',
                's.tax_amount',
                's.grand_total',
            ])
            ->map(fn ($r) => [
                'sale_day' => $r->sale_day,
                'invoice_number' => $r->invoice_number,
                'customer_name' => $r->customer_name,
                'subtotal' => round((float) $r->subtotal, 2),
                'discount_amount' => round((float) $r->discount_amount, 2),
                'tax_amount' => round((float) $r->tax_amount, 2),
                'grand_total' => round((float) $r->grand_total, 2),
            ])->values()->all();

        return [
            'title' => 'Rekap Diskon & Pajak Penjualan',
            'subtitle' => 'Daftar transaksi yang memuat potongan diskon atau PPN',
            'kpis' => [
                ['label' => 'Transaksi Terkait', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Diskon Diberikan', 'value' => array_sum(array_column($rows, 'discount_amount')), 'format' => 'currency'],
                ['label' => 'Total Pajak (PPN)', 'value' => array_sum(array_column($rows, 'tax_amount')), 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'sale_day', 'label' => 'Tanggal', 'align' => 'left'],
                ['key' => 'invoice_number', 'label' => 'No. Nota', 'align' => 'left'],
                ['key' => 'customer_name', 'label' => 'Pelanggan', 'align' => 'left'],
                ['key' => 'subtotal', 'label' => 'Subtotal', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'discount_amount', 'label' => 'Diskon', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'tax_amount', 'label' => 'Pajak', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'grand_total', 'label' => 'Grand Total', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function inventoryValuation(int $tenantId, ?int $warehouseId, string $search): array
    {
        $q = DB::table('inventory_balances as ib')
            ->join('warehouses as w', 'w.id', '=', 'ib.warehouse_id')
            ->join('product_variants as pv', 'pv.id', '=', 'ib.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('ib.tenant_id', $tenantId);

        if ($warehouseId) {
            $q->where('ib.warehouse_id', $warehouseId);
        }
        if ($search !== '') {
            $q->where(function ($sub) use ($search) {
                $sub->where('p.product_name', 'like', "%{$search}%")
                    ->orWhere('pv.sku', 'like', "%{$search}%")
                    ->orWhere('w.name', 'like', "%{$search}%");
            });
        }

        $fifoValues = DB::table('inventory_cost_balances')
            ->where('tenant_id', $tenantId)
            ->where('total_quantity', '>', 0)
            ->get(['warehouse_id', 'product_variant_id', 'total_value', 'total_quantity', 'moving_average_cost'])
            ->keyBy(fn ($r) => $r->warehouse_id . '_' . $r->product_variant_id);

        $rows = $q->orderBy('w.name')->orderBy('p.product_name')->get([
            'ib.warehouse_id',
            'ib.product_variant_id',
            'w.name as warehouse_name',
            'pv.sku',
            'p.product_name',
            'pv.variant_name',
            'ib.available_qty',
        ])->map(function ($r) use ($fifoValues) {
            $key = $r->warehouse_id . '_' . $r->product_variant_id;
            $qty = (float) $r->available_qty;
            $fifo = $fifoValues->get($key);
            if ($fifo && (float) $fifo->total_quantity > 0) {
                $avgCost = (float) ($fifo->moving_average_cost ?: ((float) $fifo->total_value / (float) $fifo->total_quantity));
                $totalVal = max(0.0, $qty) * $avgCost;
            } else {
                $avgCost = 0.0;
                $totalVal = 0.0;
            }

            return [
                'warehouse_name' => $r->warehouse_name,
                'sku' => $r->sku ?: '-',
                'product_name' => $r->product_name . ($r->variant_name ? " ({$r->variant_name})" : ''),
                'available_qty' => round($qty, 2),
                'avg_cost' => round($avgCost, 2),
                'asset_value' => round($totalVal, 2),
            ];
        })->values()->all();

        return [
            'title' => 'Valuasi Nilai Aset Stok per Gudang (FIFO)',
            'subtitle' => 'Nilai rupiah modal barang yang tersimpan di setiap gudang saat ini',
            'kpis' => [
                ['label' => 'Total Baris SKU', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Unit Tersedia', 'value' => array_sum(array_column($rows, 'available_qty')), 'format' => 'number'],
                ['label' => 'Total Nilai Aset Stok', 'value' => array_sum(array_column($rows, 'asset_value')), 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'warehouse_name', 'label' => 'Gudang', 'align' => 'left'],
                ['key' => 'sku', 'label' => 'SKU', 'align' => 'left'],
                ['key' => 'product_name', 'label' => 'Nama Barang', 'align' => 'left'],
                ['key' => 'available_qty', 'label' => 'Stok Tersedia', 'align' => 'right', 'format' => 'number'],
                ['key' => 'avg_cost', 'label' => 'HPP / Unit', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'asset_value', 'label' => 'Nilai Aset (Rp)', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function inventoryStockCard(int $tenantId, string $start, string $end, ?int $warehouseId, string $search): array
    {
        $q = DB::table('inventory_transaction_items as iti')
            ->join('inventory_transactions as it', 'it.id', '=', 'iti.inventory_transaction_id')
            ->join('warehouses as w', 'w.id', '=', 'it.warehouse_id')
            ->join('product_variants as pv', 'pv.id', '=', 'iti.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('it.tenant_id', $tenantId)
            ->whereBetween(DB::raw('DATE(it.transaction_date)'), [$start, $end]);

        if ($warehouseId) {
            $q->where('it.warehouse_id', $warehouseId);
        }
        if ($search !== '') {
            $q->where(function ($sub) use ($search) {
                $sub->where('p.product_name', 'like', "%{$search}%")
                    ->orWhere('pv.sku', 'like', "%{$search}%")
                    ->orWhere('it.transaction_number', 'like', "%{$search}%");
            });
        }

        $rows = $q->orderByDesc('it.id')
            ->limit(250)
            ->get([
                DB::raw('DATE(it.transaction_date) as tx_date'),
                'it.transaction_number',
                'w.name as warehouse_name',
                'pv.sku',
                'p.product_name',
                'it.transaction_type',
                'iti.quantity',
                'iti.balance_after_qty',
                'it.notes',
            ])
            ->map(fn ($r) => [
                'tx_date' => $r->tx_date,
                'transaction_number' => $r->transaction_number,
                'warehouse_name' => $r->warehouse_name,
                'product_name' => ($r->sku ? "[{$r->sku}] " : '') . $r->product_name,
                'transaction_type' => strtoupper((string) $r->transaction_type),
                'quantity' => round((float) $r->quantity, 2),
                'balance_after_qty' => round((float) ($r->balance_after_qty ?? 0), 2),
                'notes' => $r->notes ?: '-',
            ])->values()->all();

        return [
            'title' => 'Kartu Stok & Mutasi Barang',
            'subtitle' => 'Kronologi pergerakan keluar/masuk barang per gudang',
            'kpis' => [
                ['label' => 'Total Baris Mutasi', 'value' => count($rows), 'format' => 'number'],
            ],
            'columns' => [
                ['key' => 'tx_date', 'label' => 'Tanggal', 'align' => 'left'],
                ['key' => 'transaction_number', 'label' => 'No. Dokumen', 'align' => 'left'],
                ['key' => 'warehouse_name', 'label' => 'Gudang', 'align' => 'left'],
                ['key' => 'product_name', 'label' => 'Barang', 'align' => 'left'],
                ['key' => 'transaction_type', 'label' => 'Jenis', 'align' => 'left'],
                ['key' => 'quantity', 'label' => 'Perubahan Qty', 'align' => 'right', 'format' => 'number'],
                ['key' => 'balance_after_qty', 'label' => 'Saldo Akhir', 'align' => 'right', 'format' => 'number'],
            ],
            'rows' => $rows,
        ];
    }

    private function inventoryTurnover(int $tenantId, string $start, string $end, ?int $warehouseId, string $search): array
    {
        $soldByVariant = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->where('s.tenant_id', $tenantId)
            ->where('s.status', 'completed')
            ->whereBetween(DB::raw('DATE(s.sale_date)'), [$start, $end])
            ->groupBy('si.product_variant_id')
            ->selectRaw('si.product_variant_id, SUM(si.quantity) as qty_sold')
            ->pluck('qty_sold', 'product_variant_id');

        $q = DB::table('inventory_balances as ib')
            ->join('product_variants as pv', 'pv.id', '=', 'ib.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('ib.tenant_id', $tenantId);

        if ($warehouseId) {
            $q->where('ib.warehouse_id', $warehouseId);
        }
        if ($search !== '') {
            $q->where(function ($sub) use ($search) {
                $sub->where('p.product_name', 'like', "%{$search}%")
                    ->orWhere('pv.sku', 'like', "%{$search}%");
            });
        }

        $avgCostByVariant = DB::table('inventory_cost_balances')
            ->where('tenant_id', $tenantId)
            ->groupBy('product_variant_id')
            ->selectRaw('product_variant_id, AVG(moving_average_cost) as avg_cost')
            ->pluck('avg_cost', 'product_variant_id');

        $rows = $q->groupBy('pv.id', 'pv.sku', 'p.product_name')
            ->selectRaw('pv.id as variant_id, pv.sku, p.product_name, SUM(ib.available_qty) as current_stock')
            ->get()
            ->map(function ($r) use ($soldByVariant, $avgCostByVariant) {
                $sold = (float) ($soldByVariant[$r->variant_id] ?? 0);
                $stock = (float) $r->current_stock;
                $cost = (float) ($avgCostByVariant[$r->variant_id] ?? 0);
                $status = $sold <= 0 && $stock > 0 ? 'Stok Mati (Dead Stock)' : ($sold >= 10 ? 'Fast Moving' : 'Normal / Slow');
                return [
                    'sku' => $r->sku ?: '-',
                    'product_name' => $r->product_name,
                    'current_stock' => round($stock, 2),
                    'qty_sold' => round($sold, 2),
                    'stock_value' => round(max(0, $stock) * $cost, 2),
                    'status_label' => $status,
                ];
            })
            ->sortByDesc('qty_sold')
            ->values()
            ->all();

        $deadCount = count(array_filter($rows, fn ($r) => $r['status_label'] === 'Stok Mati (Dead Stock)'));

        return [
            'title' => 'Perputaran Barang (Fast vs Slow / Dead Stock)',
            'subtitle' => 'Perbandingan sisa stok vs penjualan periode terpilih untuk mendeteksi stok mengendap',
            'kpis' => [
                ['label' => 'Total SKU Dianalisis', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'SKU Belum Terjual (Dead Stock)', 'value' => $deadCount, 'format' => 'number'],
                ['label' => 'Total Terjual Periode', 'value' => array_sum(array_column($rows, 'qty_sold')), 'format' => 'number'],
            ],
            'columns' => [
                ['key' => 'sku', 'label' => 'SKU', 'align' => 'left'],
                ['key' => 'product_name', 'label' => 'Produk', 'align' => 'left'],
                ['key' => 'current_stock', 'label' => 'Stok Saat Ini', 'align' => 'right', 'format' => 'number'],
                ['key' => 'qty_sold', 'label' => 'Terjual (Periode)', 'align' => 'right', 'format' => 'number'],
                ['key' => 'stock_value', 'label' => 'Modal Mengendap', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'status_label', 'label' => 'Kategori Perputaran', 'align' => 'left'],
            ],
            'rows' => $rows,
        ];
    }

    private function inventoryCritical(int $tenantId, ?int $warehouseId, string $search): array
    {
        $q = DB::table('inventory_balances as ib')
            ->join('warehouses as w', 'w.id', '=', 'ib.warehouse_id')
            ->join('product_variants as pv', 'pv.id', '=', 'ib.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('ib.tenant_id', $tenantId)
            ->whereRaw('ib.available_qty <= ib.reorder_point_qty');

        if ($warehouseId) {
            $q->where('ib.warehouse_id', $warehouseId);
        }
        if ($search !== '') {
            $q->where(function ($sub) use ($search) {
                $sub->where('p.product_name', 'like', "%{$search}%")
                    ->orWhere('pv.sku', 'like', "%{$search}%");
            });
        }

        $costByWhVar = DB::table('inventory_cost_balances')
            ->where('tenant_id', $tenantId)
            ->get(['warehouse_id', 'product_variant_id', 'moving_average_cost'])
            ->keyBy(fn ($r) => $r->warehouse_id . '_' . $r->product_variant_id);

        $rows = $q->orderBy('ib.available_qty')->get([
            'ib.warehouse_id',
            'ib.product_variant_id',
            'w.name as warehouse_name',
            'pv.sku',
            'p.product_name',
            'ib.available_qty',
            'ib.reorder_point_qty',
            'ib.max_stock_qty',
        ])->map(function ($r) use ($costByWhVar) {
            $avail = (float) $r->available_qty;
            $rop = (float) $r->reorder_point_qty;
            $target = max($rop * 2, (float) ($r->max_stock_qty ?? 0), $rop + 5);
            $shortage = max(1, ceil($target - $avail));
            $cost = (float) ($costByWhVar->get($r->warehouse_id . '_' . $r->product_variant_id)?->moving_average_cost ?? 0);
            return [
                'warehouse_name' => $r->warehouse_name,
                'sku' => $r->sku ?: '-',
                'product_name' => $r->product_name,
                'available_qty' => round($avail, 2),
                'reorder_point_qty' => round($rop, 2),
                'recommended_order' => $shortage,
                'estimated_cost' => round($shortage * $cost, 2),
            ];
        })->values()->all();

        return [
            'title' => 'Stok Kritis & Rekomendasi Belanja',
            'subtitle' => 'Barang yang menyentuh batas minimum beserta estimasi biaya restock',
            'kpis' => [
                ['label' => 'SKU Perlu Restock', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Estimasi Biaya Restock', 'value' => array_sum(array_column($rows, 'estimated_cost')), 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'warehouse_name', 'label' => 'Gudang', 'align' => 'left'],
                ['key' => 'sku', 'label' => 'SKU', 'align' => 'left'],
                ['key' => 'product_name', 'label' => 'Nama Barang', 'align' => 'left'],
                ['key' => 'available_qty', 'label' => 'Sisa Stok', 'align' => 'right', 'format' => 'number'],
                ['key' => 'reorder_point_qty', 'label' => 'Batas Minimum', 'align' => 'right', 'format' => 'number'],
                ['key' => 'recommended_order', 'label' => 'Saran Order', 'align' => 'right', 'format' => 'number'],
                ['key' => 'estimated_cost', 'label' => 'Estimasi Modal', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function inventoryOpname(int $tenantId, string $start, string $end, ?int $warehouseId, string $search): array
    {
        $q = DB::table('stock_counts as sc')
            ->join('warehouses as w', 'w.id', '=', 'sc.warehouse_id')
            ->leftJoin('stock_count_items as sci', 'sci.stock_count_id', '=', 'sc.id')
            ->where('sc.tenant_id', $tenantId)
            ->whereBetween(DB::raw('DATE(sc.scheduled_date)'), [$start, $end]);

        if ($warehouseId) {
            $q->where('sc.warehouse_id', $warehouseId);
        }
        if ($search !== '') {
            $q->where(function ($sub) use ($search) {
                $sub->where('sc.count_number', 'like', "%{$search}%")
                    ->orWhere('w.name', 'like', "%{$search}%");
            });
        }

        $rows = $q->groupBy('sc.id', 'sc.count_number', 'sc.scheduled_date', 'w.name', 'sc.status')
            ->orderByDesc('sc.id')
            ->get([
                'sc.count_number',
                'sc.scheduled_date',
                'w.name as warehouse_name',
                'sc.status',
                DB::raw('COUNT(sci.id) as item_count'),
                DB::raw('COALESCE(SUM(sci.variance_qty), 0) as total_variance_qty'),
                DB::raw('COALESCE(SUM(sci.variance_cost), 0) as total_variance_cost'),
            ])
            ->map(fn ($r) => [
                'count_number' => $r->count_number,
                'scheduled_date' => $r->scheduled_date,
                'warehouse_name' => $r->warehouse_name,
                'status' => strtoupper((string) $r->status),
                'item_count' => (int) $r->item_count,
                'total_variance_qty' => round((float) $r->total_variance_qty, 2),
                'total_variance_cost' => round((float) $r->total_variance_cost, 2),
            ])->values()->all();

        return [
            'title' => 'Rekap Selisih Stok Opname',
            'subtitle' => 'Ringkasan hasil hitung fisik gudang beserta selisih unit dan rupiah',
            'kpis' => [
                ['label' => 'Total Sesi Opname', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Selisih Nilai (Rp)', 'value' => array_sum(array_column($rows, 'total_variance_cost')), 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'count_number', 'label' => 'No. Opname', 'align' => 'left'],
                ['key' => 'scheduled_date', 'label' => 'Tanggal', 'align' => 'left'],
                ['key' => 'warehouse_name', 'label' => 'Gudang', 'align' => 'left'],
                ['key' => 'status', 'label' => 'Status', 'align' => 'left'],
                ['key' => 'item_count', 'label' => 'Jumlah SKU', 'align' => 'right', 'format' => 'number'],
                ['key' => 'total_variance_qty', 'label' => 'Selisih Qty', 'align' => 'right', 'format' => 'number'],
                ['key' => 'total_variance_cost', 'label' => 'Selisih Nilai (Rp)', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function procurementOrders(int $tenantId, string $start, string $end, ?int $branchId, string $search): array
    {
        $q = DB::table('purchase_orders as po')
            ->leftJoin('suppliers as s', 's.id', '=', 'po.supplier_id')
            ->leftJoin('branches as b', 'b.id', '=', 'po.branch_id')
            ->where('po.tenant_id', $tenantId)
            ->whereBetween(DB::raw('DATE(po.po_date)'), [$start, $end]);

        if ($branchId) {
            $q->where('po.branch_id', $branchId);
        }
        if ($search !== '') {
            $q->where(function ($sub) use ($search) {
                $sub->where('po.po_number', 'like', "%{$search}%")
                    ->orWhere('s.name', 'like', "%{$search}%");
            });
        }

        $rows = $q->orderByDesc('po.id')
            ->limit(200)
            ->get([
                'po.po_number',
                'po.po_date',
                DB::raw('COALESCE(s.name, "-") as supplier_name'),
                DB::raw('COALESCE(b.name, "-") as branch_name'),
                'po.status',
                'po.total_amount',
            ])
            ->map(fn ($r) => [
                'po_number' => $r->po_number,
                'po_date' => $r->po_date,
                'supplier_name' => $r->supplier_name,
                'branch_name' => $r->branch_name,
                'status' => strtoupper((string) $r->status),
                'total_amount' => round((float) $r->total_amount, 2),
            ])->values()->all();

        return [
            'title' => 'Rekap Purchase Order (PO)',
            'subtitle' => 'Daftar pesanan pembelian barang ke supplier',
            'kpis' => [
                ['label' => 'Total Dokumen PO', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Nilai Pembelian', 'value' => array_sum(array_column($rows, 'total_amount')), 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'po_number', 'label' => 'No. PO', 'align' => 'left'],
                ['key' => 'po_date', 'label' => 'Tanggal PO', 'align' => 'left'],
                ['key' => 'supplier_name', 'label' => 'Supplier', 'align' => 'left'],
                ['key' => 'branch_name', 'label' => 'Cabang', 'align' => 'left'],
                ['key' => 'status', 'label' => 'Status', 'align' => 'left'],
                ['key' => 'total_amount', 'label' => 'Total Nilai', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function procurementBySupplier(int $tenantId, string $start, string $end, ?int $branchId, string $search): array
    {
        $poQ = DB::table('purchase_orders as po')
            ->join('suppliers as s', 's.id', '=', 'po.supplier_id')
            ->where('po.tenant_id', $tenantId)
            ->whereBetween(DB::raw('DATE(po.po_date)'), [$start, $end]);
        if ($branchId) {
            $poQ->where('po.branch_id', $branchId);
        }
        if ($search !== '') {
            $poQ->where('s.name', 'like', "%{$search}%");
        }

        $payablesBySup = DB::table('payables')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['unpaid', 'partially_paid'])
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, SUM(remaining_amount) as remaining')
            ->pluck('remaining', 'supplier_id');

        $rows = $poQ->groupBy('s.id', 's.name', 's.phone')
            ->selectRaw('s.id as supplier_id, s.name as supplier_name, COALESCE(s.phone, "-") as phone, COUNT(po.id) as po_count, SUM(po.total_amount) as total_purchase')
            ->orderByDesc('total_purchase')
            ->get()
            ->map(fn ($r) => [
                'supplier_name' => $r->supplier_name,
                'phone' => $r->phone,
                'po_count' => (int) $r->po_count,
                'total_purchase' => round((float) $r->total_purchase, 2),
                'remaining_ap' => round((float) ($payablesBySup[$r->supplier_id] ?? 0), 2),
            ])->values()->all();

        return [
            'title' => 'Rekap Pembelian & Utang per Supplier',
            'subtitle' => 'Total belanja dan sisa kewajiban utang usaha per pemasok',
            'kpis' => [
                ['label' => 'Total Supplier Aktif', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Pembelian', 'value' => array_sum(array_column($rows, 'total_purchase')), 'format' => 'currency'],
                ['label' => 'Total Sisa Utang', 'value' => array_sum(array_column($rows, 'remaining_ap')), 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'supplier_name', 'label' => 'Supplier', 'align' => 'left'],
                ['key' => 'phone', 'label' => 'Telepon', 'align' => 'left'],
                ['key' => 'po_count', 'label' => 'Jumlah PO', 'align' => 'right', 'format' => 'number'],
                ['key' => 'total_purchase', 'label' => 'Total Pembelian', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'remaining_ap', 'label' => 'Sisa Utang (AP)', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function financePnl(int $tenantId, string $start, string $end, ?int $branchId): array
    {
        $salesQ = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->whereBetween(DB::raw('DATE(sale_date)'), [$start, $end]);
        if ($branchId) {
            $salesQ->where('branch_id', $branchId);
        }

        $grossSales = (float) (clone $salesQ)->sum('subtotal');
        $discounts = (float) (clone $salesQ)->sum('discount_amount');
        $netSales = max(0.0, $grossSales - $discounts);

        $saleIds = (clone $salesQ)->pluck('id')->all();
        $cogs = empty($saleIds) ? 0.0 : (float) DB::table('sale_items')
            ->where('tenant_id', $tenantId)
            ->whereIn('sale_id', $saleIds)
            ->sum(DB::raw('quantity * unit_cost'));
        $grossProfit = $netSales - $cogs;

        $expQ = DB::table('expenses')
            ->where('tenant_id', $tenantId)
            ->whereBetween(DB::raw('DATE(expense_date)'), [$start, $end]);
        if ($branchId) {
            $expQ->where('branch_id', $branchId);
        }
        $opex = (float) $expQ->sum('total_amount');
        $netProfit = $grossProfit - $opex;

        $rows = [
            ['section' => 'Pendapatan', 'item' => 'Penjualan Kotor (Gross Sales)', 'amount' => round($grossSales, 2)],
            ['section' => 'Pendapatan', 'item' => 'Potongan Diskon Penjualan (-)', 'amount' => round(-$discounts, 2)],
            ['section' => 'Pendapatan', 'item' => 'Penjualan Bersih (Net Sales)', 'amount' => round($netSales, 2)],
            ['section' => 'Harga Pokok', 'item' => 'Harga Pokok Penjualan (HPP FIFO) (-)', 'amount' => round(-$cogs, 2)],
            ['section' => 'Laba Kotor', 'item' => 'Laba Kotor Usaha', 'amount' => round($grossProfit, 2)],
            ['section' => 'Beban Usaha', 'item' => 'Total Biaya Operasional (Expenses) (-)', 'amount' => round(-$opex, 2)],
            ['section' => 'Laba Bersih', 'item' => 'Laba / Rugi Bersih Operasional', 'amount' => round($netProfit, 2)],
        ];

        return [
            'title' => 'Ringkasan Laba Rugi Toko (SAK EMKM)',
            'subtitle' => 'Ikhtisar pendapatan bersih, HPP FIFO, biaya operasional, dan laba bersih',
            'kpis' => [
                ['label' => 'Penjualan Bersih', 'value' => round($netSales, 2), 'format' => 'currency'],
                ['label' => 'Laba Kotor', 'value' => round($grossProfit, 2), 'format' => 'currency'],
                ['label' => 'Beban Operasional', 'value' => round($opex, 2), 'format' => 'currency'],
                ['label' => 'Laba Bersih', 'value' => round($netProfit, 2), 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'section', 'label' => 'Kelompok', 'align' => 'left'],
                ['key' => 'item', 'label' => 'Komponen Laba Rugi', 'align' => 'left'],
                ['key' => 'amount', 'label' => 'Nominal (Rp)', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function financeCashflow(int $tenantId, string $start, string $end, ?int $branchId, string $search): array
    {
        $expQ = DB::table('expenses')
            ->where('tenant_id', $tenantId)
            ->whereBetween(DB::raw('DATE(expense_date)'), [$start, $end]);
        if ($branchId) {
            $expQ->where('branch_id', $branchId);
        }
        if ($search !== '') {
            $expQ->where(function ($sub) use ($search) {
                $sub->where('expense_number', 'like', "%{$search}%")
                    ->orWhere('payee_name', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        $expenseRows = $expQ->orderByDesc('expense_date')
            ->limit(150)
            ->get()
            ->map(fn ($e) => [
                'tx_date' => $e->expense_date,
                'ref_number' => $e->expense_number,
                'tx_type' => 'Kas Keluar (Beban)',
                'description' => ($e->payee_name ? "{$e->payee_name} — " : '') . ($e->notes ?: 'Pengeluaran operasional'),
                'amount' => round(-(float) $e->total_amount, 2),
            ])->values()->all();

        $salesQ = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->whereBetween(DB::raw('DATE(sale_date)'), [$start, $end]);
        if ($branchId) {
            $salesQ->where('branch_id', $branchId);
        }
        if ($search !== '') {
            $salesQ->where('invoice_number', 'like', "%{$search}%");
        }

        $incomeRows = $salesQ->orderByDesc('id')
            ->limit(150)
            ->get()
            ->map(fn ($s) => [
                'tx_date' => Carbon::parse($s->sale_date)->toDateString(),
                'ref_number' => $s->invoice_number,
                'tx_type' => 'Kas Masuk (Penjualan)',
                'description' => 'Pelunasan penjualan kasir',
                'amount' => round((float) $s->paid_amount, 2),
            ])->values()->all();

        $rows = array_merge($incomeRows, $expenseRows);
        usort($rows, fn ($a, $b) => strcmp($b['tx_date'], $a['tx_date']));

        $totalIn = array_sum(array_column($incomeRows, 'amount'));
        $totalOut = abs(array_sum(array_column($expenseRows, 'amount')));

        return [
            'title' => 'Laporan Arus Kas Masuk & Keluar',
            'subtitle' => 'Penerimaan penjualan dan pengeluaran operasional toko',
            'kpis' => [
                ['label' => 'Total Kas Masuk', 'value' => round($totalIn, 2), 'format' => 'currency'],
                ['label' => 'Total Kas Keluar', 'value' => round($totalOut, 2), 'format' => 'currency'],
                ['label' => 'Arus Kas Bersih', 'value' => round($totalIn - $totalOut, 2), 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'tx_date', 'label' => 'Tanggal', 'align' => 'left'],
                ['key' => 'ref_number', 'label' => 'No. Referensi', 'align' => 'left'],
                ['key' => 'tx_type', 'label' => 'Arus Kas', 'align' => 'left'],
                ['key' => 'description', 'label' => 'Keterangan', 'align' => 'left'],
                ['key' => 'amount', 'label' => 'Nominal (Rp)', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function financeArAp(int $tenantId, ?int $branchId, string $search): array
    {
        $arQ = DB::table('receivables as r')
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')
            ->where('r.tenant_id', $tenantId)
            ->whereIn('r.status', ['unpaid', 'partially_paid']);
        if ($branchId) {
            $arQ->where('r.branch_id', $branchId);
        }
        if ($search !== '') {
            $arQ->where(function ($sub) use ($search) {
                $sub->where('r.receivable_number', 'like', "%{$search}%")
                    ->orWhere('c.name', 'like', "%{$search}%");
            });
        }

        $arRows = $arQ->get()->map(fn ($r) => [
            'kind' => 'Piutang (AR)',
            'party' => $r->name ?? 'Pelanggan',
            'ref_number' => $r->receivable_number,
            'due_date' => $r->due_date ?: '-',
            'remaining_amount' => round((float) $r->remaining_amount, 2),
            'status' => strtoupper((string) $r->status),
        ])->values()->all();

        $apQ = DB::table('payables as p')
            ->leftJoin('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->where('p.tenant_id', $tenantId)
            ->whereIn('p.status', ['unpaid', 'partially_paid']);
        if ($branchId) {
            $apQ->where('p.branch_id', $branchId);
        }
        if ($search !== '') {
            $apQ->where(function ($sub) use ($search) {
                $sub->where('p.payable_number', 'like', "%{$search}%")
                    ->orWhere('s.name', 'like', "%{$search}%");
            });
        }

        $apRows = $apQ->get()->map(fn ($p) => [
            'kind' => 'Utang (AP)',
            'party' => $p->name ?? 'Supplier',
            'ref_number' => $p->payable_number,
            'due_date' => $p->due_date ?: '-',
            'remaining_amount' => round((float) $p->remaining_amount, 2),
            'status' => strtoupper((string) $p->status),
        ])->values()->all();

        $rows = array_merge($arRows, $apRows);
        $totalAr = array_sum(array_column($arRows, 'remaining_amount'));
        $totalAp = array_sum(array_column($apRows, 'remaining_amount'));

        return [
            'title' => 'Piutang Pelanggan & Utang Supplier',
            'subtitle' => 'Daftar tagihan belum lunas yang harus ditagih atau dibayar',
            'kpis' => [
                ['label' => 'Total Piutang (AR)', 'value' => round($totalAr, 2), 'format' => 'currency'],
                ['label' => 'Total Utang (AP)', 'value' => round($totalAp, 2), 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'kind', 'label' => 'Jenis', 'align' => 'left'],
                ['key' => 'party', 'label' => 'Pelanggan / Supplier', 'align' => 'left'],
                ['key' => 'ref_number', 'label' => 'No. Dokumen', 'align' => 'left'],
                ['key' => 'due_date', 'label' => 'Jatuh Tempo', 'align' => 'left'],
                ['key' => 'status', 'label' => 'Status', 'align' => 'left'],
                ['key' => 'remaining_amount', 'label' => 'Sisa Tagihan', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }

    private function financeTax(int $tenantId, string $start, string $end, ?int $branchId, string $search): array
    {
        $q = DB::table('sales as s')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->where('s.tenant_id', $tenantId)
            ->where('s.status', 'completed')
            ->where('s.tax_amount', '>', 0)
            ->whereBetween(DB::raw('DATE(s.sale_date)'), [$start, $end]);

        if ($branchId) {
            $q->where('s.branch_id', $branchId);
        }
        if ($search !== '') {
            $q->where(function ($sub) use ($search) {
                $sub->where('s.invoice_number', 'like', "%{$search}%")
                    ->orWhere('c.name', 'like', "%{$search}%");
            });
        }

        $rows = $q->orderByDesc('s.id')
            ->limit(250)
            ->get([
                DB::raw('DATE(s.sale_date) as sale_day'),
                's.invoice_number',
                DB::raw('COALESCE(c.name, "Pelanggan Umum") as customer_name'),
                DB::raw('GREATEST(0, s.subtotal - s.discount_amount) as dpp'),
                's.tax_amount',
            ])
            ->map(fn ($r) => [
                'sale_day' => $r->sale_day,
                'invoice_number' => $r->invoice_number,
                'customer_name' => $r->customer_name,
                'dpp' => round((float) $r->dpp, 2),
                'tax_amount' => round((float) $r->tax_amount, 2),
            ])->values()->all();

        return [
            'title' => 'Rekap Pajak Penjualan (PPN)',
            'subtitle' => 'Dasar Pengenaan Pajak (DPP) dan nilai PPN yang dipungut pada transaksi',
            'kpis' => [
                ['label' => 'Transaksi Kena Pajak', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total DPP', 'value' => array_sum(array_column($rows, 'dpp')), 'format' => 'currency'],
                ['label' => 'Total PPN Terpungut', 'value' => array_sum(array_column($rows, 'tax_amount')), 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'sale_day', 'label' => 'Tanggal', 'align' => 'left'],
                ['key' => 'invoice_number', 'label' => 'No. Nota', 'align' => 'left'],
                ['key' => 'customer_name', 'label' => 'Pelanggan', 'align' => 'left'],
                ['key' => 'dpp', 'label' => 'DPP (Net)', 'align' => 'right', 'format' => 'currency'],
                ['key' => 'tax_amount', 'label' => 'PPN', 'align' => 'right', 'format' => 'currency'],
            ],
            'rows' => $rows,
        ];
    }
}
