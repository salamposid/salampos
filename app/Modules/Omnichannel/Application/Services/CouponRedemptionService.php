<?php

namespace App\Modules\Omnichannel\Application\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class CouponRedemptionService
{
    /**
     * Validasi kuota & catat penggunaan kupon secara atomik dengan row-level locking (CRM-05).
     * Mencegah race condition saat dua checkout bersamaan menggunakan kupon yang sama.
     *
     * @return array{coupon_id: int, promotion_id: int, usage_id: int, current_usage_count: int}
     */
    public function redeemAtomic(
        int $tenantId,
        string $couponCode,
        float $discountAmount,
        ?int $customerId = null,
        ?int $saleId = null
    ): array {
        $normalizedCode = trim($couponCode);
        if ($normalizedCode === '') {
            throw new RuntimeException('Kode kupon tidak boleh kosong.');
        }

        return DB::transaction(function () use ($tenantId, $normalizedCode, $discountAmount, $customerId, $saleId) {
            $coupon = DB::table('coupons')
                ->where('tenant_id', $tenantId)
                ->where('code', $normalizedCode)
                ->lockForUpdate()
                ->first();

            if (!$coupon || !$coupon->is_active) {
                throw new RuntimeException('Kupon tidak ditemukan atau sudah tidak aktif.');
            }

            if ($coupon->usage_limit_total !== null && (int) $coupon->current_usage_count >= (int) $coupon->usage_limit_total) {
                throw new RuntimeException('Kuota penggunaan kupon telah habis.');
            }

            if ($customerId !== null && $coupon->usage_limit_per_customer !== null) {
                $customerUsages = DB::table('promotion_usages')
                    ->where('tenant_id', $tenantId)
                    ->where('coupon_id', $coupon->id)
                    ->where('customer_id', $customerId)
                    ->count();

                if ($customerUsages >= (int) $coupon->usage_limit_per_customer) {
                    throw new RuntimeException('Batas penggunaan kupon untuk pelanggan ini telah tercapai.');
                }
            }

            $newUsageCount = (int) $coupon->current_usage_count + 1;
            DB::table('coupons')
                ->where('id', $coupon->id)
                ->update([
                    'current_usage_count' => $newUsageCount,
                    'updated_at' => now(),
                ]);

            $usageId = DB::table('promotion_usages')->insertGetId([
                'tenant_id' => $tenantId,
                'promotion_id' => (int) $coupon->promotion_id,
                'coupon_id' => (int) $coupon->id,
                'customer_id' => $customerId,
                'sale_id' => $saleId,
                'discount_amount' => round(max(0.0, $discountAmount), 4),
                'used_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [
                'coupon_id' => (int) $coupon->id,
                'promotion_id' => (int) $coupon->promotion_id,
                'usage_id' => (int) $usageId,
                'current_usage_count' => $newUsageCount,
            ];
        });
    }
}
