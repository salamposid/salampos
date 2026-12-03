<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Reporting\Application\Services\AnalyticsAggregationService;
use App\Modules\Reporting\Application\Services\DailyExecutiveSummaryService;
use App\Modules\Reporting\Application\Services\ReportStreamingExporterService;
use App\Modules\Reporting\Domain\Models\AnalyticsDailyProduct;
use App\Modules\Reporting\Domain\Models\AnalyticsDailySales;
use App\Modules\Reporting\Domain\Models\ReportExport;
use App\Modules\Reporting\Domain\Models\ReportSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsDashboardController extends Controller
{
    public function __construct(
        protected AnalyticsAggregationService $analyticsService,
        protected ReportStreamingExporterService $exporterService,
        protected DailyExecutiveSummaryService $summaryService
    ) {}

    /**
     * Ringkasan Dashboard Eksekutif Bisnis (Executive KPI Dashboard)
     */
    public function getDashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        $date = $request->query('date');
        $period = (string) $request->query('period', 'today');
        $rawBranchId = $request->query('branch_id');
        $branchId = ($rawBranchId && $rawBranchId !== 'all') ? (int) $rawBranchId : null;

        $dashboard = $this->analyticsService->getExecutiveDashboard(
            tenantId: $user->tenant_id,
            branchId: $branchId,
            targetDate: $date,
            period: $period
        );

        return ApiResponse::success($dashboard, 'Data ringkasan eksekutif dashboard berhasil dimuat.');
    }

    /**
     * Laporan Agregat Penjualan Harian
     */
    public function getDailySales(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = AnalyticsDailySales::withoutGlobalScopes()
            ->where('tenant_id', $user->tenant_id)
            ->latest('date');

        if ($request->has('branch_id')) {
            $query->where('branch_id', $request->query('branch_id'));
        }

        return ApiResponse::success($query->paginate(30), 'Data analitik penjualan harian.');
    }

    /**
     * Laporan Agregat Kinerja Produk
     */
    public function getDailyProducts(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = AnalyticsDailyProduct::withoutGlobalScopes()
            ->with(['variant.product'])
            ->where('tenant_id', $user->tenant_id)
            ->latest('date');

        if ($request->has('branch_id')) {
            $query->where('branch_id', $request->query('branch_id'));
        }

        return ApiResponse::success($query->paginate(30), 'Data analitik produk harian.');
    }

    /**
     * Pemicu Manual Refresh Agregasi Analitik
     */
    public function triggerAggregation(Request $request): JsonResponse
    {
        $user = $request->user();
        $date = $request->input('date', now()->toDateString());
        $branchId = $request->input('branch_id') ? (int) $request->input('branch_id') : null;

        $sales = $this->analyticsService->aggregateDailySales($user->tenant_id, $date, $branchId);
        $products = $this->analyticsService->aggregateDailyProducts($user->tenant_id, $date, $branchId);

        return ApiResponse::success([
            'sales_aggregated' => count($sales),
            'products_aggregated' => count($products),
            'date' => $date,
        ], 'Agregasi analitik berhasil diperbarui.');
    }

    /**
     * Mengalirkan Ekspor Data Laporan Skala Besar (CSV/Excel Streaming)
     * GET /api/v2/reporting/export/stream
     */
    public function streamExport(Request $request): StreamedResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 1);
        $type = $request->query('type', 'sales');

        $filters = [
            'start_date' => $request->query('start_date'),
            'end_date' => $request->query('end_date'),
            'branch_id' => $request->query('branch_id'),
        ];

        return $this->exporterService->streamExport(
            tenantId: $tenantId,
            reportType: $type,
            filters: $filters,
            userId: $user?->id
        );
    }

    /**
     * Riwayat File Ekspor Laporan
     * GET /api/v2/reporting/export/history
     */
    public function exportHistory(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 1);

        $exports = ReportExport::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->latest('id')
            ->paginate(20);

        return ApiResponse::success($exports, 'Daftar riwayat ekspor laporan.');
    }

    /**
     * Preview Teks Ringkasan Eksekutif Harian (WhatsApp / Email Format)
     * GET /api/v2/reporting/daily-summary/preview
     */
    public function getDailySummaryPreview(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 1);
        $date = $request->query('date');
        $branchId = $request->query('branch_id') ? (int) $request->query('branch_id') : null;

        $summary = $this->summaryService->generateSummary($tenantId, $date, $branchId);

        return ApiResponse::success($summary, 'Preview ringkasan eksekutif harian.');
    }

    /**
     * Kirimkan Ringkasan Eksekutif Harian ke WhatsApp & Email
     * POST /api/v2/reporting/daily-summary/send
     */
    public function sendDailySummary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
            'channel' => ['nullable', 'in:all,whatsapp,email'],
            'target' => ['nullable', 'string', 'max:150'],
        ]);

        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 1);

        $result = $this->summaryService->dispatchSummary(
            tenantId: $tenantId,
            targetDate: $validated['date'] ?? null,
            branchId: isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
            channel: $validated['channel'] ?? 'all',
            customTarget: $validated['target'] ?? null,
            userId: $user?->id
        );

        return ApiResponse::success($result, 'Ringkasan eksekutif berhasil dikirimkan.');
    }

    /**
     * Daftar Jadwal Laporan Otomatis (Schedules)
     * GET /api/v2/reporting/schedules
     */
    public function getSchedules(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->tenant_id ?? 1);

        $schedules = ReportSchedule::withoutGlobalScopes()
            ->with(['definition.category', 'subscriptions.user'])
            ->where('tenant_id', $tenantId)
            ->get();

        return ApiResponse::success($schedules, 'Daftar jadwal laporan otomatis.');
    }
}
