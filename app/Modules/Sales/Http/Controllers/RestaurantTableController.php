<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Modules\Sales\Domain\Models\RestaurantTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        $tenantId = (int) ($user->tenant_id ?? 1);
        $branchId = (int) ($request->query('branch_id') ?: ($user->branch_id ?? 1));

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
        $tenantId = (int) ($user->tenant_id ?? 1);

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
        $tenantId = (int) ($user->tenant_id ?? 1);

        $validated = $request->validate([
            'source_table_id' => ['required', 'integer'],
            'target_table_id' => ['required', 'integer', 'different:source_table_id'],
        ]);

        $source = RestaurantTable::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $validated['source_table_id'])
            ->firstOrFail();

        $target = RestaurantTable::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $validated['target_table_id'])
            ->firstOrFail();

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
            'source_table' => $source,
            'target_table' => $target,
        ], "Pesanan dari {$source->table_number} berhasil dipindahkan ke {$target->table_number}.");
    }
}
