<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Modules\Sales\Application\Services\SalesReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SalesReturnController
{
    public function __construct(
        protected SalesReturnService $returnService
    ) {}

    /**
     * Cari Faktur Penjualan untuk Retur
     * GET /api/v2/pos/returns/lookup
     */
    public function lookup(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user->tenant_id ?? 1);

        $invoice = $request->query('invoice_number');
        if (!$invoice) {
            return ApiResponse::error(
                'Parameter invoice_number wajib diisi.',
                'INVALID_PARAMETER',
                Response::HTTP_BAD_REQUEST
            );
        }

        $saleData = $this->returnService->lookupSaleForReturn($tenantId, $invoice);

        if (!$saleData) {
            return ApiResponse::error(
                "Faktur penjualan '{$invoice}' tidak ditemukan.",
                'INVOICE_NOT_FOUND',
                Response::HTTP_NOT_FOUND
            );
        }

        return ApiResponse::success($saleData, 'Detail faktur berhasil ditemukan untuk retur.');
    }

    /**
     * Proses Transaksi Retur Penjualan & Pengembalian Dana
     * POST /api/v2/pos/returns
     */
    public function process(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user->tenant_id ?? 1);
        $branchId = (int) ($request->input('branch_id') ?: ($user->branch_id ?? 1));

        $validated = $request->validate([
            'sale_id' => ['required', 'integer'],
            'refund_method' => ['required', 'in:cash,bank_transfer,store_credit,original_payment'],
            'reason' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.return_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $payload = array_merge($validated, [
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
        ]);

        $result = $this->returnService->processReturn($payload, $user->id);

        return ApiResponse::success($result, 'Retur penjualan dan pengembalian dana berhasil diproses.', Response::HTTP_CREATED);
    }

    /**
     * Riwayat Retur Penjualan
     * GET /api/v2/pos/returns
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user->tenant_id ?? 1);
        $branchId = $request->query('branch_id') ? (int) $request->query('branch_id') : null;

        $returns = $this->returnService->getReturnHistory($tenantId, $branchId);

        return ApiResponse::success($returns, 'Daftar riwayat retur penjualan.');
    }
}
