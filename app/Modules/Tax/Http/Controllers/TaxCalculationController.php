<?php

namespace App\Modules\Tax\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Modules\Tax\Application\Services\TransactionCalculationPipeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaxCalculationController
{
    public function __construct(
        protected TransactionCalculationPipeline $pipeline
    ) {}

    /**
     * Hitung kalkulasi matematis transaksi (Pajak, Diskon, DPP, Pembulatan, Grand Total)
     * POST /api/v2/tax/calculate
     */
    public function calculate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_variant_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'transaction_discount_amount' => ['nullable', 'numeric', 'min:0'],
            'transaction_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'additional_charges' => ['nullable', 'array'],
            'additional_charges.*.amount' => ['required', 'numeric', 'min:0'],
            'additional_charges.*.is_taxable' => ['nullable', 'boolean'],
            'payment_method' => ['nullable', 'string'],
        ]);

        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }
        if ($user && !$user->canAccessTenant($tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke tenant ini.');
        }

        $branchId = $request->header('X-Branch-ID') ? (int) $request->header('X-Branch-ID') : null;
        if ($branchId !== null && $user && !$user->canAccessBranch($branchId, $tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke cabang ini.');
        }

        $result = $this->pipeline->calculate(
            tenantId: $tenantId,
            items: $validated['items'],
            transactionDiscountPercent: (float) ($validated['transaction_discount_percent'] ?? 0.0),
            transactionDiscountAmount: (float) ($validated['transaction_discount_amount'] ?? 0.0),
            additionalCharges: $validated['additional_charges'] ?? [],
            branchId: $branchId,
            paymentMethod: $validated['payment_method'] ?? 'cash'
        );

        return ApiResponse::success($result, 'Hasil kalkulasi transaksi berhasil dihitung.');
    }
}
