<?php

namespace App\Modules\Finance\Application\Services;

use App\Modules\Finance\Domain\Models\ChartOfAccount;
use App\Modules\Finance\Domain\Models\JournalEntryLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class FinancialReportService
{
    /**
     * Laporan Laba Rugi (Profit & Loss / Income Statement)
     */
    public function getProfitAndLoss(
        int $tenantId,
        ?string $startDate = null,
        ?string $endDate = null,
        ?int $branchId = null
    ): array {
        $start = $startDate ? Carbon::parse($startDate)->startOfDay() : Carbon::now()->startOfMonth();
        $end = $endDate ? Carbon::parse($endDate)->endOfDay() : Carbon::now()->endOfDay();

        // 1. Ambil akun Pendapatan (Revenue)
        $revenueAccounts = ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('type', 'revenue')
            ->where('is_active', true)
            ->get();

        $revenues = [];
        $totalRevenue = 0.0;

        foreach ($revenueAccounts as $acc) {
            $query = JournalEntryLine::withoutGlobalScopes()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->where('journal_entry_lines.tenant_id', $tenantId)
                ->where('journal_entry_lines.account_id', $acc->id)
                ->where('journal_entries.status', 'posted')
                ->whereBetween('journal_entries.entry_date', [$start->toDateString(), $end->toDateString()]);

            if ($branchId) {
                $query->where('journal_entry_lines.branch_id', $branchId);
            }

            $credit = (float) $query->sum('journal_entry_lines.credit');
            $debit = (float) $query->sum('journal_entry_lines.debit');
            $balance = $credit - $debit;

            if ($balance != 0 || $credit > 0 || $debit > 0) {
                $revenues[] = [
                    'account_code' => $acc->account_code,
                    'account_name' => $acc->account_name,
                    'amount' => round($balance, 2),
                ];
                $totalRevenue += $balance;
            }
        }

        // 2. Ambil akun Beban (Expenses & HPP)
        // Identifikasi akun HPP berdasarkan pemetaan COA aktual ('inventory_cogs') atau sub-kelompok 5-1xxx,
        // sedangkan 5-2xxx (mis. 5-2900 Selisih Penyesuaian Persediaan) dan 6-xxxx masuk ke Beban Operasional.
        $mappedAccounts = DB::table('account_mappings')
            ->where('tenant_id', $tenantId)
            ->pluck('account_id', 'event_type')
            ->toArray();

        $cogsAccountIds = [];
        if (!empty($mappedAccounts['inventory_cogs'])) {
            $cogsAccountIds[] = (int) $mappedAccounts['inventory_cogs'];
        }

        $nonCogsMappedIds = [];
        foreach (['inventory_adjustment', 'operational_expense'] as $nonCogsEvent) {
            if (!empty($mappedAccounts[$nonCogsEvent])) {
                $nonCogsMappedIds[] = (int) $mappedAccounts[$nonCogsEvent];
            }
        }

        $expenseAccounts = ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('type', ['expense', 'cogs'])
            ->where('is_active', true)
            ->get();

        $cogsItems = [];
        $operatingExpenses = [];
        $totalCogs = 0.0;
        $totalOpex = 0.0;

        foreach ($expenseAccounts as $acc) {
            $query = JournalEntryLine::withoutGlobalScopes()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->where('journal_entry_lines.tenant_id', $tenantId)
                ->where('journal_entry_lines.account_id', $acc->id)
                ->where('journal_entries.status', 'posted')
                ->whereBetween('journal_entries.entry_date', [$start->toDateString(), $end->toDateString()]);

            if ($branchId) {
                $query->where('journal_entry_lines.branch_id', $branchId);
            }

            $debit = (float) $query->sum('journal_entry_lines.debit');
            $credit = (float) $query->sum('journal_entry_lines.credit');
            $balance = $debit - $credit;

            $item = [
                'account_code' => $acc->account_code,
                'account_name' => $acc->account_name,
                'amount' => round($balance, 2),
            ];

            $accId = (int) $acc->id;
            $isMappedCogs = in_array($accId, $cogsAccountIds, true);
            $isNonCogsMapped = in_array($accId, $nonCogsMappedIds, true);
            $isCogsByStructure = !$isNonCogsMapped
                && ($acc->type === 'cogs' || str_starts_with((string) $acc->account_code, '5-1'));

            if ($isMappedCogs || $isCogsByStructure) {
                $cogsItems[] = $item;
                $totalCogs += $balance;
            } else {
                $operatingExpenses[] = $item;
                $totalOpex += $balance;
            }
        }

        $grossProfit = $totalRevenue - $totalCogs;
        $netProfit = $grossProfit - $totalOpex;

        return [
            'period' => [
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ],
            'branch_id' => $branchId,
            'revenues' => [
                'items' => $revenues,
                'total' => round($totalRevenue, 2),
            ],
            'cost_of_goods_sold' => [
                'items' => $cogsItems,
                'total' => round($totalCogs, 2),
            ],
            'gross_profit' => round($grossProfit, 2),
            'operating_expenses' => [
                'items' => $operatingExpenses,
                'total' => round($totalOpex, 2),
            ],
            'net_profit' => round($netProfit, 2),
        ];
    }

    /**
     * Laporan Neraca Keuangan (Balance Sheet)
     */
    public function getBalanceSheet(
        int $tenantId,
        ?string $asOfDate = null,
        ?int $branchId = null
    ): array {
        $asOf = $asOfDate ? Carbon::parse($asOfDate)->endOfDay() : Carbon::now()->endOfDay();

        // 1. Assets (Debit normal)
        $assetAccounts = ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('type', 'asset')
            ->where('is_active', true)
            ->get();

        $assets = [];
        $totalAssets = 0.0;
        foreach ($assetAccounts as $acc) {
            $query = JournalEntryLine::withoutGlobalScopes()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->where('journal_entry_lines.tenant_id', $tenantId)
                ->where('journal_entry_lines.account_id', $acc->id)
                ->where('journal_entries.status', 'posted')
                ->where('journal_entries.entry_date', '<=', $asOf->toDateString());

            if ($branchId) {
                $query->where('journal_entry_lines.branch_id', $branchId);
            }

            $debit = (float) $query->sum('journal_entry_lines.debit');
            $credit = (float) $query->sum('journal_entry_lines.credit');
            $balance = $debit - $credit;

            $assets[] = [
                'account_code' => $acc->account_code,
                'account_name' => $acc->account_name,
                'amount' => round($balance, 2),
            ];
            $totalAssets += $balance;
        }

        // 2. Liabilities (Credit normal)
        $liabilityAccounts = ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('type', 'liability')
            ->where('is_active', true)
            ->get();

        $liabilities = [];
        $totalLiabilities = 0.0;
        foreach ($liabilityAccounts as $acc) {
            $query = JournalEntryLine::withoutGlobalScopes()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->where('journal_entry_lines.tenant_id', $tenantId)
                ->where('journal_entry_lines.account_id', $acc->id)
                ->where('journal_entries.status', 'posted')
                ->where('journal_entries.entry_date', '<=', $asOf->toDateString());

            if ($branchId) {
                $query->where('journal_entry_lines.branch_id', $branchId);
            }

            $credit = (float) $query->sum('journal_entry_lines.credit');
            $debit = (float) $query->sum('journal_entry_lines.debit');
            $balance = $credit - $debit;

            $liabilities[] = [
                'account_code' => $acc->account_code,
                'account_name' => $acc->account_name,
                'amount' => round($balance, 2),
            ];
            $totalLiabilities += $balance;
        }

        // 3. Equity (Credit normal) + Laba Periode Berjalan
        $equityAccounts = ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('type', 'equity')
            ->where('is_active', true)
            ->get();

        $equity = [];
        $totalEquity = 0.0;
        foreach ($equityAccounts as $acc) {
            $query = JournalEntryLine::withoutGlobalScopes()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->where('journal_entry_lines.tenant_id', $tenantId)
                ->where('journal_entry_lines.account_id', $acc->id)
                ->where('journal_entries.status', 'posted')
                ->where('journal_entries.entry_date', '<=', $asOf->toDateString());

            if ($branchId) {
                $query->where('journal_entry_lines.branch_id', $branchId);
            }

            $credit = (float) $query->sum('journal_entry_lines.credit');
            $debit = (float) $query->sum('journal_entry_lines.debit');
            $balance = $credit - $debit;

            $equity[] = [
                'account_code' => $acc->account_code,
                'account_name' => $acc->account_name,
                'amount' => round($balance, 2),
            ];
            $totalEquity += $balance;
        }

        // Hitung Akumulasi Laba/Rugi Tahun-Tahun Sebelumnya yang belum ditutup ke Laba Ditahan (BF-FIN-001)
        // Menjamin Neraca tetap seimbang (Assets = Liabilities + Equity) lintas tahun buku.
        $yearStartStr = $asOf->copy()->startOfYear()->toDateString();
        $priorRevExpQuery = JournalEntryLine::withoutGlobalScopes()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('chart_of_accounts', 'journal_entry_lines.account_id', '=', 'chart_of_accounts.id')
            ->where('journal_entry_lines.tenant_id', $tenantId)
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.entry_date', '<', $yearStartStr)
            ->whereIn('chart_of_accounts.type', ['revenue', 'expense']);

        if ($branchId) {
            $priorRevExpQuery->where('journal_entry_lines.branch_id', $branchId);
        }

        $priorCredit = (float) (clone $priorRevExpQuery)->sum('journal_entry_lines.credit');
        $priorDebit = (float) (clone $priorRevExpQuery)->sum('journal_entry_lines.debit');
        $priorYearsEarnings = round($priorCredit - $priorDebit, 2);

        if (abs($priorYearsEarnings) >= 0.01) {
            $equity[] = [
                'account_code' => '3-PRIOR-PROFIT',
                'account_name' => 'Akumulasi Laba Tahun Lalu (Belum Ditutup)',
                'amount' => $priorYearsEarnings,
            ];
            $totalEquity += $priorYearsEarnings;
        }

        // Hitung Laba/Rugi Bersih berjalan yang otomatis menambah ekuitas
        $pl = $this->getProfitAndLoss(
            tenantId: $tenantId,
            startDate: $yearStartStr,
            endDate: $asOf->toDateString(),
            branchId: $branchId
        );
        $currentEarnings = $pl['net_profit'];

        $equity[] = [
            'account_code' => '3-PROFIT',
            'account_name' => 'Laba Periode Berjalan',
            'amount' => round($currentEarnings, 2),
        ];
        $totalEquity += $currentEarnings;

        $totalLiabilitiesAndEquity = $totalLiabilities + $totalEquity;
        $balanceDifference = round($totalAssets - $totalLiabilitiesAndEquity, 2);

        return [
            'as_of_date' => $asOf->toDateString(),
            'branch_id' => $branchId,
            'assets' => [
                'items' => $assets,
                'total' => round($totalAssets, 2),
            ],
            'liabilities' => [
                'items' => $liabilities,
                'total' => round($totalLiabilities, 2),
            ],
            'equity' => [
                'items' => $equity,
                'total' => round($totalEquity, 2),
            ],
            'total_liabilities_and_equity' => round($totalLiabilitiesAndEquity, 2),
            'is_balanced' => abs($balanceDifference) < 0.05,
            'difference' => $balanceDifference,
        ];
    }

    /**
     * Neraca Saldo (Trial Balance)
     */
    public function getTrialBalance(
        int $tenantId,
        ?string $asOfDate = null,
        ?int $branchId = null
    ): array {
        $asOf = $asOfDate ? Carbon::parse($asOfDate)->endOfDay() : Carbon::now()->endOfDay();

        $accounts = ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get();

        $rows = [];
        $grandDebit = 0.0;
        $grandCredit = 0.0;

        foreach ($accounts as $acc) {
            $query = JournalEntryLine::withoutGlobalScopes()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->where('journal_entry_lines.tenant_id', $tenantId)
                ->where('journal_entry_lines.account_id', $acc->id)
                ->where('journal_entries.status', 'posted')
                ->where('journal_entries.entry_date', '<=', $asOf->toDateString());

            if ($branchId) {
                $query->where('journal_entry_lines.branch_id', $branchId);
            }

            $debit = (float) $query->sum('journal_entry_lines.debit');
            $credit = (float) $query->sum('journal_entry_lines.credit');

            $grandDebit += $debit;
            $grandCredit += $credit;

            $rows[] = [
                'account_id' => $acc->id,
                'account_code' => $acc->account_code,
                'account_name' => $acc->account_name,
                'type' => $acc->type,
                'debit' => round($debit, 2),
                'credit' => round($credit, 2),
            ];
        }

        return [
            'as_of_date' => $asOf->toDateString(),
            'branch_id' => $branchId,
            'accounts' => $rows,
            'total_debit' => round($grandDebit, 2),
            'total_credit' => round($grandCredit, 2),
            'is_balanced' => abs(round($grandDebit - $grandCredit, 2)) < 0.05,
        ];
    }
}
