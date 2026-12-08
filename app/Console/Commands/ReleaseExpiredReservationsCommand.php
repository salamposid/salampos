<?php

namespace App\Console\Commands;

use App\Modules\Inventory\Application\Services\InventoryService;
use App\Modules\Inventory\Domain\Models\InventoryReservation;
use App\Modules\Omnichannel\Domain\Models\SalesOrder;
use App\Modules\Omnichannel\Domain\Models\SalesOrderPaymentProof;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ReleaseExpiredReservationsCommand extends Command
{
    protected $signature = 'inventory:release-expired-reservations {--limit=200 : Maksimal pesanan/grup reservasi per eksekusi}';

    protected $description = 'Melepaskan reservasi stok kedaluwarsa dan membatalkan pesanan online pending yang melewati TTL';

    public function handle(InventoryService $inventoryService): int
    {
        if (!Schema::hasTable('inventory_reservations')) {
            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $now = now();

        $releasedCount = 0;
        $cancelledOrdersCount = 0;

        // 1. Proses reservasi omnichannel secara utuh per pesanan (reference_id) agar multi-item tidak terpotong --limit
        $expiredOrderRefs = InventoryReservation::withoutGlobalScopes()
            ->where('reservation_type', 'omnichannel')
            ->where('status', 'active')
            ->whereNotNull('reference_id')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('sales_orders')
                    ->whereColumn('sales_orders.id', 'inventory_reservations.reference_id')
                    ->whereColumn('sales_orders.tenant_id', 'inventory_reservations.tenant_id')
                    ->where(function ($sub) {
                        $sub->where('sales_orders.status', '!=', 'pending')
                            ->orWhereIn('sales_orders.payment_status', ['pending_verification', 'paid']);
                    });
            })
            ->select('tenant_id', 'reference_id')
            ->distinct()
            ->orderBy('reference_id')
            ->limit($limit)
            ->get();

        foreach ($expiredOrderRefs as $ref) {
            $tenantId = (int) $ref->tenant_id;
            $orderId = (int) $ref->reference_id;

            try {
                DB::transaction(function () use ($tenantId, $orderId, $inventoryService, &$releasedCount, &$cancelledOrdersCount) {
                    $order = Schema::hasTable('sales_orders')
                        ? SalesOrder::withoutGlobalScopes()
                            ->where('tenant_id', $tenantId)
                            ->where('id', $orderId)
                            ->lockForUpdate()
                            ->first()
                        : null;

                    if ($order) {
                        // Jangan sentuh pesanan yang sudah dikonfirmasi/diproses/selesai
                        if ($order->status !== 'pending') {
                            if ($order->status === 'cancelled') {
                                $staleIds = InventoryReservation::withoutGlobalScopes()
                                    ->where('tenant_id', $tenantId)
                                    ->where('reservation_type', 'omnichannel')
                                    ->where('reference_id', $orderId)
                                    ->where('status', 'active')
                                    ->pluck('id');
                                foreach ($staleIds as $resId) {
                                    $inventoryService->releaseReservation($tenantId, (int) $resId);
                                    $releasedCount++;
                                }
                            }
                            return;
                        }

                        // OP-HIGH-01: Lindungi pesanan yang sedang menunggu verifikasi bukti bayar atau sudah lunas
                        if (in_array($order->payment_status, ['pending_verification', 'paid'], true)) {
                            return;
                        }

                        if (Schema::hasTable('sales_order_payment_proofs')) {
                            $hasPendingProof = SalesOrderPaymentProof::withoutGlobalScopes()
                                ->where('tenant_id', $tenantId)
                                ->where('sales_order_id', $orderId)
                                ->where('verification_status', 'pending')
                                ->exists();
                            if ($hasPendingProof) {
                                return;
                            }
                        }
                    }

                    // Lepas seluruh reservasi aktif milik pesanan ini secara atomik & utuh
                    $activeReservations = InventoryReservation::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->where('reservation_type', 'omnichannel')
                        ->where('reference_id', $orderId)
                        ->where('status', 'active')
                        ->lockForUpdate()
                        ->get(['id']);

                    if ($activeReservations->isEmpty()) {
                        return;
                    }

                    foreach ($activeReservations as $res) {
                        $inventoryService->releaseReservation($tenantId, (int) $res->id);
                        $releasedCount++;
                    }

                    if ($order && $order->status === 'pending') {
                        $order->status = 'cancelled';
                        $order->save();
                        $cancelledOrdersCount++;
                    }
                }, 5);
            } catch (\Throwable $e) {
                Log::warning('Failed to release expired omnichannel order reservations', [
                    'order_id' => $orderId,
                    'tenant_id' => $tenantId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // 2. Proses reservasi non-omnichannel yang kedaluwarsa
        $otherExpired = InventoryReservation::withoutGlobalScopes()
            ->where(function ($q) {
                $q->where('reservation_type', '!=', 'omnichannel')
                    ->orWhereNull('reference_id');
            })
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'tenant_id']);

        foreach ($otherExpired as $res) {
            try {
                DB::transaction(function () use ($res, $inventoryService, &$releasedCount) {
                    $inventoryService->releaseReservation((int) $res->tenant_id, (int) $res->id);
                    $releasedCount++;
                }, 5);
            } catch (\Throwable $e) {
                Log::warning('Failed to release expired inventory reservation', [
                    'reservation_id' => $res->id,
                    'tenant_id' => $res->tenant_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($releasedCount > 0) {
            Log::info('Released expired inventory reservations', [
                'released_reservations' => $releasedCount,
                'cancelled_orders' => $cancelledOrdersCount,
            ]);
        }

        $this->info(sprintf(
            'Reservasi kedaluwarsa dilepaskan: %d reservasi, %d pesanan pending dibatalkan.',
            $releasedCount,
            $cancelledOrdersCount
        ));

        return self::SUCCESS;
    }
}
