<?php

namespace App\Modules\CRM\Application\Services;

use App\Modules\CRM\Domain\Models\Customer;
use App\Modules\CRM\Domain\Models\LoyaltyAccount;
use App\Modules\CRM\Domain\Models\LoyaltyProgram;
use App\Modules\CRM\Domain\Models\LoyaltyTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class LoyaltyPointService
{
    /**
     * Dapatkan Program Loyalty Aktif Tenant (Auto-Seed Default jika belum ada)
     */
    public function getActiveProgram(int $tenantId): LoyaltyProgram
    {
        $program = LoyaltyProgram::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->first();

        if (!$program) {
            $program = LoyaltyProgram::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'program_name' => 'Program Poin Pelanggan SalamPOS',
                'points_per_amount' => 10000.0, // Rp 10.000 = 1 Poin
                'minimum_transaction' => 0.0,
                'redemption_value' => 100.0,    // 1 Poin = Rp 100
                'expiry_days' => 365,
                'is_active' => true,
            ]);
        }

        return $program;
    }

    /**
     * Dapatkan atau Buat Akun Loyalty Customer
     */
    public function getOrCreateAccount(int $tenantId, int $customerId): LoyaltyAccount
    {
        $program = $this->getActiveProgram($tenantId);

        $account = LoyaltyAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->where('loyalty_program_id', $program->id)
            ->first();

        if (!$account) {
            $account = LoyaltyAccount::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'customer_id' => $customerId,
                'loyalty_program_id' => $program->id,
                'current_points' => 0.0,
                'lifetime_points' => 0.0,
                'redeemed_points' => 0.0,
            ]);
        }

        return $account;
    }

    /**
     * Peroleh Poin Baru dari Pembelanjaan (Earn Points)
     */
    public function earnPoints(int $tenantId, int $customerId, float $eligibleAmount, int|string $saleId): ?LoyaltyTransaction
    {
        return DB::transaction(function () use ($tenantId, $customerId, $eligibleAmount, $saleId) {
            $program = $this->getActiveProgram($tenantId);

            if ($eligibleAmount < (float) $program->minimum_transaction) {
                return null;
            }

            $pointsPerAmount = (float) $program->points_per_amount;
            if ($pointsPerAmount <= 0) {
                return null;
            }

            // Kunci akun loyalty lebih dulu agar pengecekan idempotensi (CRM-02) & batas harian (CRM-08) aman dari race condition
            $account = LoyaltyAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $customerId)
                ->where('loyalty_program_id', $program->id)
                ->lockForUpdate()
                ->first();

            if (!$account) {
                $account = $this->getOrCreateAccount($tenantId, $customerId);
                $account = LoyaltyAccount::withoutGlobalScopes()
                    ->where('id', $account->id)
                    ->lockForUpdate()
                    ->first();
            }

            // CRM-02: Idempotency check per (tenant_id, source_type='Sale', source_id, transaction_type='earn')
            $existingEarn = LoyaltyTransaction::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('source_type', 'Sale')
                ->where('source_id', (int) $saleId)
                ->where('transaction_type', 'earn')
                ->first();
            if ($existingEarn) {
                return $existingEarn;
            }

            // Anti-fraud: Batas maksimal transaksi perolehan poin per hari per member (terkunci di bawah lock akun — CRM-08)
            $maxPerDay = $this->resolveMaxTransactionsPerDay($tenantId);
            if ($maxPerDay > 0) {
                $todayEarnCount = LoyaltyTransaction::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('customer_id', $customerId)
                    ->where('transaction_type', 'earn')
                    ->where('created_at', '>=', Carbon::today())
                    ->count();

                if ($todayEarnCount >= $maxPerDay) {
                    return null;
                }
            }

            $basePoints = floor($eligibleAmount / $pointsPerAmount);
            if ($basePoints <= 0) {
                return null;
            }

            $multiplier = $this->resolveCustomerPointMultiplier($tenantId, $customerId);
            $earnedPoints = floor($basePoints * $multiplier);
            if ($earnedPoints <= 0) {
                return null;
            }

            $newCurrent = (float) $account->current_points + $earnedPoints;
            $newLifetime = (float) $account->lifetime_points + $earnedPoints;

            $account->update([
                'current_points' => $newCurrent,
                'lifetime_points' => $newLifetime,
            ]);

            $expiresAt = $program->expiry_days > 0 ? Carbon::now()->addDays($program->expiry_days) : null;

            return LoyaltyTransaction::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'loyalty_account_id' => $account->id,
                'customer_id' => $customerId,
                'loyalty_program_id' => $program->id,
                'source_type' => 'Sale',
                'source_id' => (int) $saleId,
                'transaction_type' => 'earn',
                'points' => $earnedPoints,
                'balance_after' => $newCurrent,
                'expires_at' => $expiresAt,
                'created_at' => Carbon::now(),
            ]);
        });
    }

    /**
     * Balikkan poin loyalitas (perolehan maupun penukaran) saat transaksi di-void.
     */
    public function reversePointsForVoidedSale(int $tenantId, int $customerId, int $saleId): void
    {
        if ($customerId <= 0 || $saleId <= 0) {
            return;
        }

        DB::transaction(function () use ($tenantId, $customerId, $saleId) {
            $alreadyReversed = LoyaltyTransaction::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $customerId)
                ->where('source_type', 'SaleVoid')
                ->where('source_id', $saleId)
                ->exists();

            if ($alreadyReversed) {
                return;
            }

            $originalTx = LoyaltyTransaction::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $customerId)
                ->where('source_type', 'Sale')
                ->where('source_id', $saleId)
                ->whereIn('transaction_type', ['earn', 'redeem'])
                ->get();

            if ($originalTx->isEmpty()) {
                return;
            }

            $account = LoyaltyAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $customerId)
                ->lockForUpdate()
                ->first();

            if (!$account) {
                return;
            }

            $currentPoints = (float) $account->current_points;
            $lifetimePoints = (float) $account->lifetime_points;
            $netDelta = 0.0;
            $lifetimeDelta = 0.0;
            $programId = (int) ($originalTx->first()->loyalty_program_id ?? $account->loyalty_program_id);

            foreach ($originalTx as $tx) {
                $pts = (float) $tx->points;
                if ($tx->transaction_type === 'earn' && $pts > 0) {
                    $netDelta -= $pts;
                    $lifetimeDelta -= $pts;
                } elseif ($tx->transaction_type === 'redeem' && $pts < 0) {
                    $netDelta += abs($pts);
                }
            }

            $newCurrent = max(0.0, round($currentPoints + $netDelta, 2));
            $newLifetime = max(0.0, round($lifetimePoints + $lifetimeDelta, 2));

            $account->update([
                'current_points' => $newCurrent,
                'lifetime_points' => $newLifetime,
            ]);

            if (abs($netDelta) > 0.0001) {
                LoyaltyTransaction::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'loyalty_account_id' => $account->id,
                    'customer_id' => $customerId,
                    'loyalty_program_id' => $programId,
                    'source_type' => 'SaleVoid',
                    'source_id' => $saleId,
                    'transaction_type' => $netDelta < 0 ? 'earn_reversal' : 'manual_adjustment',
                    'points' => round($netDelta, 2),
                    'balance_after' => $newCurrent,
                    'created_at' => Carbon::now(),
                ]);
            }
        });
    }

    /**
     * Tukarkan Poin Menjadi Potongan Belanja (Redeem Points)
     */
    public function redeemPoints(int $tenantId, int $customerId, float $pointsToRedeem, int|string $saleId): array
    {
        if ($pointsToRedeem <= 0) {
            throw new InvalidArgumentException("Jumlah poin yang ditukarkan harus lebih dari 0.");
        }

        return DB::transaction(function () use ($tenantId, $customerId, $pointsToRedeem, $saleId) {
            $program = $this->getActiveProgram($tenantId);

            $account = LoyaltyAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $customerId)
                ->where('loyalty_program_id', $program->id)
                ->lockForUpdate()
                ->first();

            if (!$account) {
                $account = $this->getOrCreateAccount($tenantId, $customerId);
            }

            // CRM-02: Idempotency check agar penukaran poin untuk transaksi penjualan yang sama tidak memotong 2x
            $existingRedeem = LoyaltyTransaction::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('source_type', 'Sale')
                ->where('source_id', (int) $saleId)
                ->where('transaction_type', 'redeem')
                ->first();
            if ($existingRedeem) {
                $redeemedAmt = abs((float) $existingRedeem->points);
                return [
                    'points_redeemed' => $redeemedAmt,
                    'discount_amount' => round($redeemedAmt * (float) $program->redemption_value, 2),
                    'balance_after' => (float) $existingRedeem->balance_after,
                    'transaction_id' => $existingRedeem->id,
                ];
            }

            $currentPoints = (float) $account->current_points;
            if ($currentPoints < $pointsToRedeem) {
                throw new RuntimeException("Saldo poin pelanggan tidak mencukupi (Tersedia: {$currentPoints}, Diminta: {$pointsToRedeem}).");
            }

            $redemptionValue = (float) $program->redemption_value;
            $discountAmount = round($pointsToRedeem * $redemptionValue, 2);

            $newCurrent = $currentPoints - $pointsToRedeem;
            $newRedeemed = (float) $account->redeemed_points + $pointsToRedeem;

            $account->update([
                'current_points' => $newCurrent,
                'redeemed_points' => $newRedeemed,
            ]);

            $tx = LoyaltyTransaction::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'loyalty_account_id' => $account->id,
                'customer_id' => $customerId,
                'loyalty_program_id' => $program->id,
                'source_type' => 'Sale',
                'source_id' => (int) $saleId,
                'transaction_type' => 'redeem',
                'points' => -$pointsToRedeem,
                'balance_after' => $newCurrent,
                'expires_at' => null,
                'created_at' => Carbon::now(),
            ]);

            return [
                'points_redeemed' => $pointsToRedeem,
                'discount_amount' => $discountAmount,
                'balance_after' => $newCurrent,
                'transaction_id' => $tx->id,
            ];
        });
    }

    /**
     * Dapatkan Ringkasan Saldo dan Program Loyalty Customer
     */
    public function getCustomerLoyaltyInfo(int $tenantId, int $customerId): array
    {
        $program = $this->getActiveProgram($tenantId);
        $account = $this->getOrCreateAccount($tenantId, $customerId);

        $recentTransactions = LoyaltyTransaction::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $currentPoints = (float) $account->current_points;
        $redemptionValue = (float) $program->redemption_value;
        $pointRupiahValue = round($currentPoints * $redemptionValue, 2);

        return [
            'program_name' => $program->program_name,
            'current_points' => $currentPoints,
            'lifetime_points' => (float) $account->lifetime_points,
            'redeemed_points' => (float) $account->redeemed_points,
            'redemption_value_per_point' => $redemptionValue,
            'point_rupiah_value' => $pointRupiahValue,
            'points_per_amount' => (float) $program->points_per_amount,
            'recent_transactions' => $recentTransactions,
        ];
    }

    /**
     * Ambil pengali poin berdasarkan tier pelanggan dari tenant_settings
     */
    protected function resolveCustomerPointMultiplier(int $tenantId, int $customerId): float
    {
        $row = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'crm_loyalty_settings')
            ->first();

        if (!$row || empty($row->setting_value)) {
            return 1.0;
        }

        $settings = json_decode((string) $row->setting_value, true);
        if (!is_array($settings) || empty($settings['tiers']) || !is_array($settings['tiers'])) {
            return 1.0;
        }

        $customer = Customer::withoutGlobalScopes()
            ->with('groups:id,group_name')
            ->where('tenant_id', $tenantId)
            ->where('id', $customerId)
            ->first();

        $tierName = 'Reguler';
        if ($customer) {
            if ($customer->customer_type === 'business') {
                $tierName = 'Reseller';
            } elseif ($customer->groups && $customer->groups->isNotEmpty()) {
                $tierName = (string) $customer->groups->first()->group_name;
            }
        }

        foreach ($settings['tiers'] as $tier) {
            if (strcasecmp((string) ($tier['name'] ?? ''), $tierName) === 0) {
                return max(0.1, (float) ($tier['pointMultiplier'] ?? 1.0));
            }
        }

        return 1.0;
    }

    /**
     * Ambil batas maksimal transaksi perolehan poin per hari per member (0 = bebas)
     */
    protected function resolveMaxTransactionsPerDay(int $tenantId): int
    {
        $row = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'crm_loyalty_settings')
            ->first();

        if (!$row || empty($row->setting_value)) {
            return 0;
        }

        $settings = json_decode((string) $row->setting_value, true);
        if (!is_array($settings) || !isset($settings['maxMemberTransactionsPerDay'])) {
            return 0;
        }

        return max(0, (int) $settings['maxMemberTransactionsPerDay']);
    }
}
