<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Modules\Sales\Domain\Models\RestaurantTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class RestaurantTableController
{
    /**
     * Daftar Meja Restoran & Status Terkini
     * GET /api/v2/pos/tables
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            return ApiResponse::error('Tenant Tidak Teridentifikasi', 'Konteks tenant tidak valid.', 403, 'ERR_TENANT_UNRESOLVED');
        }
        $branchId = (int) ($request->query('branch_id') ?: ($user->branch_id ?? 0));
        if ($branchId <= 0 || !$user->canAccessBranch($branchId, $tenantId)) {
            return ApiResponse::error('Akses Cabang Ditolak', 'Anda tidak memiliki akses ke meja pada cabang ini.', 403, 'ERR_FORBIDDEN_BRANCH_ACCESS');
        }

        $tables = RestaurantTable::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->orderBy('section')
            ->orderBy('table_number')
            ->get();

        $summary = [
            'total' => $tables->count(),
            'available' => $tables->where('status', 'available')->count(),
            'occupied' => $tables->where('status', 'occupied')->count(),
            'reserved' => $tables->where('status', 'reserved')->count(),
            'billing' => $tables->where('status', 'billing')->count(),
        ];

        return ApiResponse::success([
            'tables' => $tables,
            'summary' => $summary,
        ], 'Daftar denah meja restoran berhasil diambil.');
    }

    /**
     * Perbarui Status Meja (Occupy / Reserve / Release / Save Cart)
     * POST /api/v2/pos/tables/status
     */
    public function updateStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            return ApiResponse::error('Tenant Tidak Teridentifikasi', 'Konteks tenant tidak valid.', 403, 'ERR_TENANT_UNRESOLVED');
        }

        $validated = $request->validate([
            'table_id' => ['required', 'integer'],
            'status' => ['required', 'in:available,occupied,reserved,billing'],
            'customer_name' => ['nullable', 'string', 'max:150'],
            'current_cart' => ['nullable', 'array'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $table = RestaurantTable::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $validated['table_id'])
            ->firstOrFail();

        if (!$user->canAccessBranch((int) $table->branch_id, $tenantId)) {
            return ApiResponse::error('Akses Cabang Ditolak', 'Anda tidak memiliki akses ke meja pada cabang ini.', 403, 'ERR_FORBIDDEN_BRANCH_ACCESS');
        }

        $updateData = [
            'status' => $validated['status'],
        ];

        if (array_key_exists('customer_name', $validated)) {
            $updateData['customer_name'] = $validated['customer_name'];
        }
        if (array_key_exists('current_cart', $validated)) {
            $updateData['current_cart'] = $validated['current_cart'];
        }
        if (array_key_exists('notes', $validated)) {
            $updateData['notes'] = $validated['notes'];
        }

        // Jika dilepas jadi available, bersihkan cart dan customer
        if ($validated['status'] === 'available') {
            $updateData['customer_name'] = null;
            $updateData['current_cart'] = null;
            $updateData['notes'] = null;
        }

        $table->update($updateData);

        return ApiResponse::success($table, 'Status meja berhasil diperbarui.');
    }

    /**
     * Pindah atau Gabung Meja (Move / Merge Table)
     * POST /api/v2/pos/tables/move
     */
    public function moveTable(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            return ApiResponse::error('Tenant Tidak Teridentifikasi', 'Konteks tenant tidak valid.', 403, 'ERR_TENANT_UNRESOLVED');
        }

        $validated = $request->validate([
            'source_table_id' => ['required', 'integer'],
            'target_table_id' => ['required', 'integer', 'different:source_table_id'],
        ]);

        $sourceId = (int) $validated['source_table_id'];
        $targetId = (int) $validated['target_table_id'];

        return DB::transaction(function () use ($user, $tenantId, $sourceId, $targetId) {
            // Kunci kedua meja berdasarkan urutan ID menaik untuk mencegah deadlock
            $orderedIds = [$sourceId, $targetId];
            sort($orderedIds);

            $lockedTables = RestaurantTable::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $orderedIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $source = $lockedTables->get($sourceId);
            $target = $lockedTables->get($targetId);

            if (!$source || !$target) {
                return ApiResponse::error('Meja Tidak Ditemukan', 'Meja asal atau tujuan tidak ditemukan.', 404, 'ERR_TABLE_NOT_FOUND');
            }

            if (!$user->canAccessBranch((int) $source->branch_id, $tenantId) || !$user->canAccessBranch((int) $target->branch_id, $tenantId)) {
                return ApiResponse::error('Akses Cabang Ditolak', 'Anda tidak memiliki akses ke meja sumber atau tujuan.', 403, 'ERR_FORBIDDEN_BRANCH_ACCESS');
            }

            if ((int) $source->branch_id !== (int) $target->branch_id) {
                return ApiResponse::error('Cabang Berbeda', 'Meja hanya dapat dipindahkan dalam cabang yang sama.', 422, 'ERR_CROSS_BRANCH_TABLE_MOVE');
            }

            if ($source->status === 'available') {
                return ApiResponse::error('Meja Asal Kosong', 'Meja asal tidak memiliki pesanan aktif untuk dipindahkan.', 422, 'ERR_SOURCE_TABLE_EMPTY');
            }

            if ($target->status !== 'available') {
                return ApiResponse::error('Meja Tujuan Terisi', "Meja {$target->table_number} sedang digunakan. Kosongkan meja tujuan terlebih dahulu.", 422, 'ERR_TARGET_TABLE_OCCUPIED');
            }

            // Pindahkan data tamu dan keranjang pesanan ke meja tujuan
            $target->update([
                'status' => 'occupied',
                'customer_name' => $source->customer_name,
                'current_cart' => $source->current_cart,
                'notes' => "Dipindahkan dari {$source->table_number}. " . ($source->notes ?? ''),
            ]);

            // Bebaskan meja asal
            $source->update([
                'status' => 'available',
                'customer_name' => null,
                'current_cart' => null,
                'notes' => null,
            ]);

            return ApiResponse::success([
                'source_table' => $source->fresh(),
                'target_table' => $target->fresh(),
            ], "Pesanan dari {$source->table_number} berhasil dipindahkan ke {$target->table_number}.");
        });
    }
}
