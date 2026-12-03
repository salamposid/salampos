<?php

namespace App\Modules\CRM\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Modules\CRM\Domain\Models\Customer;
use App\Modules\CRM\Domain\Models\CustomerMergeLog;
use App\Modules\CRM\Domain\Models\LoyaltyAccount;
use App\Modules\CRM\Domain\Models\LoyaltyTransaction;
use App\Modules\Sales\Domain\Models\Sale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class CustomerMergeService
{
    public function __construct(
        protected LoyaltyPointService $loyaltyService,
        protected OutboxService $outboxService
    ) {}

    /**
     * Gabungkan Pelanggan Duplikat (Atomic Customer Merge)
     */
    public function merge(
        int $tenantId,
        int $sourceCustomerId,
        int $targetCustomerId,
        string $reason,
        ?int $userId = null
    ): CustomerMergeLog {
        if ($sourceCustomerId === $targetCustomerId) {
            throw new InvalidArgumentException("Pelanggan sumber dan pelanggan target tidak boleh sama.");
        }

        return DB::transaction(function () use (
            $tenantId,
            $sourceCustomerId,
            $targetCustomerId,
            $reason,
            $userId
        ) {
            $source = Customer::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $sourceCustomerId)
                ->lockForUpdate()
                ->firstOrFail();

            $target = Customer::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $targetCustomerId)
                ->lockForUpdate()
                ->firstOrFail();

            if (!empty($source->merged_to_id)) {
                throw new RuntimeException("Pelanggan {$source->name} ({$source->customer_code}) sudah pernah digabungkan sebelumnya ke pelanggan lain.");
            }

            // 1. Pindahkan Riwayat Penjualan Kasir POS (Sales)
            $salesCount = Sale::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $source->id)
                ->update(['customer_id' => $target->id]);

            // 2. Gabungkan Poin Loyalitas & Pindahkan Riwayat Transaksi Poin
            $pointsMoved = 0.0;
            $sourceAccount = LoyaltyAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $source->id)
                ->lockForUpdate()
                ->first();

            $targetAccount = $this->loyaltyService->getOrCreateAccount($tenantId, $target->id);

            if ($sourceAccount && (float) $sourceAccount->current_points > 0) {
                $pointsMoved = (float) $sourceAccount->current_points;

                $targetAccount->update([
                    'current_points' => (float) $targetAccount->current_points + $pointsMoved,
                    'lifetime_points' => (float) $targetAccount->lifetime_points + (float) $sourceAccount->lifetime_points,
                    'redeemed_points' => (float) $targetAccount->redeemed_points + (float) $sourceAccount->redeemed_points,
                ]);

                $sourceAccount->update([
                    'current_points' => 0.0,
                ]);

                // Alihkan semua transaksi loyalty ke target customer & account
                LoyaltyTransaction::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('customer_id', $source->id)
                    ->update([
                        'customer_id' => $target->id,
                        'loyalty_account_id' => $targetAccount->id,
                    ]);
            }

            // 3. Pindahkan Akun Piutang / Rekening Pelanggan jika ada
            $accountsMoved = 0;
            if (DB::getSchemaBuilder()->hasTable('customer_accounts')) {
                $accountsMoved = DB::table('customer_accounts')
                    ->where('tenant_id', $tenantId)
                    ->where('customer_id', $source->id)
                    ->update(['customer_id' => $target->id]);
            }

            // 4. Nonaktifkan Pelanggan Sumber dan Tautkan ke Target
            $now = Carbon::now();
            $source->update([
                'is_active' => false,
                'merged_to_id' => $target->id,
                'merged_at' => $now,
                'merged_by' => $userId,
                'notes' => trim(($source->notes ? $source->notes . "\n" : '') . "Digabungkan ke pelanggan {$target->name} ({$target->customer_code}) pada " . $now->toDateTimeString() . ". Alasan: {$reason}"),
            ]);

            $details = [
                'sales_moved' => $salesCount,
                'loyalty_points_moved' => $pointsMoved,
                'accounts_moved' => $accountsMoved,
                'source_name' => $source->name,
                'source_code' => $source->customer_code,
                'source_phone' => $source->phone,
                'target_name' => $target->name,
                'target_code' => $target->customer_code,
            ];

            // 5. Simpan Catatan Audit Merge Log
            $mergeLog = CustomerMergeLog::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'source_customer_id' => $source->id,
                'target_customer_id' => $target->id,
                'reason' => $reason,
                'details' => $details,
                'merged_by' => $userId ?? 1,
                'merged_at' => $now,
            ]);

            // 6. Terbitkan Domain Event ke Outbox
            $envelope = EventEnvelope::create(
                eventType: 'crm.customer.merged',
                aggregateType: 'Customer',
                aggregateId: $target->id,
                tenantId: $tenantId,
                branchId: null,
                data: [
                    'merge_log_id' => $mergeLog->id,
                    'source_customer_id' => $source->id,
                    'target_customer_id' => $target->id,
                    'sales_moved' => $salesCount,
                    'loyalty_points_moved' => $pointsMoved,
                    'reason' => $reason,
                    'merged_at' => $now->toIso8601String(),
                ]
            );
            $this->outboxService->record($envelope);

            return $mergeLog->load(['sourceCustomer', 'targetCustomer']);
        });
    }

    /**
     * Dapatkan Riwayat Penggabungan untuk Customer
     */
    public function getMergeHistory(int $tenantId, ?int $customerId = null)
    {
        $query = CustomerMergeLog::withoutGlobalScopes()
            ->with(['sourceCustomer', 'targetCustomer', 'mergedByUser'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id');

        if ($customerId) {
            $query->where(function ($q) use ($customerId) {
                $q->where('source_customer_id', $customerId)
                    ->orWhere('target_customer_id', $customerId);
            });
        }

        return $query->paginate(20);
    }
}
