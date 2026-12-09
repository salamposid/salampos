<?php

namespace App\Modules\Sales\Application\Services;

use App\Models\User;
use App\Modules\Sales\Domain\Models\ApprovalRequest;
use App\Modules\Tax\Domain\Models\DiscountApprovalRule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DiscountApprovalService
{
    /**
     * Periksa apakah diskon kasir melebihi ambang batas wewenang kasir
     */
    public function checkRequiresApproval(
        int $tenantId,
        ?int $branchId,
        string $discountType,
        float $discountValue,
        float $subtotal
    ): array {
        $rules = DiscountApprovalRule::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get();

        foreach ($rules as $rule) {
            if ($rule->threshold_type === 'percentage') {
                $requestedPercent = $discountType === 'percent'
                    ? $discountValue
                    : ($subtotal > 0 ? ($discountValue / $subtotal) * 100 : 0);

                if ($requestedPercent > (float) $rule->threshold_value) {
                    return [
                        'requires_approval' => true,
                        'rule_type' => 'percentage',
                        'threshold' => (float) $rule->threshold_value,
                        'requested_value' => round($requestedPercent, 2),
                        'message' => sprintf(
                            'Diskon %.1f%% melebihi batas wewenang kasir (Maks: %.1f%%). Diperlukan otorisasi PIN Supervisor.',
                            $requestedPercent,
                            (float) $rule->threshold_value
                        ),
                    ];
                }
            } elseif ($rule->threshold_type === 'amount') {
                $requestedAmount = $discountType === 'amount'
                    ? $discountValue
                    : ($subtotal * $discountValue) / 100;

                if ($requestedAmount > (float) $rule->threshold_value) {
                    return [
                        'requires_approval' => true,
                        'rule_type' => 'amount',
                        'threshold' => (float) $rule->threshold_value,
                        'requested_value' => round($requestedAmount, 2),
                        'message' => sprintf(
                            'Diskon nominal Rp %s melebihi batas wewenang kasir (Maks: Rp %s). Diperlukan otorisasi PIN Supervisor.',
                            number_format($requestedAmount, 0, ',', '.'),
                            number_format((float) $rule->threshold_value, 0, ',', '.')
                        ),
                    ];
                }
            }
        }

        return [
            'requires_approval' => false,
            'message' => 'Diskon berada dalam batas wewenang kasir.',
        ];
    }

    /**
     * Verifikasi Kredensial / PIN Supervisor untuk Otorisasi Cepat di Kasir
     */
    public function verifySupervisorAuth(int $tenantId, string $pinOrPassword): array
    {
        $pinOrPassword = trim($pinOrPassword);

        // Hanya kredensial supervisor/owner/admin yang menjadi anggota AKTIF tenant ini
        // yang boleh mengesahkan diskon. Tidak ada PIN default lintas tenant.
        $supervisors = User::query()
            ->whereIn('role', ['owner', 'admin', 'supervisor'])
            ->where('status', 'active')
            ->whereIn('id', DB::table('tenant_users')
                ->select('user_id')
                ->where('tenant_id', $tenantId)
                ->where('membership_status', 'active'))
            ->orderByRaw("CASE role WHEN 'owner' THEN 0 WHEN 'admin' THEN 1 ELSE 2 END")
            ->get();

        if ($pinOrPassword !== '') {
            foreach ($supervisors as $supervisor) {
                if (Hash::check($pinOrPassword, (string) $supervisor->password)) {
                    return [
                        'authorized' => true,
                        'supervisor_id' => $supervisor->id,
                        'supervisor_name' => $supervisor->name,
                    ];
                }
            }
        }

        return [
            'authorized' => false,
            'message' => 'PIN / Kredensial Supervisor tidak valid.',
        ];
    }

    /**
     * Catat Pengajuan Approval ke Database
     */
    public function recordApprovalRequest(
        int $tenantId,
        ?int $branchId,
        int $requestedBy,
        string $actionRequested,
        float $thresholdAmount,
        string $reason,
        string $status = 'approved',
        ?int $respondedBy = null,
        string $sourceType = 'discount'
    ): ApprovalRequest {
        $dateStr = Carbon::now()->format('Ymd');
        $countToday = ApprovalRequest::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereDate('created_at', Carbon::today())
            ->count() + 1;
        $requestNumber = sprintf('APR-%s-%04d', $dateStr, $countToday);

        return ApprovalRequest::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'request_number' => $requestNumber,
            'source_type' => $sourceType,
            'action_requested' => $actionRequested,
            'threshold_amount' => $thresholdAmount,
            'reason' => $reason,
            'status' => $status,
            'requested_by' => $requestedBy,
            'responded_by' => $respondedBy ?? $requestedBy,
            'responded_at' => now(),
        ]);
    }
}
