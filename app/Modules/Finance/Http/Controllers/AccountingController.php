<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Finance\Application\Services\FinancialReportService;
use App\Modules\Finance\Application\Services\GeneralLedgerService;
use App\Modules\Finance\Application\Services\StandardCoaService;
use App\Modules\Finance\Domain\Models\ChartOfAccount;
use App\Modules\Finance\Domain\Models\JournalEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccountingController extends Controller
{
    public function __construct(
        protected StandardCoaService $coaService,
        protected GeneralLedgerService $glService,
        protected FinancialReportService $reportService
    ) {}

    /**
     * Dapatkan Daftar Bagan Akun (Chart of Accounts)
     */
    public function getCoa(Request $request): JsonResponse
    {
        $user = $request->user();
        $accounts = ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $user->tenant_id)
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get();

        return ApiResponse::success($accounts, 'Daftar bagan akun (Chart of Accounts).');
    }

    /**
     * Inisialisasi Standar SAK EMKM COA & Pemetaan Akun
     */
    public function setupStandardCoa(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchId = (int) ($request->input('branch_id') ?: $user->branch_id);

        $result = $this->coaService->setupStandardAccounts(
            tenantId: $user->tenant_id,
            branchId: $branchId
        );

        return ApiResponse::success($result, 'Bagan akun standar SAK EMKM berhasil dikonfigurasi.', 201);
    }

    /**
     * Posting Jurnal Manual / Penyesuaian
     */
    public function postManualJournal(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'branch_id' => 'sometimes|nullable|integer',
            'entry_type' => 'sometimes|in:manual,adjusting',
            'reference_number' => 'sometimes|nullable|string',
            'description' => 'required|string|max:255',
            'entry_date' => 'sometimes|date',
            'lines' => 'required|array|min:2',
            'lines.*.account_id' => 'required|integer',
            'lines.*.debit' => 'sometimes|numeric|min:0',
            'lines.*.credit' => 'sometimes|numeric|min:0',
            'lines.*.description' => 'sometimes|nullable|string',
        ]);

        $entry = $this->glService->postJournal(
            tenantId: $user->tenant_id,
            lines: $validated['lines'],
            entryType: $validated['entry_type'] ?? 'manual',
            sourceType: 'manual',
            sourceId: null,
            referenceNumber: $validated['reference_number'] ?? null,
            description: $validated['description'],
            branchId: $validated['branch_id'] ?? $user->branch_id,
            userId: $user->id,
            entryDate: $validated['entry_date'] ?? null
        );

        return ApiResponse::success($entry, 'Jurnal berhasil dibukukan.', 201);
    }

    /**
     * Riwayat Jurnal Umum
     */
    public function getJournalEntries(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = JournalEntry::withoutGlobalScopes()
            ->with(['lines.account'])
            ->where('tenant_id', $user->tenant_id)
            ->latest('entry_date');

        if ($request->has('branch_id')) {
            $query->where('branch_id', $request->query('branch_id'));
        }

        $entries = $query->paginate(20);

        return ApiResponse::success($entries, 'Riwayat jurnal umum.');
    }

    /**
     * Laporan Laba Rugi
     */
    public function getProfitAndLoss(Request $request): JsonResponse
    {
        $user = $request->user();
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $branchId = $request->query('branch_id') ? (int) $request->query('branch_id') : null;

        $pl = $this->reportService->getProfitAndLoss(
            tenantId: $user->tenant_id,
            startDate: $startDate,
            endDate: $endDate,
            branchId: $branchId
        );

        return ApiResponse::success($pl, 'Laporan Laba Rugi (Profit & Loss).');
    }

    /**
     * Laporan Neraca Keuangan
     */
    public function getBalanceSheet(Request $request): JsonResponse
    {
        $user = $request->user();
        $asOfDate = $request->query('as_of_date');
        $branchId = $request->query('branch_id') ? (int) $request->query('branch_id') : null;

        $bs = $this->reportService->getBalanceSheet(
            tenantId: $user->tenant_id,
            asOfDate: $asOfDate,
            branchId: $branchId
        );

        return ApiResponse::success($bs, 'Laporan Neraca (Balance Sheet).');
    }

    /**
     * Neraca Saldo (Trial Balance)
     */
    public function getTrialBalance(Request $request): JsonResponse
    {
        $user = $request->user();
        $asOfDate = $request->query('as_of_date');
        $branchId = $request->query('branch_id') ? (int) $request->query('branch_id') : null;

        $tb = $this->reportService->getTrialBalance(
            tenantId: $user->tenant_id,
            asOfDate: $asOfDate,
            branchId: $branchId
        );

        return ApiResponse::success($tb, 'Laporan Neraca Saldo (Trial Balance).');
    }

    /**
     * Rekap Pajak & Pembulatan / Donasi dari Transaksi Penjualan
     */
    public function getTaxAndRoundingSummary(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($request->header('X-Tenant-ID') ?? $user?->tenant_id ?? 1);
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $query = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->whereNull('deleted_at');

        if ($startDate) {
            $query->whereDate('sale_date', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('sale_date', '<=', $endDate);
        }

        $agg = $query->selectRaw('
            COUNT(*) as total_transactions,
            COALESCE(SUM(grand_total), 0) as total_gross_sales,
            COALESCE(SUM(tax_amount), 0) as total_tax_collected,
            COALESCE(SUM(rounding_amount), 0) as total_rounding_collected,
            SUM(CASE WHEN rounding_amount != 0 THEN 1 ELSE 0 END) as rounding_transactions_count
        ')->first();

        $taxRow = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'store_tax_settings')
            ->first();
        $taxMeta = ($taxRow && !empty($taxRow->setting_value))
            ? json_decode((string) $taxRow->setting_value, true)
            : [];

        return ApiResponse::success([
            'tax_name' => $taxMeta['tax_name'] ?? 'PPN',
            'rounding_label' => $taxMeta['rounding_label'] ?? 'Pembulatan Kasir',
            'total_transactions' => (int) ($agg->total_transactions ?? 0),
            'total_gross_sales' => (float) ($agg->total_gross_sales ?? 0),
            'total_tax_collected' => (float) ($agg->total_tax_collected ?? 0),
            'total_rounding_collected' => (float) ($agg->total_rounding_collected ?? 0),
            'rounding_transactions_count' => (int) ($agg->rounding_transactions_count ?? 0),
        ], 'Rekap pajak dan pembulatan/donasi berhasil diambil.');
    }
}
