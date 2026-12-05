<?php

namespace App\Modules\Inventory\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Modules\Catalog\Domain\Models\ProductVariant;
use App\Modules\Finance\Application\Services\GeneralLedgerService;
use App\Modules\Finance\Domain\Models\AccountMapping;
use App\Modules\Inventory\Domain\Models\InventoryBalance;
use App\Modules\Inventory\Domain\Models\InventoryCostBalance;
use App\Modules\Inventory\Domain\Models\StockCount;
use App\Modules\Inventory\Domain\Models\StockCountAdjustment;
use App\Modules\Inventory\Domain\Models\StockCountItem;
use App\Modules\Inventory\Domain\Models\Warehouse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class StockOpnameService
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected OutboxService $outboxService,
        protected GeneralLedgerService $glService
    ) {}

    /**
     * Buka Sesi Stok Opname Baru (Freeze Snapshot Time Reconciliation)
     */
    public function createSession(
        int $tenantId,
        int $warehouseId,
        string $countType = 'full', // full, partial, cyclic
        ?string $scheduledDate = null,
        ?string $notes = null,
        ?int $userId = null,
        array $variantIds = [],
        bool $isBlindCount = false,
        ?int $categoryId = null
    ): StockCount {
        return DB::transaction(function () use (
            $tenantId,
            $warehouseId,
            $countType,
            $scheduledDate,
            $notes,
            $userId,
            $variantIds,
            $isBlindCount,
            $categoryId
        ) {
            $warehouse = Warehouse::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $warehouseId)
                ->firstOrFail();

            $date = $scheduledDate ? Carbon::parse($scheduledDate)->toDateString() : Carbon::today()->toDateString();
            $dateStr = Carbon::parse($date)->format('Ymd');

            $countNumber = $this->generateUniqueCountNumber($tenantId, $dateStr);

            // 1. Buat Header Sesi Stok Opname
            $stockCount = StockCount::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'warehouse_id' => $warehouseId,
                'count_number' => $countNumber,
                'count_type' => $countType,
                'is_blind_count' => $isBlindCount,
                'status' => 'in_progress',
                'scheduled_date' => $date,
                'snapshot_time' => now(),
                'notes' => $notes,
                'conducted_by_user_id' => $userId,
            ]);

            if (empty($variantIds) && $categoryId) {
                $variantIds = DB::table('product_variants as pv')
                    ->join('products as p', 'p.id', '=', 'pv.product_id')
                    ->where('pv.tenant_id', $tenantId)
                    ->where('p.product_category_id', $categoryId)
                    ->where('pv.is_active', true)
                    ->pluck('pv.id')
                    ->all();
            }

            // 2. Freeze Snapshot: Ambil saldo stok riil saat ini (system_qty)
            $balanceQuery = InventoryBalance::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('warehouse_id', $warehouseId);

            if (!empty($variantIds)) {
                $balanceQuery->whereIn('product_variant_id', $variantIds);
            }

            $balances = $balanceQuery->get();

            // Jika gudang belum memiliki saldo di inventory_balances, buat dari product_variants aktif
            if ($balances->isEmpty()) {
                $variantsQuery = ProductVariant::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true);

                if (!empty($variantIds)) {
                    $variantsQuery->whereIn('id', $variantIds);
                }

                $variants = $variantsQuery->get();

                foreach ($variants as $v) {
                    StockCountItem::withoutGlobalScopes()->create([
                        'tenant_id' => $tenantId,
                        'stock_count_id' => $stockCount->id,
                        'product_variant_id' => $v->id,
                        'warehouse_location_id' => null,
                        'system_qty' => 0.0,
                        'counted_qty' => 0.0,
                        'variance_qty' => 0.0,
                        'unit_cost' => 0.0,
                        'variance_cost' => 0.0,
                    ]);
                }
            } else {
                foreach ($balances as $bal) {
                    // INV-06: Dasar opname adalah stok fisik gudang (on_hand_qty), bukan available_qty
                    $systemQty = (float) $bal->on_hand_qty;

                    // Cari harga pokok dari inventory_cost_balances -> fallback inventory_cost_layers -> inventory_transactions
                    $unitCost = $this->resolveVariantUnitCost($tenantId, $warehouseId, (int) $bal->product_variant_id);

                    StockCountItem::withoutGlobalScopes()->create([
                        'tenant_id' => $tenantId,
                        'stock_count_id' => $stockCount->id,
                        'product_variant_id' => $bal->product_variant_id,
                        'warehouse_location_id' => null,
                        'system_qty' => $systemQty,
                        'counted_qty' => $isBlindCount ? 0.0 : $systemQty,
                        'variance_qty' => 0.0,
                        'unit_cost' => $unitCost,
                        'variance_cost' => 0.0,
                    ]);
                }
            }

            return $stockCount->load(['warehouse', 'items.variant.product']);
        });
    }

    /**
     * Simpan Hasil Lembar Hitung Fisik (Count Sheet Input)
     */
    public function updateCountItems(int $tenantId, int $stockCountId, array $items): StockCount
    {
        return DB::transaction(function () use ($tenantId, $stockCountId, $items) {
            $stockCount = StockCount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $stockCountId)
                ->firstOrFail();

            if (in_array($stockCount->status, ['adjusted', 'cancelled'], true)) {
                throw new RuntimeException("Sesi stok opname dengan status '{$stockCount->status}' tidak dapat diedit lagi.");
            }

            if (empty($items)) {
                throw new RuntimeException("Daftar item hasil hitung fisik tidak boleh kosong.");
            }

            $updatedCount = 0;
            foreach ($items as $itemInput) {
                $itemId = (int) ($itemInput['item_id'] ?? 0);
                $countedQty = (float) ($itemInput['counted_qty'] ?? -1);
                $notes = $itemInput['notes'] ?? null;

                if ($countedQty < 0) {
                    throw new RuntimeException("Jumlah hitung fisik untuk item #{$itemId} tidak boleh bernilai negatif.");
                }

                $countItem = StockCountItem::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('stock_count_id', $stockCount->id)
                    ->where('id', $itemId)
                    ->lockForUpdate()
                    ->first();

                if (!$countItem) {
                    throw new RuntimeException("Item stok opname #{$itemId} tidak ditemukan pada sesi {$stockCount->count_number}.");
                }

                $systemQty = (float) $countItem->system_qty;
                $varianceQty = round($countedQty - $systemQty, 6);
                $unitCost = (float) $countItem->unit_cost;
                $varianceCost = round($varianceQty * $unitCost, 4);

                $countItem->update([
                    'counted_qty' => $countedQty,
                    'variance_qty' => $varianceQty,
                    'variance_cost' => $varianceCost,
                    'notes' => $notes ?? $countItem->notes,
                ]);
                $updatedCount++;
            }

            if ($updatedCount !== count($items)) {
                throw new RuntimeException("Tidak semua item stok opname berhasil diperbarui.");
            }

            $stockCount->update([
                'status' => 'completed',
            ]);

            return $stockCount->load(['warehouse', 'items.variant.product']);
        });
    }

    /**
     * Persetujuan & Penyesuaian Variansi Stok Opname (Reconcile & Adjust Variance)
     */
    public function reconcileAndAdjust(int $tenantId, int $stockCountId, ?int $supervisorId = null): array
    {
        return DB::transaction(function () use ($tenantId, $stockCountId, $supervisorId) {
            $stockCount = StockCount::withoutGlobalScopes()
                ->with(['items.variant', 'warehouse'])
                ->where('tenant_id', $tenantId)
                ->where('id', $stockCountId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($stockCount->status === 'adjusted') {
                throw new RuntimeException("Sesi stok opname {$stockCount->count_number} sudah pernah disesuaikan (adjusted).");
            }

            $totalVarianceQty = 0.0;
            $totalVarianceCost = 0.0;
            $adjustedItemsCount = 0;

            // Generate nomor adjustment unik (tahan terhadap hapus/soft-delete)
            $dateStr = Carbon::today()->format('Ymd');
            $adjNumber = $this->generateUniqueAdjustmentNumber($tenantId, $dateStr);

            foreach ($stockCount->items as $item) {
                $varianceQty = (float) $item->variance_qty;
                if ($varianceQty != 0.0 && !$item->variant) {
                    throw new RuntimeException(
                        "Varian produk #{$item->product_variant_id} pada sesi {$stockCount->count_number} sudah tidak tersedia di katalog. Silakan buka sesi stok opname baru."
                    );
                }
                $unitCost = (float) $item->unit_cost;
                $totalVarianceQty += $varianceQty;
                $totalVarianceCost += (float) $item->variance_cost;

                if ($varianceQty > 0) {
                    // Fisik lebih (Surplus) -> Masukkan stok fisik
                    $this->inventoryService->recordStockIn(
                        tenantId: $tenantId,
                        warehouseId: $stockCount->warehouse_id,
                        productVariantId: $item->product_variant_id,
                        quantity: $varianceQty,
                        unitCost: $unitCost,
                        transactionType: 'stock_count_surplus',
                        referenceType: 'StockCount',
                        referenceId: $stockCount->id,
                        userId: $supervisorId,
                        notes: "Surplus Hasil Opname {$stockCount->count_number} ({$adjNumber})"
                    );
                    $adjustedItemsCount++;
                } elseif ($varianceQty < 0) {
                    // Fisik kurang (Shortage / Shrinkage / Kerusakan) -> Potong stok fisik
                    $this->inventoryService->recordStockOut(
                        tenantId: $tenantId,
                        warehouseId: $stockCount->warehouse_id,
                        productVariantId: $item->product_variant_id,
                        quantity: abs($varianceQty),
                        transactionType: 'stock_count_shrinkage',
                        referenceType: 'StockCount',
                        referenceId: $stockCount->id,
                        userId: $supervisorId,
                        notes: "Selisih Kurang Opname {$stockCount->count_number} ({$adjNumber})"
                    );
                    $adjustedItemsCount++;
                }
            }

            // Simpan Catatan Rekonsiliasi Penyesuaian
            $adjustment = StockCountAdjustment::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'stock_count_id' => $stockCount->id,
                'adjustment_number' => $adjNumber,
                'total_variance_qty' => $totalVarianceQty,
                'total_variance_cost' => $totalVarianceCost,
                'status' => 'posted',
                'approved_by_user_id' => $supervisorId,
            ]);

            // Update status sesi opname
            $stockCount->update([
                'status' => 'adjusted',
                'approved_by_user_id' => $supervisorId,
            ]);

            // Posting Jurnal Penyesuaian SAK EMKM Otomatis jika terdapat selisih nilai persediaan
            if (abs($totalVarianceCost) > 0.0001) {
                $mappings = AccountMapping::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->pluck('account_id', 'event_type')
                    ->toArray();

                $inventoryAccId = $mappings['inventory_asset'] ?? null;
                $expenseAccId = $mappings['operational_expense'] ?? ($mappings['inventory_cogs'] ?? null);
                $cogsOrGainAccId = $mappings['inventory_cogs'] ?? ($mappings['operational_expense'] ?? null);

                $absAmount = round(abs($totalVarianceCost), 2);
                if ($totalVarianceCost < 0 && $inventoryAccId && $expenseAccId) {
                    $this->glService->postJournal(
                        tenantId: $tenantId,
                        lines: [
                            [
                                'account_id' => $expenseAccId,
                                'debit' => $absAmount,
                                'credit' => 0.0,
                                'description' => "Beban Selisih/Penyusutan Stok Opname {$stockCount->count_number}",
                            ],
                            [
                                'account_id' => $inventoryAccId,
                                'debit' => 0.0,
                                'credit' => $absAmount,
                                'description' => "Pengurangan Persediaan Stok Opname {$stockCount->count_number}",
                            ],
                        ],
                        entryType: 'adjusting',
                        sourceType: 'inventory_adjustment',
                        sourceId: $stockCount->id,
                        referenceNumber: $adjNumber,
                        description: "Penyesuaian Shrinkage Stok Opname {$stockCount->count_number} ({$adjNumber})",
                        branchId: $stockCount->warehouse?->branch_id,
                        userId: $supervisorId
                    );
                } elseif ($totalVarianceCost > 0 && $inventoryAccId && $cogsOrGainAccId) {
                    $this->glService->postJournal(
                        tenantId: $tenantId,
                        lines: [
                            [
                                'account_id' => $inventoryAccId,
                                'debit' => $absAmount,
                                'credit' => 0.0,
                                'description' => "Penambahan Persediaan Surplus Opname {$stockCount->count_number}",
                            ],
                            [
                                'account_id' => $cogsOrGainAccId,
                                'debit' => 0.0,
                                'credit' => $absAmount,
                                'description' => "Koreksi Surplus Persediaan Opname {$stockCount->count_number}",
                            ],
                        ],
                        entryType: 'adjusting',
                        sourceType: 'inventory_adjustment',
                        sourceId: $stockCount->id,
                        referenceNumber: $adjNumber,
                        description: "Penyesuaian Surplus Stok Opname {$stockCount->count_number} ({$adjNumber})",
                        branchId: $stockCount->warehouse?->branch_id,
                        userId: $supervisorId
                    );
                }
            }

            // Rekam Event ke Transactional Outbox
            $envelope = EventEnvelope::create(
                eventType: 'inventory.stock_count.adjusted',
                aggregateType: 'StockCount',
                aggregateId: $stockCount->id,
                tenantId: $tenantId,
                branchId: null,
                data: [
                    'stock_count_id' => $stockCount->id,
                    'count_number' => $stockCount->count_number,
                    'adjustment_number' => $adjNumber,
                    'warehouse_id' => $stockCount->warehouse_id,
                    'total_variance_qty' => $totalVarianceQty,
                    'total_variance_cost' => $totalVarianceCost,
                    'adjusted_items_count' => $adjustedItemsCount,
                    'adjusted_at' => now()->toIso8601String(),
                ]
            );
            $this->outboxService->record($envelope);

            return [
                'stock_count' => $stockCount->load(['warehouse', 'items.variant.product', 'adjustment']),
                'adjustment' => $adjustment,
                'adjusted_items_count' => $adjustedItemsCount,
            ];
        });
    }

    /**
     * Daftar Sesi Stok Opname
     */
    public function getSessions(
        int $tenantId,
        ?int $warehouseId = null,
        ?string $status = null,
        int $perPage = 20,
        ?array $allowedWarehouseIds = null
    ): LengthAwarePaginator {
        $query = StockCount::withoutGlobalScopes()
            ->with(['warehouse', 'conductedBy', 'approvedBy', 'adjustment'])
            ->withCount('items')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id');

        if ($warehouseId) {
            $query->where('warehouse_id', $warehouseId);
        } elseif ($allowedWarehouseIds !== null) {
            if (empty($allowedWarehouseIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('warehouse_id', $allowedWarehouseIds);
            }
        }

        if ($status) {
            $query->where('status', $status);
        }

        return $query->paginate($perPage);
    }

    /**
     * Detail Sesi Stok Opname Lengkap
     */
    public function getSessionDetail(int $tenantId, int $stockCountId): StockCount
    {
        return StockCount::withoutGlobalScopes()
            ->with(['warehouse', 'items.variant.product', 'adjustment', 'conductedBy', 'approvedBy'])
            ->where('tenant_id', $tenantId)
            ->where('id', $stockCountId)
            ->firstOrFail();
    }

    private function generateUniqueCountNumber(int $tenantId, string $dateStr): string
    {
        $prefix = "SC-{$dateStr}-";
        $existing = DB::table('stock_counts')
            ->where('tenant_id', $tenantId)
            ->where('count_number', 'like', "{$prefix}%")
            ->pluck('count_number');

        $maxSeq = 0;
        foreach ($existing as $num) {
            $suffix = (int) substr((string) $num, strlen($prefix));
            if ($suffix > $maxSeq) {
                $maxSeq = $suffix;
            }
        }

        $seq = $maxSeq + 1;
        while (DB::table('stock_counts')->where('tenant_id', $tenantId)->where('count_number', sprintf('%s%04d', $prefix, $seq))->exists()) {
            $seq++;
        }

        return sprintf('%s%04d', $prefix, $seq);
    }

    private function generateUniqueAdjustmentNumber(int $tenantId, string $dateStr): string
    {
        $prefix = "ADJ-SC-{$dateStr}-";
        $existing = DB::table('stock_count_adjustments')
            ->where('tenant_id', $tenantId)
            ->where('adjustment_number', 'like', "{$prefix}%")
            ->pluck('adjustment_number');

        $maxSeq = 0;
        foreach ($existing as $num) {
            $suffix = (int) substr((string) $num, strlen($prefix));
            if ($suffix > $maxSeq) {
                $maxSeq = $suffix;
            }
        }

        $seq = $maxSeq + 1;
        while (DB::table('stock_count_adjustments')->where('tenant_id', $tenantId)->where('adjustment_number', sprintf('%s%04d', $prefix, $seq))->exists()) {
            $seq++;
        }

        return sprintf('%s%04d', $prefix, $seq);
    }

    private function resolveVariantUnitCost(int $tenantId, int $warehouseId, int $variantId): float
    {
        $costBal = InventoryCostBalance::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $variantId)
            ->first();

        if ($costBal && (float) $costBal->average_unit_cost > 0) {
            return (float) $costBal->average_unit_cost;
        }

        if (Schema::hasTable('inventory_fifo_layers')) {
            $layerCost = DB::table('inventory_fifo_layers')
                ->where('tenant_id', $tenantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $variantId)
                ->where('unit_cost', '>', 0)
                ->orderByDesc('id')
                ->value('unit_cost');

            if ($layerCost && (float) $layerCost > 0) {
                return (float) $layerCost;
            }
        }

        if (Schema::hasTable('inventory_transactions') && Schema::hasColumn('inventory_transactions', 'unit_cost')) {
            $trxCost = DB::table('inventory_transactions')
                ->where('tenant_id', $tenantId)
                ->where('product_variant_id', $variantId)
                ->where('unit_cost', '>', 0)
                ->orderByDesc('id')
                ->value('unit_cost');

            if ($trxCost && (float) $trxCost > 0) {
                return (float) $trxCost;
            }
        }

        if (Schema::hasTable('goods_receipt_items')) {
            $grCost = DB::table('goods_receipt_items')
                ->where('product_variant_id', $variantId)
                ->where('unit_cost', '>', 0)
                ->orderByDesc('id')
                ->value('unit_cost');

            if ($grCost && (float) $grCost > 0) {
                return (float) $grCost;
            }
        }

        return 0.0;
    }
}
