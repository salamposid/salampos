<?php

namespace App\Console\Commands;

use App\Modules\Inventory\Application\Services\InventoryService;
use App\Modules\Inventory\Domain\Models\InventoryReservation;
use App\Modules\Omnichannel\Domain\Models\SalesOrder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ReleaseExpiredReservationsCommand extends Command
{
    protected $signature = 'inventory:release-expired-reservations {--limit=200 : Maksimal reservasi per eksekusi}';

    protected $description = 'Melepaskan reservasi stok kedaluwarsa dan membatalkan pesanan online pending yang melewati TTL';

    public function handle(InventoryService $inventoryService): int
    {
        if (!Schema::hasTable('inventory_reservations')) {
            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $expired = InventoryReservation::withoutGlobalScopes()
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'tenant_id', 'reservation_type', 'reference_id']);

        $releasedCount = 0;
        $cancelledOrders = [];

        foreach ($expired as $res) {
            try {
                DB::transaction(function () use ($res, $inventoryService, &$releasedCount, &$cancelledOrders) {
                    $inventoryService->releaseReservation((int) $res->tenant_id, (int) $res->id);
                    $releasedCount++;

                    if ($res->reservation_type === 'omnichannel' && $res->reference_id) {
                        $orderKey = "{$res->tenant_id}:{$res->reference_id}";
                        if (!isset($cancelledOrders[$orderKey]) && Schema::hasTable('sales_orders')) {
                            $updated = SalesOrder::withoutGlobalScopes()
                                ->where('tenant_id', $res->tenant_id)
                                ->where('id', $res->reference_id)
                                ->where('status', 'pending')
                                ->update([
                                    'status' => 'cancelled',
                                    'updated_at' => now(),
                                ]);
                            if ($updated > 0) {
                                $cancelledOrders[$orderKey] = true;
                            }
                        }
                    }
                });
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
                'cancelled_orders' => count($cancelledOrders),
            ]);
        }

        $this->info(sprintf(
            'Reservasi kedaluwarsa dilepaskan: %d reservasi, %d pesanan pending dibatalkan.',
            $releasedCount,
            count($cancelledOrders)
        ));

        return self::SUCCESS;
    }
}
