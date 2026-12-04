<?php

namespace App\Modules\Sales\Application\Services;

use App\Modules\Sales\Domain\Models\CashierShift;
use App\Modules\Sales\Domain\Models\CashMovement;
use App\Modules\Sales\Domain\Models\CashierShiftPayment;
use App\Modules\Sales\Domain\Models\PaymentMethod;
use App\Modules\Sales\Domain\Models\Sale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class CashierShiftService
{
    /**
     * Buka shift kasir baru.
     */
    public function openShift(
        int $tenantId,
        int $branchId,
        int $cashRegisterId,
        int $userId,
        ?int $terminalId = null,
        float $openingCash = 0.0,
        ?string $notes = null
    ): CashierShift {
        return DB::transaction(function () use (
            $tenantId,
            $branchId,
            $cashRegisterId,
            $userId,
            $terminalId,
            $openingCash,
            $notes
        ) {
            // POS-01: Kunci baris parent (cash_register & user) lebih dulu agar dua request openShift paralel
            // tetap terserialisasi meski belum ada baris cashier_shifts berstatus 'open'.
            $register = DB::table('cash_registers')
                ->where('id', $cashRegisterId)
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->lockForUpdate()
                ->first();

            if (!$register) {
                throw new RuntimeException('Laci/Register kasir tidak ditemukan pada cabang aktif.');
            }

            DB::table('users')
                ->where('id', $userId)
                ->lockForUpdate()
                ->first();

            // Cek apakah user atau register sudah memiliki shift yang berstatus 'open' dengan row lock
            $existingShift = CashierShift::where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('status', 'open')
                ->where(function ($q) use ($userId, $cashRegisterId) {
                    $q->where('user_id', $userId)
                      ->orWhere('cash_register_id', $cashRegisterId);
                })
                ->lockForUpdate()
                ->first();

            if ($existingShift) {
                if ($existingShift->user_id === $userId) {
                    throw new RuntimeException("Kasir sudah memiliki shift aktif (#{$existingShift->shift_number}).");
                }
                throw new RuntimeException("Laci/Register kasir sedang digunakan pada shift aktif (#{$existingShift->shift_number}).");
            }

            $dateStr = Carbon::now()->format('Ymd');
            $countToday = CashierShift::where('tenant_id', $tenantId)
                ->whereDate('opened_at', Carbon::today())
                ->count() + 1;

            $shiftNumber = sprintf('SHF-%s-%04d', $dateStr, $countToday);

            return CashierShift::create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'cash_register_id' => $cashRegisterId,
                'user_id' => $userId,
                'pos_terminal_id' => $terminalId,
                'shift_number' => $shiftNumber,
                'opened_at' => Carbon::now(),
                'opening_cash' => $openingCash,
                'expected_cash' => $openingCash,
                'actual_cash' => null,
                'cash_difference' => 0.0,
                'total_sales_amount' => 0.0,
                'total_refunds_amount' => 0.0,
                'status' => 'open',
                'notes' => $notes,
            ]);
        });
    }

    /**
     * Catat kas masuk / keluar (cash movement).
     */
    public function recordCashMovement(
        int $tenantId,
        int $shiftId,
        int $userId,
        string $type,
        float $amount,
        string $reason,
        ?string $notes = null
    ): CashMovement {
        if (!in_array($type, ['cash_in', 'cash_out'], true)) {
            throw new InvalidArgumentException("Tipe cash movement tidak valid: {$type}. Harus 'cash_in' atau 'cash_out'.");
        }

        if ($amount <= 0) {
            throw new InvalidArgumentException("Nominal cash movement harus lebih dari 0.");
        }

        return DB::transaction(function () use (
            $tenantId,
            $shiftId,
            $userId,
            $type,
            $amount,
            $reason,
            $notes
        ) {
            $shift = CashierShift::where('tenant_id', $tenantId)
                ->where('id', $shiftId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($shift->status !== 'open') {
                throw new RuntimeException("Shift kasir #{$shift->shift_number} sudah ditutup.");
            }

            $movement = CashMovement::create([
                'tenant_id' => $tenantId,
                'cashier_shift_id' => $shiftId,
                'user_id' => $userId,
                'type' => $type,
                'amount' => $amount,
                'reason' => $reason,
                'notes' => $notes,
                'movement_time' => Carbon::now(),
            ]);

            // Update expected cash
            if ($type === 'cash_in') {
                $shift->expected_cash = (float) $shift->expected_cash + $amount;
            } else {
                $shift->expected_cash = (float) $shift->expected_cash - $amount;
            }
            $shift->save();

            return $movement;
        });
    }

    /**
     * Tutup shift kasir dan rekonsiliasi kas.
     */
    public function closeShift(
        int $tenantId,
        int $shiftId,
        float $actualCash,
        ?string $notes = null
    ): CashierShift {
        return DB::transaction(function () use (
            $tenantId,
            $shiftId,
            $actualCash,
            $notes
        ) {
            $shift = CashierShift::where('tenant_id', $tenantId)
                ->where('id', $shiftId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($shift->status !== 'open') {
                throw new RuntimeException("Shift kasir #{$shift->shift_number} sudah tidak berstatus open.");
            }

            // Hitung mutasi kas masuk/keluar
            $cashInTotal = (float) CashMovement::where('tenant_id', $tenantId)
                ->where('cashier_shift_id', $shiftId)
                ->where('type', 'cash_in')
                ->sum('amount');

            $cashOutTotal = (float) CashMovement::where('tenant_id', $tenantId)
                ->where('cashier_shift_id', $shiftId)
                ->where('type', 'cash_out')
                ->sum('amount');

            // Hitung total penjualan tunai dan non-tunai di shift ini
            $sales = Sale::where('tenant_id', $tenantId)
                ->where('cashier_shift_id', $shiftId)
                ->where('status', 'completed')
                ->get();

            $totalSalesAmount = (float) $sales->sum('grand_total');

            // Hitung expected cash: opening + cash_sales + cash_in - cash_out
            // Ambil pembayaran tunai
            $cashPayments = DB::table('payment_allocations as pa')
                ->join('payments as p', 'pa.payment_id', '=', 'p.id')
                ->join('payment_methods as pm', 'p.payment_method_id', '=', 'pm.id')
                ->join('sales as s', 'pa.allocatable_id', '=', 's.id')
                ->where('pa.allocatable_type', 'sale')
                ->where('s.cashier_shift_id', $shiftId)
                ->where('pm.is_cash', true)
                ->where('p.status', 'completed')
                ->sum('pa.amount');

            $expectedCash = (float) $shift->opening_cash + (float) $cashPayments + $cashInTotal - $cashOutTotal;
            $cashDifference = $actualCash - $expectedCash;

            $shift->closed_at = Carbon::now();
            $shift->expected_cash = $expectedCash;
            $shift->actual_cash = $actualCash;
            $shift->cash_difference = $cashDifference;
            $shift->total_sales_amount = $totalSalesAmount;
            $shift->status = 'closed';
            if ($notes) {
                $shift->notes = $shift->notes ? $shift->notes . "\n" . $notes : $notes;
            }
            $shift->save();

            return $shift;
        });
    }

    /**
     * Dapatkan shift kasir yang sedang aktif untuk cabang dan kasir tertentu.
     */
    public function getCurrentShift(int $tenantId, int $branchId, int $userId): ?CashierShift
    {
        return CashierShift::where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('user_id', $userId)
            ->where('status', 'open')
            ->latest('opened_at')
            ->first();
    }
}
