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
     * Dapatkan Daftar Bagan Akun (Chart of Accounts) — bersifat tenant-wide
     */
    public function getCoa(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $accounts = ChartOfAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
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
        $tenantId = $this->resolveTenantId($request);
        $rawBranch = $request->input('branch_id') ?? $request->header('X-Branch-ID') ?? $user?->branch_id;
        $branchId = $this->resolveValidatedBranchId($request, $tenantId, $rawBranch);

        $result = $this->coaService->setupStandardAccounts(
            tenantId: $tenantId,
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
        $tenantId = $this->resolveTenantId($request);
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

        $rawBranch = $validated['branch_id'] ?? $request->header('X-Branch-ID') ?? $user?->branch_id;
        $branchId = $this->resolveValidatedBranchId($request, $tenantId, $rawBranch);
        $allowedBranchIds = $user?->accessibleBranchIds($tenantId);
        if ($branchId === null && $allowedBranchIds !== null) {
            if (count($allowedBranchIds) === 1) {
                $branchId = $allowedBranchIds[0];
            } else {
                abort(403, 'Cabang transaksi jurnal wajib ditentukan sesuai hak akses Anda.');
            }
        }

        $entry = $this->glService->postJournal(
            tenantId: $tenantId,
            lines: $validated['lines'],
            entryType: $validated['entry_type'] ?? 'manual',
            sourceType: 'manual',
            sourceId: null,
            referenceNumber: $validated['reference_number'] ?? null,
            description: $validated['description'],
            branchId: $branchId,
            userId: $user?->id,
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
        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveValidatedBranchId($request, $tenantId, $request->query('branch_id'));
        $allowedBranchIds = $user?->accessibleBranchIds($tenantId);

        $query = JournalEntry::withoutGlobalScopes()
            ->with(['lines.account'])
            ->where('tenant_id', $tenantId)
            ->latest('entry_date');

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        } elseif ($allowedBranchIds !== null) {
            if (empty($allowedBranchIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('branch_id', $allowedBranchIds);
            }
        }

        $entries = $query->paginate(20);

        return ApiResponse::success($entries, 'Riwayat jurnal umum.');
    }

    /**
     * Laporan Laba Rugi
     */
    public function getProfitAndLoss(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $branchId = $this->resolveValidatedBranchId($request, $tenantId, $request->query('branch_id'));

        $pl = $this->reportService->getProfitAndLoss(
            tenantId: $tenantId,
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
        $tenantId = $this->resolveTenantId($request);
        $asOfDate = $request->query('as_of_date');
        $branchId = $this->resolveValidatedBranchId($request, $tenantId, $request->query('branch_id'));

        $bs = $this->reportService->getBalanceSheet(
            tenantId: $tenantId,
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
        $tenantId = $this->resolveTenantId($request);
        $asOfDate = $request->query('as_of_date');
        $branchId = $this->resolveValidatedBranchId($request, $tenantId, $request->query('branch_id'));

        $tb = $this->reportService->getTrialBalance(
            tenantId: $tenantId,
            asOfDate: $asOfDate,
            branchId: $branchId
        );

        return ApiResponse::success($tb, 'Laporan Neraca Saldo (Trial Balance).');
    }

    private function resolveTenantId(Request $request): int
    {
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(403, 'Tenant aktif tidak teridentifikasi atau akses ditolak.');
        }

        return $tenantId;
    }

    private function resolveValidatedBranchId(Request $request, int $tenantId, mixed $rawBranch): ?int
    {
        $user = $request->user();
        if ($rawBranch === null || $rawBranch === '' || $rawBranch === 'all') {
            $allowed = $user ? $user->accessibleBranchIds($tenantId) : null;
            if ($allowed !== null) {
                if (count($allowed) === 1) {
                    return (int) $allowed[0];
                }
                abort(403, 'Akun Anda tidak memiliki akses ke laporan gabungan seluruh cabang.');
            }
            return null;
        }
        $branchId = (int) $rawBranch;
        if ($branchId <= 0) {
            return null;
        }
        if ($user && !$user->canAccessBranch($branchId, $tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke laporan cabang ini.');
        }
        return $branchId;
    }

    /**
     * Rekap Pajak & Pembulatan / Donasi dari Transaksi Penjualan
     */
    public function getTaxAndRoundingSummary(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveValidatedBranchId($request, $tenantId, $request->query('branch_id'));
        $allowedBranchIds = $user?->accessibleBranchIds($tenantId);
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $query = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->whereNull('deleted_at');

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        } elseif ($allowedBranchIds !== null) {
            if (empty($allowedBranchIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('branch_id', $allowedBranchIds);
            }
        }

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

    /**
     * Tutup Periode Akuntansi & Opsional Jurnal Penutup Tahun Buku (BF-FIN-001)
     * POST /api/v2/finance/periods/close
     */
    public function closePeriod(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period_name' => ['required', 'string', 'max:100'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'post_closing_journal' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            return ApiResponse::error('Tenant Tidak Valid', 'Tenant tidak teridentifikasi.', 400, 'ERR_TENANT_REQUIRED');
        }

        try {
            $result = $this->glService->closeAccountingPeriod(
                tenantId: $tenantId,
                periodName: (string) $validated['period_name'],
                startDate: (string) $validated['start_date'],
                endDate: (string) $validated['end_date'],
                userId: $user?->id,
                postClosingJournal: (bool) ($validated['post_closing_journal'] ?? false)
            );
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return ApiResponse::error('Gagal Menutup Periode', $e->getMessage(), 422, 'ERR_PERIOD_CLOSE_FAILED');
        }

        return ApiResponse::success($result, 'Periode akuntansi berhasil ditutup.');
    }
}
