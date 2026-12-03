<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Core\Tenancy\TenantContext;
use App\Modules\Sales\Application\Services\PosSalesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PosOfflineSyncController
{
    public function __construct(
        protected PosSalesService $posSalesService
    ) {}

    /**
     * Batch Sync Penjualan Kasir Offline melalui jalur checkout resmi PosSalesService.
     * POST /api/v2/pos/sync/batch
     */
    public function syncBatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'batch_id' => ['required', 'string', 'max:120'],
            'device_id' => ['nullable', 'string', 'max:100'],
            'transactions' => ['required', 'array', 'min:1'],
            'transactions.*.offline_sale_uuid' => ['required', 'uuid'],
            'transactions.*.items' => ['required', 'array', 'min:1'],
            'transactions.*.grand_total' => ['sometimes', 'numeric', 'min:0'],
            'transactions.*.paid_amount' => ['sometimes', 'numeric', 'min:0'],
            'transactions.*.payments' => ['sometimes', 'array'],
            'transactions.*.cashier_shift_id' => ['sometimes', 'nullable', 'integer'],
            'transactions.*.customer_id' => ['sometimes', 'nullable', 'integer'],
            'transactions.*.recipient_id' => ['sometimes', 'nullable', 'integer'],
            'transactions.*.recipient_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'transactions.*.discount_amount' => ['sometimes', 'numeric', 'min:0'],
            'transactions.*.notes' => ['sometimes', 'nullable', 'string'],
        ]);

        $user = $request->user();
        $context = app(TenantContext::class);
        $tenantId = $context->hasTenant()
            ? $context->id()
            : (int) ($user?->resolveActiveTenantId() ?? 0);

        if ($tenantId <= 0) {
            return ApiResponse::error(
                title: 'Tenant Tidak Teridentifikasi',
                message: 'Akun Anda belum terhubung ke tenant aktif.',
                statusCode: Response::HTTP_BAD_REQUEST,
                errorCode: 'ERR_TENANT_UNRESOLVED'
            );
        }

        $branchId = (int) ($request->header('X-Branch-ID') ?? $user?->resolveActiveBranchId() ?? 0);
        if ($branchId <= 0) {
            return ApiResponse::error(
                title: 'Cabang Tidak Teridentifikasi',
                message: 'Identitas cabang aktif tidak ditemukan untuk sinkronisasi.',
                statusCode: Response::HTTP_BAD_REQUEST,
                errorCode: 'ERR_BRANCH_UNRESOLVED'
            );
        }

        $branchExists = DB::table('branches')
            ->where('id', $branchId)
            ->where('tenant_id', $tenantId)
            ->exists();
        if (!$branchExists) {
            return ApiResponse::error(
                title: 'Cabang Tidak Valid',
                message: 'Cabang yang dipilih bukan milik tenant aktif.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_BRANCH_ACCESS'
            );
        }

        $deviceId = $validated['device_id'] ?? $request->header('X-Device-ID');

        // 1. Resolusi POS Terminal terdaftar saja (jangan auto-create terminal baru dari request)
        $terminalQuery = DB::table('pos_terminals')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('status', 'active');

        $terminal = !empty($deviceId)
            ? (clone $terminalQuery)->where('terminal_code', $deviceId)->first()
            : $terminalQuery->orderBy('id')->first();

        if (!$terminal) {
            return ApiResponse::error(
                title: 'Terminal POS Belum Terdaftar',
                message: 'Perangkat ini belum terdaftar sebagai terminal POS aktif pada cabang yang dipilih.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_TERMINAL_NOT_REGISTERED'
            );
        }
        $terminalId = (int) $terminal->id;

        // 2. Resolusi Warehouse aktif milik cabang/tenant (jangan auto-create gudang)
        $warehouse = DB::table('warehouses')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('status', 'active')
            ->orderByDesc('is_default')
            ->first()
            ?? DB::table('warehouses')
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->first();

        if (!$warehouse) {
            return ApiResponse::error(
                title: 'Gudang Tidak Tersedia',
                message: 'Tidak ada gudang aktif untuk memproses sinkronisasi stok penjualan.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_WAREHOUSE_NOT_FOUND'
            );
        }
        $warehouseId = (int) $warehouse->id;

        // Deterministic UUID jika batch_id bukan UUID standar agar retry batch tetap terlacak
        $batchUuid = Str::isUuid($validated['batch_id'])
            ? $validated['batch_id']
            : $this->deterministicUuid($tenantId . ':' . $validated['batch_id']);

        $existingBatch = DB::table('offline_sync_batches')
            ->where('batch_uuid', $batchUuid)
            ->first();

        if ($existingBatch) {
            $batchId = (int) $existingBatch->id;
        } else {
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
        }

        // Fallback metode bayar tunai milik tenant bila payload offline legacy tidak menyertakan array payments
        $defaultCashMethodId = DB::table('payment_methods')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('type', 'cash')
            ->value('id');

        $processedCount = 0;
        $failedCount = 0;
        $syncedSaleIds = [];
        $errors = [];

        foreach ($validated['transactions'] as $tx) {
            $itemUuid = (string) $tx['offline_sale_uuid'];
            $syncItemId = null;

            $existingSyncItem = DB::table('offline_sync_items')
                ->where('offline_sync_batch_id', $batchId)
                ->where('item_uuid', $itemUuid)
                ->first();

            if ($existingSyncItem && $existingSyncItem->status === 'success') {
                $processedCount++;
                $syncedSaleIds[] = $itemUuid;
                continue;
            }

            try {
                if ($existingSyncItem) {
                    $syncItemId = (int) $existingSyncItem->id;
                    DB::table('offline_sync_items')->where('id', $syncItemId)->update([
                        'status' => 'processing',
                        'updated_at' => now(),
                    ]);
                } else {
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
                }

                $payments = $tx['payments'] ?? [];
                if (empty($payments) && $defaultCashMethodId) {
                    $payments = [[
                        'payment_method_id' => (int) $defaultCashMethodId,
                        'tender_amount' => (float) ($tx['paid_amount'] ?? $tx['grand_total'] ?? 0),
                    ]];
                }

                $sale = $this->posSalesService->checkout([
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'warehouse_id' => $warehouseId,
                    'user_id' => $user->id,
                    'pos_terminal_id' => $terminalId,
                    'cashier_shift_id' => $tx['cashier_shift_id'] ?? null,
                    'customer_id' => $tx['customer_id'] ?? null,
                    'recipient_id' => $tx['recipient_id'] ?? null,
                    'recipient_name' => $tx['recipient_name'] ?? null,
                    'offline_sale_uuid' => $itemUuid,
                    'order_type' => 'pos',
                    'items' => $tx['items'],
                    'payments' => $payments,
                    'discount_amount' => (float) ($tx['discount_amount'] ?? 0),
                    'notes' => $tx['notes'] ?? 'Sinkronisasi Transaksi Offline POS',
                ]);

                DB::table('offline_sync_items')
                    ->where('id', $syncItemId)
                    ->update([
                        'status' => 'success',
                        'resolved_entity_id' => $sale->id,
                        'updated_at' => now(),
                    ]);

                $processedCount++;
                $syncedSaleIds[] = $itemUuid;
            } catch (\Throwable $e) {
                $failedCount++;
                $errors[] = [
                    'offline_sale_uuid' => $itemUuid,
                    'message' => $e->getMessage(),
                ];

                if ($syncItemId) {
                    DB::table('offline_sync_items')
                        ->where('id', $syncItemId)
                        ->update([
                            'status' => 'failed',
                            'error_message' => substr($e->getMessage(), 0, 1000),
                            'updated_at' => now(),
                        ]);
                }
            }
        }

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
            'status' => $batchStatus,
            'processed_count' => $processedCount,
            'failed_count' => $failedCount,
            'synced_uuids' => $syncedSaleIds,
            'errors' => $errors,
        ], 'Proses sinkronisasi batch offline selesai.');
    }

    private function deterministicUuid(string $seed): string
    {
        $hash = md5($seed);
        return sprintf(
            '%s-%s-4%s-8%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            substr($hash, 17, 3),
            substr($hash, 20, 12)
        );
    }
}
