<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Models\User;
use App\Modules\Inventory\Application\Services\InventoryService;
use App\Modules\Inventory\Application\Services\MovingAverageCostService;
use App\Modules\Inventory\Application\Services\StockOpnameService;
use App\Modules\Inventory\Domain\Models\InventoryBalance;
use App\Modules\Inventory\Domain\Models\InventoryTransaction;
use App\Modules\Inventory\Domain\Models\StockTransfer;
use App\Modules\Inventory\Domain\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class InventoryController
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected StockOpnameService $opnameService,
        protected MovingAverageCostService $macService
    ) {}

    /**
     * Dapatkan daftar saldo stok gudang
     * GET /api/v2/inventory/balances
     */
    public function balances(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $warehouseId = $request->query('warehouse_id');
        $variantId = $request->query('product_variant_id');

        $query = InventoryBalance::withoutGlobalScopes()
            ->with(['variant.product', 'variant.baseUnit', 'warehouse'])
            ->where('tenant_id', $tenantId);

        if ($warehouseId) {
            $query->where('warehouse_id', (int) $warehouseId);
        }

        if ($variantId) {
            $query->where('product_variant_id', (int) $variantId);
        }

        $balances = $query->paginate(20);

        return ApiResponse::success($balances, 'Daftar saldo stok persediaan berhasil diambil.');
    }

    /**
     * Penyesuaian stok manual / opname / tambah stok langsung
     * POST /api/v2/inventory/adjust
     */
    public function adjust(Request $request): JsonResponse
    {
        $adjType = $request->input('adjustment_type');
        $direction = $request->input('direction');
        if (!$direction && $adjType) {
            $direction = in_array($adjType, ['decrease', 'out'], true) ? 'out' : 'in';
        }

        $quantity = $request->input('quantity') ?? $request->input('adjusted_qty');
        $notes = $request->input('notes') ?? $request->input('reason');

        $request->merge([
            'direction' => $direction ?: 'in',
            'quantity' => $quantity,
            'notes' => $notes,
        ]);

        $minQty = $adjType === 'set' ? 0 : 0.0001;
        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'product_variant_id' => ['required', 'integer'],
            'direction' => ['required', 'in:in,out'],
            'quantity' => ['required', 'numeric', "min:{$minQty}"],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:255'],
            'transaction_type' => ['nullable', 'in:adjustment,direct_restock'],
        ]);

        $tenantId = $this->resolveTenantId($request);
        $variantId = (int) $validated['product_variant_id'];
        $user = $request->user();

        $warehouse = $this->resolveAuthorizedWarehouse(
            request: $request,
            tenantId: $tenantId,
            warehouseId: !empty($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null,
            branchIdInput: !empty($validated['branch_id']) ? (int) $validated['branch_id'] : null
        );
        $warehouseId = (int) $warehouse->id;
        $this->assertTenantVariant($tenantId, $variantId);

        $effectiveDirection = $validated['direction'];
        $effectiveQty = (float) $validated['quantity'];

        if ($adjType === 'set') {
            $currentQty = (float) (DB::table('inventory_balances')
                ->where('tenant_id', $tenantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $variantId)
                ->value('available_qty') ?? 0);

            $diff = round($effectiveQty - $currentQty, 6);
            if (abs($diff) < 0.0001) {
                return ApiResponse::success([
                    'unchanged' => true,
                    'available_qty' => $currentQty,
                ], 'Stok sistem sudah sesuai dengan nilai absolut yang dimasukkan (selisih 0).');
            }

            $effectiveDirection = $diff > 0 ? 'in' : 'out';
            $effectiveQty = abs($diff);
        }

        if ($effectiveDirection === 'in') {
            // Bedakan tegas antara harga modal yang diisi user vs dikosongkan (null):
            // Jika dikosongkan, teruskan null agar MovingAverageCostService menyelesaikan
            // referensi HPP gudang secara atomik di dalam transaksi & lockForUpdate.
            $rawCost = $request->input('unit_cost');
            $unitCost = ($rawCost !== null && $rawCost !== '' && (float) $rawCost > 0)
                ? (float) $rawCost
                : null;

            $txType = $validated['transaction_type'] ?? 'adjustment';
            $defaultNotes = $adjType === 'set'
                ? 'Set Nilai Absolut Stok'
                : ($txType === 'direct_restock' ? 'Tambah Stok Langsung' : 'Manual Stock Adjustment In');

            $result = $this->inventoryService->recordStockIn(
                tenantId: $tenantId,
                warehouseId: $warehouseId,
                productVariantId: $variantId,
                quantity: $effectiveQty,
                unitCost: $unitCost,
                transactionType: $txType,
                notes: $validated['notes'] ?? $defaultNotes,
                userId: $user?->id
            );
        } else {
            $result = $this->inventoryService->recordStockOut(
                tenantId: $tenantId,
                warehouseId: $warehouseId,
                productVariantId: $variantId,
                quantity: $effectiveQty,
                transactionType: 'adjustment',
                notes: $validated['notes'] ?? ($adjType === 'set' ? 'Set Nilai Absolut Stok' : 'Manual Stock Adjustment Out'),
                userId: $user?->id
            );
        }

        return ApiResponse::success($result, 'Penyesuaian stok berhasil disimpan.', Response::HTTP_CREATED);
    }

    /**
     * Riwayat mutasi inventori
     * GET /api/v2/inventory/transactions
     */
    public function transactions(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $warehouseId = $request->query('warehouse_id');

        $query = InventoryTransaction::withoutGlobalScopes()
            ->with(['items.variant'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id');

        if ($warehouseId) {
            $query->where('warehouse_id', (int) $warehouseId);
        }

        $transactions = $query->paginate(20);

        return ApiResponse::success($transactions, 'Riwayat mutasi buku besar stok.');
    }

    /**
     * Daftar Gudang
     * GET /api/v2/inventory/warehouses
     */
    public function warehouses(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();
        $warehouses = DB::table('warehouses as w')
            ->leftJoin('branches as b', 'b.id', '=', 'w.branch_id')
            ->where('w.tenant_id', $tenantId)
            ->orderByDesc('w.is_default')
            ->orderBy('w.id')
            ->get([
                'w.*',
                'b.name as branch_name',
            ])
            ->filter(function ($wh) use ($user, $tenantId) {
                if (!$user instanceof User || empty($wh->branch_id)) {
                    return true;
                }
                return $user->canAccessBranch((int) $wh->branch_id, $tenantId);
            })
            ->values();

        return ApiResponse::success($warehouses, 'Daftar gudang persediaan berhasil diambil.');
    }

    /**
     * Tambah Gudang Baru
     * POST /api/v2/inventory/warehouses
     */
    public function createWarehouse(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $validated = $request->validate([
            'warehouse_code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:150'],
            'branch_id' => ['nullable', 'integer'],
            'warehouse_type' => ['nullable', 'in:storage,sales,transit,damaged,other'],
            'address' => ['nullable', 'string', 'max:500'],
            'is_default' => ['nullable', 'boolean'],
            'status' => ['nullable', 'in:active,inactive'],
        ]);

        $code = strtoupper(trim($validated['warehouse_code']));
        $exists = Warehouse::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('warehouse_code', $code)
            ->exists();
        if ($exists) {
            return ApiResponse::error(
                title: 'Kode Gudang Sudah Digunakan',
                message: "Kode gudang {$code} sudah terdaftar pada toko Anda.",
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_DUPLICATE_WAREHOUSE_CODE'
            );
        }

        $isDefault = (bool) ($validated['is_default'] ?? false);
        if ($isDefault) {
            Warehouse::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->update(['is_default' => false]);
        }

        $warehouse = Warehouse::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'branch_id' => !empty($validated['branch_id']) ? (int) $validated['branch_id'] : null,
            'warehouse_code' => $code,
            'name' => trim($validated['name']),
            'warehouse_type' => $validated['warehouse_type'] ?? 'storage',
            'address' => $validated['address'] ?? null,
            'is_default' => $isDefault,
            'status' => $validated['status'] ?? 'active',
        ]);

        return ApiResponse::success($warehouse, 'Gudang berhasil ditambahkan.', Response::HTTP_CREATED);
    }

    /**
     * Perbarui Data & Status Gudang
     * PUT /api/v2/inventory/warehouses/{id}
     */
    public function updateWarehouse(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $warehouse = Warehouse::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$warehouse) {
            return ApiResponse::error(
                title: 'Gudang Tidak Ditemukan',
                message: 'Gudang tidak ditemukan pada toko Anda.',
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_WAREHOUSE_NOT_FOUND'
            );
        }

        $validated = $request->validate([
            'warehouse_code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:150'],
            'branch_id' => ['nullable', 'integer'],
            'warehouse_type' => ['required', 'in:storage,sales,transit,damaged,other'],
            'address' => ['nullable', 'string', 'max:500'],
            'is_default' => ['required', 'boolean'],
            'status' => ['required', 'in:active,inactive'],
        ]);

        $code = strtoupper(trim($validated['warehouse_code']));
        $duplicate = Warehouse::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('warehouse_code', $code)
            ->where('id', '!=', $id)
            ->exists();
        if ($duplicate) {
            return ApiResponse::error(
                title: 'Kode Gudang Sudah Digunakan',
                message: "Kode gudang {$code} sudah digunakan oleh gudang lain.",
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_DUPLICATE_WAREHOUSE_CODE'
            );
        }

        if ($validated['status'] === 'inactive') {
            $activeOther = Warehouse::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', '!=', $id)
                ->where('status', 'active')
                ->exists();
            if (!$activeOther) {
                return ApiResponse::error(
                    title: 'Tidak Dapat Menonaktifkan Gudang',
                    message: 'Toko harus memiliki minimal satu gudang aktif.',
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_LAST_ACTIVE_WAREHOUSE'
                );
            }
        }

        $isDefault = (bool) $validated['is_default'] && $validated['status'] === 'active';
        if ($isDefault) {
            Warehouse::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', '!=', $id)
                ->update(['is_default' => false]);
        }

        $warehouse->update([
            'warehouse_code' => $code,
            'name' => trim($validated['name']),
            'branch_id' => !empty($validated['branch_id']) ? (int) $validated['branch_id'] : null,
            'warehouse_type' => $validated['warehouse_type'],
            'address' => $validated['address'] ?? null,
            'is_default' => $isDefault,
            'status' => $validated['status'],
        ]);

        return ApiResponse::success($warehouse->fresh(), 'Data gudang berhasil diperbarui.');
    }

    /**
     * Riwayat Transfer Stok Antar Gudang
     * GET /api/v2/inventory/transfers
     */
    public function transfers(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $transfers = StockTransfer::withoutGlobalScopes()
            ->with(['sourceWarehouse', 'destinationWarehouse', 'items.variant.product'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->paginate(20);

        return ApiResponse::success($transfers, 'Daftar transfer stok antar gudang.');
    }

    /**
     * Eksekusi Transfer Stok Antar Gudang
     * POST /api/v2/inventory/transfers
     */
    public function createTransfer(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        $validated = $request->validate([
            'source_warehouse_id' => ['required', 'integer'],
            'destination_warehouse_id' => ['required', 'integer', 'different:source_warehouse_id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $transfer = $this->inventoryService->createStockTransfer(
            tenantId: $tenantId,
            sourceWarehouseId: (int) $validated['source_warehouse_id'],
            destWarehouseId: (int) $validated['destination_warehouse_id'],
            items: $validated['items'],
            notes: $validated['notes'] ?? null,
            userId: $user?->id
        );

        return ApiResponse::success($transfer, 'Transfer stok antar gudang berhasil dieksekusi.', Response::HTTP_CREATED);
    }

    /**
     * Peringatan Batas Stok Minimum & Reorder Point
     * GET /api/v2/inventory/alerts/low-stock
     */
    public function lowStockAlerts(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $warehouseId = $request->query('warehouse_id') ? (int) $request->query('warehouse_id') : null;

        $alerts = $this->inventoryService->getLowStockAlerts($tenantId, $warehouseId);

        return ApiResponse::success($alerts, 'Daftar produk dengan stok menipis / perlu reorder.');
    }

    /**
     * Konfigurasi Minimum Stok & Reorder Point
     * POST /api/v2/inventory/balances/set-reorder-point
     */
    public function setReorderPoint(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'product_variant_id' => ['required', 'integer'],
            'min_stock_qty' => ['required', 'numeric', 'min:0'],
            'reorder_point_qty' => ['required', 'numeric', 'min:0'],
            'max_stock_qty' => ['nullable', 'numeric', 'min:0'],
        ]);

        $warehouse = $this->resolveAuthorizedWarehouse($request, $tenantId, (int) $validated['warehouse_id']);
        $this->assertTenantVariant($tenantId, (int) $validated['product_variant_id']);

        $balance = $this->inventoryService->updateReorderPoint(
            tenantId: $tenantId,
            warehouseId: (int) $warehouse->id,
            productVariantId: (int) $validated['product_variant_id'],
            minStock: (float) $validated['min_stock_qty'],
            reorderPoint: (float) $validated['reorder_point_qty'],
            maxStock: isset($validated['max_stock_qty']) ? (float) $validated['max_stock_qty'] : null
        );

        return ApiResponse::success($balance, 'Batas stok minimum dan reorder point berhasil diperbarui.');
    }

    /**
     * Daftar Sesi Stok Opname
     * GET /api/v2/inventory/stock-counts
     */
    public function stockCountSessions(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $warehouseId = $request->query('warehouse_id') ? (int) $request->query('warehouse_id') : null;
        $status = $request->query('status');
        $perPage = (int) ($request->query('per_page', 20));

        $sessions = $this->opnameService->getSessions(
            tenantId: $tenantId,
            warehouseId: $warehouseId,
            status: $status,
            perPage: $perPage
        );

        return ApiResponse::success($sessions, 'Daftar sesi stok opname berhasil diambil.');
    }

    /**
     * Buka Sesi Baru Stok Opname (Freeze Snapshot)
     * POST /api/v2/inventory/stock-counts
     */
    public function createStockCountSession(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'count_type' => ['nullable', 'string', 'in:full,partial,cyclic'],
            'scheduled_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_blind_count' => ['nullable', 'boolean'],
            'category_id' => ['nullable', 'integer'],
            'variant_ids' => ['nullable', 'array'],
            'variant_ids.*' => ['integer'],
        ]);

        $session = $this->opnameService->createSession(
            tenantId: $tenantId,
            warehouseId: (int) $validated['warehouse_id'],
            countType: $validated['count_type'] ?? 'full',
            scheduledDate: $validated['scheduled_date'] ?? null,
            notes: $validated['notes'] ?? null,
            userId: $user?->id,
            variantIds: $validated['variant_ids'] ?? [],
            isBlindCount: (bool) ($validated['is_blind_count'] ?? false),
            categoryId: !empty($validated['category_id']) ? (int) $validated['category_id'] : null
        );

        return ApiResponse::success($session, 'Sesi stok opname berhasil dibuka dan snapshot stok telah dibekukan.', Response::HTTP_CREATED);
    }

    /**
     * Detail Sesi Stok Opname
     * GET /api/v2/inventory/stock-counts/{id}
     */
    public function showStockCountSession(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $session = $this->opnameService->getSessionDetail($tenantId, $id);

        return ApiResponse::success($session, 'Detail sesi stok opname berhasil diambil.');
    }

    /**
     * Input / Update Lembar Hasil Hitung Fisik (Count Sheet)
     * PUT /api/v2/inventory/stock-counts/{id}/items
     */
    public function updateStockCountItems(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['required', 'integer'],
            'items.*.counted_qty' => ['required', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        $session = $this->opnameService->updateCountItems($tenantId, $id, $validated['items']);

        return ApiResponse::success($session, 'Hasil perhitungan fisik stok opname berhasil disimpan.');
    }

    /**
     * Rekonsiliasi & Sesuaikan Selisih Stok Opname (Adjust Variance)
     * POST /api/v2/inventory/stock-counts/{id}/adjust
     */
    public function adjustStockCountSession(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        $result = $this->opnameService->reconcileAndAdjust($tenantId, $id, $user?->id);

        return ApiResponse::success($result, 'Penyesuaian selisih stok opname berhasil diproses dan saldo stok telah diperbarui.');
    }

    private function resolveTenantId(Request $request): int
    {
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);

        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }

        if ($user && !$user->canAccessTenant($tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke tenant ini.');
        }

        return $tenantId;
    }

    private function resolveAuthorizedWarehouse(
        Request $request,
        int $tenantId,
        ?int $warehouseId = null,
        ?int $branchIdInput = null
    ): object {
        $user = $request->user();

        if ($warehouseId !== null && $warehouseId > 0) {
            $warehouse = DB::table('warehouses')
                ->where('id', $warehouseId)
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->first();

            if (!$warehouse) {
                abort(403, 'Gudang tidak ditemukan atau bukan milik toko aktif.');
            }

            if ($warehouse->branch_id !== null) {
                $branchValid = DB::table('branches')
                    ->where('id', (int) $warehouse->branch_id)
                    ->where('tenant_id', $tenantId)
                    ->exists();

                if (!$branchValid) {
                    abort(403, 'Relasi cabang gudang tidak valid.');
                }

                if ($user instanceof User && !$user->canAccessBranch((int) $warehouse->branch_id, $tenantId)) {
                    abort(403, 'Anda tidak memiliki hak akses pada cabang gudang ini.');
                }
            }

            return $warehouse;
        }

        $headerBranch = $request->header('X-Branch-ID');
        $branchId = $branchIdInput ?: (($headerBranch && ctype_digit((string) $headerBranch)) ? (int) $headerBranch : null);

        if ($branchId !== null && $branchId > 0) {
            $branchExists = DB::table('branches')
                ->where('id', $branchId)
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->exists();

            if (!$branchExists) {
                abort(403, 'Cabang tidak valid pada toko aktif.');
            }

            if ($user instanceof User && !$user->canAccessBranch($branchId, $tenantId)) {
                abort(403, 'Anda tidak memiliki hak akses pada cabang ini.');
            }
        } else {
            $resolvedFromUser = $user instanceof User ? $user->resolveActiveBranchId() : null;
            if ($resolvedFromUser) {
                $validUserBranch = DB::table('branches')
                    ->where('id', $resolvedFromUser)
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'active')
                    ->exists();
                if ($validUserBranch && $user->canAccessBranch($resolvedFromUser, $tenantId)) {
                    $branchId = $resolvedFromUser;
                }
            }

            if (!$branchId) {
                $accessibleBranches = DB::table('branches')
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'active')
                    ->orderByDesc('is_main_branch')
                    ->orderBy('id')
                    ->get();

                foreach ($accessibleBranches as $b) {
                    if (!$user instanceof User || $user->canAccessBranch((int) $b->id, $tenantId)) {
                        $branchId = (int) $b->id;
                        break;
                    }
                }
            }
        }

        $warehouse = null;
        if ($branchId) {
            $warehouse = DB::table('warehouses')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('status', 'active')
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->first();
        }

        if (!$warehouse) {
            $candidates = DB::table('warehouses')
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->get();

            foreach ($candidates as $cand) {
                if (empty($cand->branch_id) || !$user instanceof User || $user->canAccessBranch((int) $cand->branch_id, $tenantId)) {
                    $warehouse = $cand;
                    break;
                }
            }
        }

        if (!$warehouse) {
            abort(422, 'Gudang aktif belum tersedia untuk cabang ini.');
        }

        return $warehouse;
    }

    private function assertTenantVariant(int $tenantId, int $variantId): object
    {
        $variant = DB::table('product_variants')
            ->where('id', $variantId)
            ->where('tenant_id', $tenantId)
            ->first();

        if (!$variant) {
            abort(403, 'Varian produk tidak ditemukan atau bukan milik toko aktif.');
        }

        return $variant;
    }
}
