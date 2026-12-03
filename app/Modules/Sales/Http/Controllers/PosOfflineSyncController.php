<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PosOfflineSyncController
{
    public function __construct(
        protected OutboxService $outboxService
    ) {}

    /**
     * Batch Sync Penjualan Kasir Offline
     * POST /api/v2/pos/sync/batch
     */
    public function syncBatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'batch_id' => ['required', 'string'],
            'device_id' => ['nullable', 'string'],
            'transactions' => ['required', 'array'],
            'transactions.*.offline_sale_uuid' => ['required', 'string'],
            'transactions.*.grand_total' => ['required', 'numeric'],
            'transactions.*.items' => ['required', 'array'],
        ]);

        $user = $request->user();
        $tenantId = (int) ($request->user()?->tenant_id ?? $request->header('X-Tenant-ID') ?? 1);
        $branchId = (int) ($request->header('X-Branch-ID') ?? 1);
        $deviceId = $validated['device_id'] ?? $request->header('X-Device-ID') ?? 'terminal-default';

        // 1. Resolusi atau buat POS Terminal
        $terminal = DB::table('pos_terminals')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('terminal_code', $deviceId)
            ->first();

        if (!$terminal) {
            $terminalId = DB::table('pos_terminals')->insertGetId([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'terminal_code' => $deviceId,
                'terminal_name' => 'Terminal ' . $deviceId,
                'device_identifier' => $deviceId,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $terminalId = $terminal->id;
        }

        // 2. Resolusi Warehouse Cabang
        $warehouse = DB::table('warehouses')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('status', 'active')
            ->orderByDesc('is_default')
            ->first();

        if (!$warehouse) {
            // Buat default warehouse jika belum ada
            $warehouseId = DB::table('warehouses')->insertGetId([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'warehouse_code' => 'WH-' . $branchId . '-MAIN',
                'name' => 'Gudang Utama Toko',
                'warehouse_type' => 'sales',
                'is_default' => true,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $warehouseId = $warehouse->id;
        }

        $batchUuid = Str::isUuid($validated['batch_id']) ? $validated['batch_id'] : (string) Str::uuid();

        // 3. Buat Record Batch Sync
        $batchId = DB::table('offline_sync_batches')->insertGetId([
            'tenant_id' => $tenantId,
            'pos_terminal_id' => $terminalId,
            'batch_uuid' => $batchUuid,
            'total_records' => count($validated['transactions']),
            'processed_records' => 0,
            'failed_records' => 0,
            'status' => 'processing',
            'synced_by_user_id' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $processedCount = 0;
        $failedCount = 0;
        $syncedSaleIds = [];

        foreach ($validated['transactions'] as $tx) {
            $saleUuid = $tx['offline_sale_uuid'];
            $itemUuid = Str::isUuid($saleUuid) ? $saleUuid : (string) Str::uuid();

            DB::beginTransaction();
            try {
                // Simpan item sync
                $syncItemId = DB::table('offline_sync_items')->insertGetId([
                    'tenant_id' => $tenantId,
                    'offline_sync_batch_id' => $batchId,
                    'item_uuid' => $itemUuid,
                    'entity_type' => 'sale',
                    'status' => 'processing',
                    'payload' => json_encode($tx, JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Cek idempotency: apakah transaksi ini sudah pernah tersimpan sebelumnya
                $existingSale = DB::table('sales')
                    ->where('tenant_id', $tenantId)
                    ->where('offline_sale_uuid', $itemUuid)
                    ->first();

                if ($existingSale) {
                    $saleId = $existingSale->id;
                } else {
                    $invoiceNumber = $tx['sale_number'] ?? ('INV-' . date('Ymd') . '-' . strtoupper(Str::random(6)));

                    // Simpan data master sale
                    $saleId = DB::table('sales')->insertGetId([
                        'tenant_id' => $tenantId,
                        'branch_id' => $branchId,
                        'warehouse_id' => $warehouseId,
                        'pos_terminal_id' => $terminalId,
                        'cashier_shift_id' => $tx['cashier_shift_id'] ?? null,
                        'customer_id' => $tx['customer_id'] ?? null,
                        'user_id' => $user->id,
                        'invoice_number' => $invoiceNumber,
                        'offline_sale_uuid' => $itemUuid,
                        'sale_date' => $tx['created_at'] ?? now(),
                        'order_type' => 'pos',
                        'subtotal' => $tx['subtotal'] ?? $tx['grand_total'],
                        'discount_amount' => $tx['discount_amount'] ?? 0,
                        'tax_amount' => $tx['tax_amount'] ?? 0,
                        'additional_charges_amount' => 0,
                        'rounding_amount' => 0,
                        'grand_total' => $tx['grand_total'],
                        'paid_amount' => $tx['paid_amount'] ?? $tx['grand_total'],
                        'change_amount' => $tx['change_amount'] ?? 0,
                        'payment_status' => 'paid',
                        'status' => 'completed',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    // Simpan item baris penjualan
                    foreach ($tx['items'] as $item) {
                        $qty = (float) ($item['quantity'] ?? 1);
                        $unitPrice = (float) ($item['unit_price'] ?? 0);
                        $subtotal = (float) ($item['subtotal'] ?? ($qty * $unitPrice));

                        DB::table('sale_items')->insert([
                            'tenant_id' => $tenantId,
                            'sale_id' => $saleId,
                            'product_variant_id' => $item['product_variant_id'] ?? 1,
                            'unit_id' => $item['unit_id'] ?? null,
                            'product_name' => $item['name'] ?? 'Produk POS',
                            'variant_name' => $item['variant_name'] ?? null,
                            'sku' => $item['sku'] ?? 'SKU-DEFAULT',
                            'quantity' => $qty,
                            'unit_price' => $unitPrice,
                            'unit_cost' => $item['unit_cost'] ?? 0,
                            'discount_percent' => 0,
                            'discount_amount' => $item['discount_amount'] ?? 0,
                            'tax_amount' => $item['tax_amount'] ?? 0,
                            'subtotal' => $subtotal,
                            'total' => $item['total'] ?? $subtotal,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    // Tulis event ke Transactional Outbox
                    $envelope = EventEnvelope::create(
                        eventType: 'pos.sale.synced',
                        aggregateType: 'Sale',
                        aggregateId: $saleId,
                        tenantId: $tenantId,
                        branchId: $branchId,
                        data: [
                            'sale_id' => $saleId,
                            'offline_sale_uuid' => $itemUuid,
                            'invoice_number' => $invoiceNumber,
                            'grand_total' => $tx['grand_total'],
                            'terminal_id' => $terminalId,
                            'synced_at' => now()->toIso8601String(),
                        ]
                    );

                    $this->outboxService->record($envelope);
                }

                // Tandai item sync sukses
                DB::table('offline_sync_items')
                    ->where('id', $syncItemId)
                    ->update([
                        'status' => 'success',
                        'resolved_entity_id' => $saleId,
                        'updated_at' => now(),
                    ]);

                DB::commit();
                $processedCount++;
                $syncedSaleIds[] = $itemUuid;
            } catch (\Throwable $e) {
                DB::rollBack();
                $failedCount++;

                DB::table('offline_sync_items')
                    ->where('id', $syncItemId ?? 0)
                    ->update([
                        'status' => 'failed',
                        'error_message' => substr($e->getMessage(), 0, 1000),
                        'updated_at' => now(),
                    ]);
            }
        }

        // 4. Update status batch keseluruhan
        $batchStatus = ($failedCount === 0) ? 'completed' : (($processedCount > 0) ? 'partially_failed' : 'failed');

        DB::table('offline_sync_batches')
            ->where('id', $batchId)
            ->update([
                'processed_records' => $processedCount,
                'failed_records' => $failedCount,
                'status' => $batchStatus,
                'updated_at' => now(),
            ]);

        return ApiResponse::success([
            'batch_uuid' => $batchUuid,
            'total_received' => count($validated['transactions']),
            'processed_count' => $processedCount,
            'failed_count' => $failedCount,
            'synced_uuids' => $syncedSaleIds,
        ], 'Sinkronisasi transaksi offline selesai diproses.');
    }
}
