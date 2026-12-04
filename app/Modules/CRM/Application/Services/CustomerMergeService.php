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

            // 2. Gabungkan SELURUH Akun Loyalitas & Pindahkan SELURUH Riwayat Transaksi Poin (meski saldo = 0 — CRM-03)
            $pointsMoved = 0.0;
            $sourceAccounts = LoyaltyAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $source->id)
                ->lockForUpdate()
                ->get();

            foreach ($sourceAccounts as $sourceAccount) {
                $targetAccount = LoyaltyAccount::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('customer_id', $target->id)
                    ->where('loyalty_program_id', $sourceAccount->loyalty_program_id)
                    ->lockForUpdate()
                    ->first();

                if (!$targetAccount) {
                    $targetAccount = LoyaltyAccount::withoutGlobalScopes()->create([
                        'tenant_id' => $tenantId,
                        'customer_id' => $target->id,
                        'loyalty_program_id' => $sourceAccount->loyalty_program_id,
                        'current_points' => 0.0,
                        'lifetime_points' => 0.0,
                        'redeemed_points' => 0.0,
                    ]);
                }

                $accPoints = (float) $sourceAccount->current_points;
                $pointsMoved += $accPoints;

                $targetAccount->update([
                    'current_points' => (float) $targetAccount->current_points + $accPoints,
                    'lifetime_points' => (float) $targetAccount->lifetime_points + (float) $sourceAccount->lifetime_points,
                    'redeemed_points' => (float) $targetAccount->redeemed_points + (float) $sourceAccount->redeemed_points,
                ]);

                $sourceAccount->update([
                    'current_points' => 0.0,
                    'lifetime_points' => 0.0,
                    'redeemed_points' => 0.0,
                ]);

                LoyaltyTransaction::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('customer_id', $source->id)
                    ->where('loyalty_account_id', $sourceAccount->id)
                    ->update([
                        'customer_id' => $target->id,
                        'loyalty_account_id' => $targetAccount->id,
                    ]);
            }

            // Pastikan seluruh transaksi loyalty tersisa milik source ikut berpindah ke target
            $defaultTargetAccount = $this->loyaltyService->getOrCreateAccount($tenantId, $target->id);
            LoyaltyTransaction::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $source->id)
                ->update([
                    'customer_id' => $target->id,
                    'loyalty_account_id' => $defaultTargetAccount->id,
                ]);

            // 3. Pindahkan Akun Piutang, Penerima Barang, dan Piutang Usaha Pelanggan (CRM-10)
            $accountsMoved = 0;
            if (DB::getSchemaBuilder()->hasTable('customer_accounts')) {
                $accountsMoved = DB::table('customer_accounts')
                    ->where('tenant_id', $tenantId)
                    ->where('customer_id', $source->id)
                    ->update(['customer_id' => $target->id]);
            }
            if (DB::getSchemaBuilder()->hasTable('customer_recipients')) {
                DB::table('customer_recipients')
                    ->where('tenant_id', $tenantId)
                    ->where('customer_id', $source->id)
                    ->update(['customer_id' => $target->id]);
            }
            if (DB::getSchemaBuilder()->hasTable('receivables')) {
                DB::table('receivables')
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
