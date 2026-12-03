<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Finance\Application\Services\AccountsPayableService;
use App\Modules\Finance\Application\Services\AccountsReceivableService;
use App\Modules\Finance\Domain\Models\FinancialAccount;
use App\Modules\Finance\Domain\Models\FinancialTransaction;
use App\Modules\Finance\Domain\Models\Payable;
use App\Modules\Finance\Domain\Models\Receivable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReceivablePayableController extends Controller
{
    public function __construct(
        protected AccountsReceivableService $arService,
        protected AccountsPayableService $apService
    ) {}

    /**
     * Daftar Piutang Pelanggan (AR)
     */
    public function getReceivables(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Receivable::withoutGlobalScopes()
            ->with(['customer', 'sale'])
            ->where('tenant_id', $user->tenant_id)
            ->latest('issue_date');

        if ($request->has('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->has('customer_id')) {
            $query->where('customer_id', $request->query('customer_id'));
        }

        return ApiResponse::success($query->paginate(20), 'Daftar piutang pelanggan.');
    }

    /**
     * Pembayaran / Penagihan Piutang (AR Collection)
     */
    public function collectReceivable(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'payment_method_id' => 'required|integer',
            'financial_account_id' => 'required|integer',
            'notes' => 'sometimes|nullable|string',
        ]);

        $result = $this->arService->collectPayment(
            tenantId: $user->tenant_id,
            receivableId: $id,
            amount: (float) $validated['amount'],
            paymentMethodId: (int) $validated['payment_method_id'],
            financialAccountId: (int) $validated['financial_account_id'],
            userId: $user->id,
            notes: $validated['notes'] ?? null
        );

        return ApiResponse::success($result, 'Pelunasan piutang berhasil dibukukan.');
    }

    /**
     * Daftar Utang Pemasok (AP)
     */
    public function getPayables(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Payable::withoutGlobalScopes()
            ->with(['supplier'])
            ->where('tenant_id', $user->tenant_id)
            ->latest('issue_date');

        if ($request->has('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->has('supplier_id')) {
            $query->where('supplier_id', $request->query('supplier_id'));
        }

        return ApiResponse::success($query->paginate(20), 'Daftar utang pemasok.');
    }

    /**
     * Pembayaran Utang Pemasok (AP Settlement)
     */
    public function settlePayable(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'payment_method_id' => 'required|integer',
            'financial_account_id' => 'required|integer',
            'notes' => 'sometimes|nullable|string',
        ]);

        $result = $this->apService->settlePayment(
            tenantId: $user->tenant_id,
            payableId: $id,
            amount: (float) $validated['amount'],
            paymentMethodId: (int) $validated['payment_method_id'],
            financialAccountId: (int) $validated['financial_account_id'],
            userId: $user->id,
            notes: $validated['notes'] ?? null
        );

        return ApiResponse::success($result, 'Pembayaran utang berhasil dibukukan.');
    }

    /**
     * Daftar Titik Kas & Rekening Bank Fisik (Financial Accounts)
     */
    public function getFinancialAccounts(Request $request): JsonResponse
    {
        $user = $request->user();
        $accounts = FinancialAccount::withoutGlobalScopes()
            ->where('tenant_id', $user->tenant_id)
            ->where('is_active', true)
            ->get();

        return ApiResponse::success($accounts, 'Daftar rekening kas dan bank.');
    }

    /**
     * Buku Kas/Bank Terpadu (Universal Cash Book Ledger)
     */
    public function getFinancialTransactions(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = FinancialTransaction::withoutGlobalScopes()
            ->with(['account', 'payment'])
            ->where('tenant_id', $user->tenant_id)
            ->latest('transaction_date');

        if ($request->has('financial_account_id')) {
            $query->where('financial_account_id', $request->query('financial_account_id'));
        }

        return ApiResponse::success($query->paginate(25), 'Buku mutasi kas/bank terpadu.');
    }
}
