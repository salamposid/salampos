<?php

namespace App\Modules\CRM\Application\Services;

use App\Modules\CRM\Application\Exceptions\CustomerDeletionException;
use App\Modules\CRM\Domain\Models\Customer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CustomerDeletionService
{
    /**
     * Evaluasi apakah pelanggan memenuhi syarat Hard Delete atau Soft Delete.
     *
     * Aturan:
     * - Hard Delete: hanya jika belum pernah ada transaksi barang (sales / sales_orders),
     *   belum pernah ada hutang/piutang (receivables), dan belum pernah ada deposito (financial_advances).
     * - Soft Delete: boleh dilakukan selama tidak memiliki hutang/piutang yang belum lunas.
     */
    public function evaluateEligibility(int $tenantId, Customer $customer): array
    {
        $isProtected = (bool) $customer->is_general_guest || $customer->customer_code === 'CUST-GUEST';

        $hasSales = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customer->id)
            ->exists();

        $hasSalesOrders = DB::table('sales_orders')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customer->id)
            ->exists();

        $hasTransactions = $hasSales || $hasSalesOrders;

        $hasAnyReceivables = DB::table('receivables')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customer->id)
            ->exists();

        $activeDebtAmount = (float) DB::table('receivables')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customer->id)
            ->whereNull('deleted_at')
            ->whereIn('status', ['unpaid', 'partially_paid'])
            ->where('remaining_amount', '>', 0)
            ->sum('remaining_amount');

        $hasActiveDebt = $activeDebtAmount > 0;

        $hasAnyDeposits = DB::table('financial_advances')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customer->id)
            ->exists();

        $activeDepositAmount = (float) DB::table('financial_advances')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customer->id)
            ->where('status', 'active')
            ->where('remaining_amount', '>', 0)
            ->sum('remaining_amount');

        return [
            'is_protected' => $isProtected,
            'has_transactions' => $hasTransactions,
            'has_any_receivables' => $hasAnyReceivables,
            'has_active_debt' => $hasActiveDebt,
            'active_debt_amount' => $activeDebtAmount,
            'has_any_deposits' => $hasAnyDeposits,
            'active_deposit_amount' => $activeDepositAmount,
            'can_hard_delete' => !$isProtected && !$hasTransactions && !$hasAnyReceivables && !$hasAnyDeposits,
            'can_soft_delete' => !$isProtected && !$hasActiveDebt,
        ];
    }

    /**
     * Pasang status kelayakan hapus secara batch pada paginator pelanggan (tanpa N+1 query).
     */
    public function attachEligibilityToPaginator(int $tenantId, LengthAwarePaginator $paginator): void
    {
        $items = $paginator->getCollection();
        if ($items->isEmpty()) {
            return;
        }

        $customerIds = $items->pluck('id')->filter()->values()->all();
        if (empty($customerIds)) {
            return;
        }

        $salesIds = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->whereIn('customer_id', $customerIds)
            ->distinct()
            ->pluck('customer_id')
            ->flip();

        $orderIds = DB::table('sales_orders')
            ->where('tenant_id', $tenantId)
            ->whereIn('customer_id', $customerIds)
            ->distinct()
            ->pluck('customer_id')
            ->flip();

        $receivableStats = DB::table('receivables')
            ->select('customer_id')
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw(
                "SUM(CASE WHEN deleted_at IS NULL AND status IN ('unpaid', 'partially_paid') AND remaining_amount > 0 THEN remaining_amount ELSE 0 END) as active_debt"
            )
            ->where('tenant_id', $tenantId)
            ->whereIn('customer_id', $customerIds)
            ->groupBy('customer_id')
            ->get()
            ->keyBy('customer_id');

        $depositStats = DB::table('financial_advances')
            ->select('customer_id')
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw(
                "SUM(CASE WHEN status = 'active' AND remaining_amount > 0 THEN remaining_amount ELSE 0 END) as active_deposit"
            )
            ->where('tenant_id', $tenantId)
            ->whereIn('customer_id', $customerIds)
            ->groupBy('customer_id')
            ->get()
            ->keyBy('customer_id');

        foreach ($items as $customer) {
            $id = $customer->id;
            $isProtected = (bool) $customer->is_general_guest || $customer->customer_code === 'CUST-GUEST';
            $hasTransactions = $salesIds->has($id) || $orderIds->has($id);

            $recStat = $receivableStats->get($id);
            $hasAnyReceivables = $recStat !== null && (int) $recStat->total_count > 0;
            $activeDebtAmount = $recStat !== null ? (float) $recStat->active_debt : 0.0;
            $hasActiveDebt = $activeDebtAmount > 0;

            $depStat = $depositStats->get($id);
            $hasAnyDeposits = $depStat !== null && (int) $depStat->total_count > 0;
            $activeDepositAmount = $depStat !== null ? (float) $depStat->active_deposit : 0.0;

            $customer->setAttribute('deletion_eligibility', [
                'is_protected' => $isProtected,
                'has_transactions' => $hasTransactions,
                'has_any_receivables' => $hasAnyReceivables,
                'has_active_debt' => $hasActiveDebt,
                'active_debt_amount' => $activeDebtAmount,
                'has_any_deposits' => $hasAnyDeposits,
                'active_deposit_amount' => $activeDepositAmount,
                'can_hard_delete' => !$isProtected && !$hasTransactions && !$hasAnyReceivables && !$hasAnyDeposits,
                'can_soft_delete' => !$isProtected && !$hasActiveDebt,
            ]);
        }
    }

    /**
     * Eksekusi penghapusan pelanggan (soft delete atau hard delete) sesuai syarat.
     *
     * @param string $mode 'soft' | 'hard' | 'auto'
     * @return array{deletion_type: string, customer_id: int, customer_name: string, eligibility: array}
     */
    public function delete(int $tenantId, int $customerId, string $mode = 'auto'): array
    {
        if (!in_array($mode, ['soft', 'hard', 'auto'], true)) {
            throw new CustomerDeletionException(
                errorCode: 'ERR_INVALID_DELETE_MODE',
                title: 'Mode Hapus Tidak Valid',
                message: 'Mode penghapusan harus bernilai soft, hard, atau auto.',
                statusCode: 422
            );
        }

        return DB::transaction(function () use ($tenantId, $customerId, $mode) {
            $customer = Customer::withoutGlobalScopes()
                ->withTrashed()
                ->where('tenant_id', $tenantId)
                ->where('id', $customerId)
                ->lockForUpdate()
                ->first();

            if (!$customer) {
                throw new CustomerDeletionException(
                    errorCode: 'ERR_CUSTOMER_NOT_FOUND',
                    title: 'Pelanggan Tidak Ditemukan',
                    message: 'Data pelanggan tidak ditemukan pada tenant ini.',
                    statusCode: 404
                );
            }

            $eligibility = $this->evaluateEligibility($tenantId, $customer);

            if ($eligibility['is_protected']) {
                throw new CustomerDeletionException(
                    errorCode: 'ERR_GUEST_CUSTOMER_PROTECTED',
                    title: 'Pelanggan Umum Dilindungi',
                    message: 'Akun Pelanggan Umum (Guest) tidak dapat dihapus.',
                    statusCode: 422
                );
            }

            if ($eligibility['has_active_debt']) {
                $formattedDebt = number_format($eligibility['active_debt_amount'], 0, ',', '.');
                throw new CustomerDeletionException(
                    errorCode: 'ERR_CUSTOMER_HAS_DEBT',
                    title: 'Pelanggan Masih Memiliki Hutang',
                    message: "Pelanggan '{$customer->name}' tidak dapat dihapus karena masih memiliki hutang/piutang aktif sebesar Rp {$formattedDebt}.",
                    statusCode: 422
                );
            }

            $resolvedMode = $mode === 'auto'
                ? ($eligibility['can_hard_delete'] ? 'hard' : 'soft')
                : $mode;

            if ($resolvedMode === 'hard') {
                if (!$eligibility['can_hard_delete']) {
                    $reasons = [];
                    if ($eligibility['has_transactions']) {
                        $reasons[] = 'transaksi barang';
                    }
                    if ($eligibility['has_any_receivables']) {
                        $reasons[] = 'riwayat hutang/piutang';
                    }
                    if ($eligibility['has_any_deposits']) {
                        $reasons[] = 'riwayat deposito';
                    }

                    throw new CustomerDeletionException(
                        errorCode: 'ERR_HARD_DELETE_NOT_ALLOWED',
                        title: 'Hapus Permanen Tidak Diizinkan',
                        message: 'Pelanggan tidak dapat dihapus permanen (hard delete) karena sudah memiliki '
                            . implode(', ', $reasons)
                            . '. Gunakan Soft Delete karena pelanggan sudah tidak memiliki hutang aktif.',
                        statusCode: 422
                    );
                }

                $customerName = $customer->name;
                $this->cleanupKycPhotos($customer);
                $customer->forceDelete();

                return [
                    'deletion_type' => 'hard',
                    'customer_id' => $customerId,
                    'customer_name' => $customerName,
                    'eligibility' => $eligibility,
                ];
            }

            if ($customer->trashed()) {
                throw new CustomerDeletionException(
                    errorCode: 'ERR_ALREADY_SOFT_DELETED',
                    title: 'Pelanggan Sudah Dihapus',
                    message: "Pelanggan '{$customer->name}' sudah berada dalam status soft delete.",
                    statusCode: 422
                );
            }

            $customer->update(['is_active' => false]);
            $customer->delete();

            return [
                'deletion_type' => 'soft',
                'customer_id' => $customerId,
                'customer_name' => $customer->name,
                'eligibility' => $eligibility,
            ];
        });
    }

    /**
     * Pulihkan pelanggan yang sebelumnya di-soft-delete.
     */
    public function restore(int $tenantId, int $customerId): Customer
    {
        return DB::transaction(function () use ($tenantId, $customerId) {
            $customer = Customer::withoutGlobalScopes()
                ->onlyTrashed()
                ->where('tenant_id', $tenantId)
                ->where('id', $customerId)
                ->lockForUpdate()
                ->first();

            if (!$customer) {
                throw new CustomerDeletionException(
                    errorCode: 'ERR_CUSTOMER_NOT_FOUND',
                    title: 'Pelanggan Tidak Ditemukan',
                    message: 'Data pelanggan terhapus tidak ditemukan pada tenant ini.',
                    statusCode: 404
                );
            }

            if (!empty($customer->phone)) {
                $duplicate = Customer::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->where('phone', $customer->phone)
                    ->where('id', '!=', $customer->id)
                    ->first();

                if ($duplicate) {
                    throw new CustomerDeletionException(
                        errorCode: 'ERR_DUPLICATE_PHONE',
                        title: 'Nomor Telepon Sudah Digunakan',
                        message: "Nomor telepon {$customer->phone} sudah digunakan oleh pelanggan aktif '{$duplicate->name}'.",
                        statusCode: 422
                    );
                }
            }

            $customer->restore();
            $customer->update(['is_active' => true]);

            return $customer->fresh(['groups:id,group_code,group_name', 'creditProfile', 'loyaltyAccount', 'addresses']);
        });
    }

    protected function cleanupKycPhotos(Customer $customer): void
    {
        foreach (['id_card_photo_path', 'selfie_photo_path', 'store_photo_path'] as $col) {
            $path = $customer->{$col};
            if (!empty($path)) {
                try {
                    if (Storage::disk('local')->exists($path)) {
                        $deletedBytes = (int) Storage::disk('local')->size($path);
                        Storage::disk('local')->delete($path);
                        if ($deletedBytes > 0) {
                            app(\App\Modules\SaaS\Application\Services\CapacityMeteringService::class)
                                ->recordStorageDelta((int) $customer->tenant_id, -$deletedBytes);
                        }
                    }
                } catch (\Throwable) {
                    // Jangan gagalkan hard delete bila file lokal sudah tidak ada
                }
            }
        }
    }
}
