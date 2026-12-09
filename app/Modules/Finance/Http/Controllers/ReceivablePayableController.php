<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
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
        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveValidatedBranchId($request, $tenantId, $request->query('branch_id'));
        $allowedBranchIds = $user?->accessibleBranchIds($tenantId);

        $query = Receivable::withoutGlobalScopes()
            ->with(['customer', 'sale'])
            ->where('tenant_id', $tenantId)
            ->latest('issue_date');

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        } elseif ($allowedBranchIds !== null) {
            $this->applyBranchScope($query, $allowedBranchIds, 'branch_id', false);
        }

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
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'payment_method_id' => 'required|integer',
            'financial_account_id' => 'required|integer',
            'notes' => 'sometimes|nullable|string',
        ]);

        $receivable = Receivable::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$receivable) {
            return ApiResponse::error('Piutang Tidak Ditemukan', 'Data piutang tidak ditemukan pada tenant aktif.', 404, 'ERR_RECEIVABLE_NOT_FOUND');
        }

        if ($receivable->branch_id !== null && $user && !$user->canAccessBranch((int) $receivable->branch_id, $tenantId)) {
            return ApiResponse::error('Akses Cabang Ditolak', 'Anda tidak memiliki akses ke cabang piutang ini.', 403, 'ERR_FORBIDDEN_BRANCH_ACCESS');
        }

        $account = FinancialAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', (int) $validated['financial_account_id'])
            ->first();

        if (!$account) {
            return ApiResponse::error('Rekening Tidak Ditemukan', 'Rekening kas/bank tidak ditemukan pada tenant aktif.', 404, 'ERR_FINANCIAL_ACCOUNT_NOT_FOUND');
        }

        if ($account->branch_id !== null && $user && !$user->canAccessBranch((int) $account->branch_id, $tenantId)) {
            return ApiResponse::error('Akses Rekening Ditolak', 'Anda tidak memiliki akses ke rekening cabang ini.', 403, 'ERR_FORBIDDEN_BRANCH_ACCESS');
        }

        $result = $this->arService->collectPayment(
            tenantId: $tenantId,
            receivableId: $id,
            amount: (float) $validated['amount'],
            paymentMethodId: (int) $validated['payment_method_id'],
            financialAccountId: (int) $validated['financial_account_id'],
            userId: $user?->id,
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
        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveValidatedBranchId($request, $tenantId, $request->query('branch_id'));
        $allowedBranchIds = $user?->accessibleBranchIds($tenantId);

        $query = Payable::withoutGlobalScopes()
            ->with(['supplier'])
            ->where('tenant_id', $tenantId)
            ->latest('issue_date');

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        } elseif ($allowedBranchIds !== null) {
            $this->applyBranchScope($query, $allowedBranchIds, 'branch_id', false);
        }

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
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'payment_method_id' => 'required|integer',
            'financial_account_id' => 'required|integer',
            'notes' => 'sometimes|nullable|string',
        ]);

        $payable = Payable::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$payable) {
            return ApiResponse::error('Utang Tidak Ditemukan', 'Data utang pemasok tidak ditemukan pada tenant aktif.', 404, 'ERR_PAYABLE_NOT_FOUND');
        }

        if ($payable->branch_id !== null && $user && !$user->canAccessBranch((int) $payable->branch_id, $tenantId)) {
            return ApiResponse::error('Akses Cabang Ditolak', 'Anda tidak memiliki akses ke cabang utang ini.', 403, 'ERR_FORBIDDEN_BRANCH_ACCESS');
        }

        $account = FinancialAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', (int) $validated['financial_account_id'])
            ->first();

        if (!$account) {
            return ApiResponse::error('Rekening Tidak Ditemukan', 'Rekening kas/bank tidak ditemukan pada tenant aktif.', 404, 'ERR_FINANCIAL_ACCOUNT_NOT_FOUND');
        }

        if ($account->branch_id !== null && $user && !$user->canAccessBranch((int) $account->branch_id, $tenantId)) {
            return ApiResponse::error('Akses Rekening Ditolak', 'Anda tidak memiliki akses ke rekening cabang ini.', 403, 'ERR_FORBIDDEN_BRANCH_ACCESS');
        }

        $result = $this->apService->settlePayment(
            tenantId: $tenantId,
            payableId: $id,
            amount: (float) $validated['amount'],
            paymentMethodId: (int) $validated['payment_method_id'],
            financialAccountId: (int) $validated['financial_account_id'],
            userId: $user?->id,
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
        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveValidatedBranchId($request, $tenantId, $request->query('branch_id'));
        $allowedBranchIds = $user?->accessibleBranchIds($tenantId);

        $query = FinancialAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true);

        if ($branchId !== null) {
            $query->where(function ($q) use ($branchId) {
                $q->whereNull('branch_id')->orWhere('branch_id', $branchId);
            });
        } elseif ($allowedBranchIds !== null) {
            $this->applyBranchScope($query, $allowedBranchIds, 'branch_id', true);
        }

        $accounts = $query->get();

        return ApiResponse::success($accounts, 'Daftar rekening kas dan bank.');
    }

    /**
     * Buku Kas/Bank Terpadu (Universal Cash Book Ledger)
     */
    public function getFinancialTransactions(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveValidatedBranchId($request, $tenantId, $request->query('branch_id'));
        $allowedBranchIds = $user?->accessibleBranchIds($tenantId);

        $query = FinancialTransaction::withoutGlobalScopes()
            ->with(['account', 'payment'])
            ->where('tenant_id', $tenantId)
            ->latest('transaction_date');

        if ($request->filled('financial_account_id')) {
            $accountId = (int) $request->query('financial_account_id');
            $account = FinancialAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $accountId)
                ->first();

            if (!$account) {
                return ApiResponse::error('Rekening Tidak Ditemukan', 'Rekening kas/bank tidak ditemukan pada tenant aktif.', 404, 'ERR_FINANCIAL_ACCOUNT_NOT_FOUND');
            }

            if ($account->branch_id !== null && $user && !$user->canAccessBranch((int) $account->branch_id, $tenantId)) {
                return ApiResponse::error('Akses Rekening Ditolak', 'Anda tidak memiliki akses ke mutasi rekening cabang ini.', 403, 'ERR_FORBIDDEN_BRANCH_ACCESS');
            }

            $query->where('financial_account_id', $accountId);
        } elseif ($branchId !== null) {
            $query->whereHas('account', function ($q) use ($tenantId, $branchId) {
                $q->withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where(function ($sub) use ($branchId) {
                        $sub->whereNull('branch_id')->orWhere('branch_id', $branchId);
                    });
            });
        } elseif ($allowedBranchIds !== null) {
            $query->whereHas('account', function ($q) use ($tenantId, $allowedBranchIds) {
                $q->withoutGlobalScopes()->where('tenant_id', $tenantId);
                $this->applyBranchScope($q, $allowedBranchIds, 'branch_id', true);
            });
        }

        return ApiResponse::success($query->paginate(25), 'Buku mutasi kas/bank terpadu.');
    }

    private function resolveTenantId(Request $request): int
    {
        /** @var User|null $user */
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(403, 'Tenant aktif tidak teridentifikasi atau akses ditolak.');
        }

        return $tenantId;
    }

    private function resolveValidatedBranchId(Request $request, int $tenantId, mixed $rawBranch): ?int
    {
        if ($rawBranch === null || $rawBranch === '' || $rawBranch === 'all') {
            return null;
        }

        $branchId = (int) $rawBranch;
        if ($branchId <= 0) {
            return null;
        }

        /** @var User|null $user */
        $user = $request->user();
        if ($user && !$user->canAccessBranch($branchId, $tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke cabang ini.');
        }

        return $branchId;
    }

    /**
     * @param array<int, int> $allowedBranchIds
     */
    private function applyBranchScope(mixed $query, array $allowedBranchIds, string $column, bool $includeNullBranch): void
    {
        if ($includeNullBranch) {
            $query->where(function ($q) use ($column, $allowedBranchIds) {
                $q->whereNull($column);
                if (!empty($allowedBranchIds)) {
                    $q->orWhereIn($column, $allowedBranchIds);
                }
            });

            return;
        }

        if (empty($allowedBranchIds)) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn($column, $allowedBranchIds);
    }
}
