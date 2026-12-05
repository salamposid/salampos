<?php

namespace App\Modules\Procurement\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Modules\Procurement\Application\Services\QuickPurchaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class QuickPurchaseController
{
    public function __construct(
        protected QuickPurchaseService $quickPurchaseService
    ) {}

    /**
     * Daftar Riwayat Pembelian Cepat
     * GET /api/v2/procurement/quick-purchases
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'supplier_id' => ['nullable', 'integer'],
            'payment_status' => ['nullable', 'in:paid,partially_paid,unpaid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->quickPurchaseService->listQuickPurchases($tenantId, $user, $validated);
        } catch (AccessDeniedHttpException $e) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: $e->getMessage(),
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_ACCESS'
            );
        }

        return ApiResponse::success($result, 'Daftar riwayat pembelian cepat berhasil diambil.');
    }

    /**
     * Detail Pembelian Cepat
     * GET /api/v2/procurement/quick-purchases/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);

        try {
            $detail = $this->quickPurchaseService->getQuickPurchaseDetail($tenantId, $user, $id);
        } catch (NotFoundHttpException $e) {
            return ApiResponse::error(
                title: 'Dokumen Tidak Ditemukan',
                message: $e->getMessage(),
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_NOT_FOUND'
            );
        } catch (AccessDeniedHttpException $e) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: $e->getMessage(),
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_ACCESS'
            );
        }

        return ApiResponse::success($detail, 'Detail pembelian cepat berhasil diambil.');
    }

    /**
     * Opsi Form Pembelian Cepat (Supplier, Gudang Cabang, Akun Kas/Bank/E-Wallet)
     * GET /api/v2/procurement/quick-purchases/form-options
     */
    public function formOptions(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        $branchId = (!$request->filled('branch_id') && $request->boolean('all_branches'))
            ? null
            : $this->resolveBranchId($request, $tenantId);

        try {
            $options = $this->quickPurchaseService->getFormOptions($tenantId, $user, $branchId);
        } catch (AccessDeniedHttpException $e) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: $e->getMessage(),
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_ACCESS'
            );
        }

        return ApiResponse::success($options, 'Opsi form pembelian cepat berhasil diambil.');
    }

    /**
     * Proses Pembelian Cepat (Quick Purchase)
     * POST /api/v2/procurement/quick-purchases
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        $resolvedBranchId = $request->input('branch_id')
            ? (int) $request->input('branch_id')
            : $this->resolveBranchId($request, $tenantId);

        $validated = $request->validate([
            'client_purchase_uuid' => ['required', 'uuid'],
            'branch_id' => ['sometimes', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'supplier_id' => ['nullable', 'integer'],
            'purchase_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'additional_cost' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['required', 'in:cash,bank,ewallet,credit,partial'],
            'financial_account_id' => ['nullable', 'integer'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $validated['branch_id'] = $resolvedBranchId;

        try {
            $result = $this->quickPurchaseService->createQuickPurchase($tenantId, $user, $validated);
        } catch (AccessDeniedHttpException $e) {
            return ApiResponse::error(
                title: 'Akses Gudang atau Cabang Ditolak',
                message: $e->getMessage(),
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_WAREHOUSE_ACCESS'
            );
        } catch (RuntimeException $e) {
            return ApiResponse::error(
                title: 'Pembelian Cepat Gagal Diproses',
                message: $e->getMessage(),
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_QUICK_PURCHASE_FAILED'
            );
        }

        $status = !empty($result['idempotent_replay']) ? Response::HTTP_OK : Response::HTTP_CREATED;
        $message = !empty($result['idempotent_replay'])
            ? 'Pembelian cepat sudah tercatat sebelumnya (idempotent replay).'
            : 'Pembelian cepat berhasil diproses.';

        return ApiResponse::success($result, $message, $status);
    }

    private function resolveTenantId(Request $request): int
    {
        $context = app(\App\Core\Tenancy\TenantContext::class);
        if ($context->hasTenant()) {
            return $context->id();
        }

        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }

        return $tenantId;
    }

    private function resolveBranchId(Request $request, int $tenantId): int
    {
        $user = $request->user();
        $branchId = (int) ($request->input('branch_id') ?? $request->query('branch_id') ?? $request->header('X-Branch-ID') ?? $user?->resolveActiveBranchId() ?? 0);

        if ($branchId <= 0) {
            $branchId = (int) DB::table('branches')
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->orderByDesc('is_main_branch')
                ->value('id');
        }

        if ($branchId <= 0) {
            abort(400, 'Cabang tidak teridentifikasi.');
        }

        if ($user && !$user->canAccessBranch($branchId, $tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke cabang ini.');
        }

        return $branchId;
    }
}
