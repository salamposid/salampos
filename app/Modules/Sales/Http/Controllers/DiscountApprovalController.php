<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Modules\Sales\Application\Services\DiscountApprovalService;
use App\Modules\Sales\Application\Services\WhatsAppService;
use App\Modules\Sales\Domain\Models\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DiscountApprovalController
{
    public function __construct(
        protected DiscountApprovalService $approvalService,
        protected WhatsAppService $whatsAppService
    ) {}

    private function resolveTenantId(Request $request): int
    {
        $tenantId = (int) ($request->attributes->get('tenant_id') ?? $request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }

        return $tenantId;
    }

    /**
     * Cek apakah besaran diskon membutuhkan approval supervisor
     * POST /api/v2/pos/approval/check-discount
     */
    public function check(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $branchId = $request->input('branch_id') ? (int) $request->input('branch_id') : null;

        $validated = $request->validate([
            'discount_type' => ['required', 'in:percent,amount'],
            'discount_value' => ['required', 'numeric', 'min:0'],
            'subtotal' => ['required', 'numeric', 'min:0'],
        ]);

        $result = $this->approvalService->checkRequiresApproval(
            tenantId: $tenantId,
            branchId: $branchId,
            discountType: $validated['discount_type'],
            discountValue: (float) $validated['discount_value'],
            subtotal: (float) $validated['subtotal']
        );

        return ApiResponse::success($result, 'Hasil evaluasi aturan approval diskon.');
    }

    /**
     * Otorisasi Diskon Cepat via PIN Supervisor
     * POST /api/v2/pos/approval/authorize
     */
    public function authorizePin(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        $branchId = $request->input('branch_id') ? (int) $request->input('branch_id') : null;

        $validated = $request->validate([
            'pin' => ['required', 'string'],
            'discount_type' => ['required', 'in:percent,amount'],
            'discount_value' => ['required', 'numeric', 'min:0'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $auth = $this->approvalService->verifySupervisorAuth($tenantId, $validated['pin']);

        if (!$auth['authorized']) {
            return ApiResponse::error(
                title: 'Otorisasi Supervisor Gagal',
                message: $auth['message'] ?? 'PIN Supervisor salah.',
                statusCode: Response::HTTP_UNAUTHORIZED,
                errorCode: 'INVALID_SUPERVISOR_PIN'
            );
        }

        // Catat pengajuan yang telah disetujui supervisor
        $sourceType = $validated['discount_type'] === 'percent' ? 'discount_percent' : 'discount_amount';
        $approval = $this->approvalService->recordApprovalRequest(
            tenantId: $tenantId,
            branchId: $branchId,
            requestedBy: $user->id,
            actionRequested: 'manual_discount',
            thresholdAmount: (float) $validated['discount_value'],
            reason: $validated['reason'] ?? 'Otorisasi Diskon Kasir via PIN Supervisor',
            status: 'approved',
            respondedBy: $auth['supervisor_id'],
            sourceType: $sourceType
        );

        return ApiResponse::success([
            'authorized' => true,
            'supervisor_name' => $auth['supervisor_name'],
            'approval_request_number' => $approval->request_number,
        ], 'Otorisasi diskon supervisor berhasil.');
    }

    /**
     * Format & Generate Struk WhatsApp Resmi
     * POST /api/v2/pos/whatsapp/receipt
     */
    public function sendWhatsAppReceipt(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $validated = $request->validate([
            'invoice_number' => ['required', 'string'],
            'phone_number' => ['required', 'string'],
        ]);

        $sale = Sale::withoutGlobalScopes()
            ->with(['items.variant.product', 'customer', 'recipient', 'user:id,name', 'paymentAllocations.payment.paymentMethod'])
            ->where('tenant_id', $tenantId)
            ->where('invoice_number', $validated['invoice_number'])
            ->first();

        if (!$sale) {
            return ApiResponse::error(
                'Faktur penjualan tidak ditemukan.',
                'SALE_NOT_FOUND',
                Response::HTTP_NOT_FOUND
            );
        }

        $formattedText = $this->whatsAppService->formatReceiptText($sale);
        $waLink = $this->whatsAppService->generateWhatsAppLink($validated['phone_number'], $formattedText);

        return ApiResponse::success([
            'phone_number' => $validated['phone_number'],
            'message' => $formattedText,
            'whatsapp_url' => $waLink,
        ], 'Pesan struk digital WhatsApp berhasil digenerate.');
    }
}
