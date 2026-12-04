<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Sales\Application\Services\CashierShiftService;
use App\Modules\Sales\Application\Services\PosSalesService;
use App\Modules\Sales\Domain\Models\RestaurantTable;
use App\Modules\Sales\Domain\Models\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PosCashierController extends Controller
{
    public function __construct(
        protected CashierShiftService $shiftService,
        protected PosSalesService $posSalesService
    ) {}

    /**
     * Buka Shift Kasir
     */
    public function openShift(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'branch_id' => 'sometimes|integer',
            'cash_register_id' => 'required|integer',
            'pos_terminal_id' => 'sometimes|nullable|integer',
            'opening_cash' => 'required|numeric|min:0',
            'notes' => 'sometimes|nullable|string',
        ]);

        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveBranchId($request, $tenantId, isset($validated['branch_id']) ? (int) $validated['branch_id'] : null);

        $requestedRegisterId = (int) $validated['cash_register_id'];
        $register = \Illuminate\Support\Facades\DB::table('cash_registers')
            ->where('tenant_id', $tenantId)
            ->where('id', $requestedRegisterId)
            ->first();
        if (!$register) {
            $register = \Illuminate\Support\Facades\DB::table('cash_registers')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->orderBy('id')
                ->first()
                ?? \Illuminate\Support\Facades\DB::table('cash_registers')
                    ->where('tenant_id', $tenantId)
                    ->orderBy('id')
                    ->first();
        }
        $cashRegisterId = $register ? (int) $register->id : $requestedRegisterId;

        $shift = $this->shiftService->openShift(
            tenantId: $tenantId,
            branchId: $branchId,
            cashRegisterId: $cashRegisterId,
            userId: $user->id,
            terminalId: !empty($validated['pos_terminal_id']) ? (int) $validated['pos_terminal_id'] : null,
            openingCash: (float) $validated['opening_cash'],
            notes: $validated['notes'] ?? null
        );

        return ApiResponse::success($shift, 'Shift kasir berhasil dibuka.', 201);
    }

    /**
     * Catat Kas Masuk / Keluar (Cash Movement)
     */
    public function cashMovement(Request $request): JsonResponse
    {
        $user = $request->user();

        // Normalisasi format payload (type vs movement_type)
        $type = $request->input('type') ?? $request->input('movement_type');
        $shiftIdInput = $request->input('cashier_shift_id') ?? $request->input('shift_id');
        $request->merge([
            'type' => $type,
            'cashier_shift_id' => $shiftIdInput,
        ]);

        $validated = $request->validate([
            'cashier_shift_id' => 'sometimes|integer',
            'shift_id' => 'sometimes|integer',
            'type' => 'required|in:cash_in,cash_out',
            'amount' => 'required|numeric|gt:0',
            'reason' => 'required|string|max:255',
            'notes' => 'sometimes|nullable|string',
        ]);

        $shiftId = (int) ($validated['cashier_shift_id'] ?? $validated['shift_id'] ?? 0);
        $tenantId = $this->resolveTenantId($request);

        $movement = $this->shiftService->recordCashMovement(
            tenantId: $tenantId,
            shiftId: $shiftId,
            userId: $user->id,
            type: $validated['type'],
            amount: (float) $validated['amount'],
            reason: $validated['reason'],
            notes: $validated['notes'] ?? null
        );

        return ApiResponse::success($movement, 'Mutasi kas berhasil dicatat.', 201);
    }

    /**
     * Tutup Shift Kasir (Closing & Reconciliation)
     */
    public function closeShift(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'cashier_shift_id' => 'sometimes|integer',
            'shift_id' => 'sometimes|integer',
            'actual_cash' => 'required|numeric|min:0',
            'closing_notes' => 'sometimes|nullable|string',
            'notes' => 'sometimes|nullable|string',
        ]);

        $shiftId = (int) ($validated['cashier_shift_id'] ?? $validated['shift_id'] ?? 0);
        $notes = $validated['closing_notes'] ?? $validated['notes'] ?? null;
        $tenantId = $this->resolveTenantId($request);

        $shift = $this->shiftService->closeShift(
            tenantId: $tenantId,
            shiftId: $shiftId,
            actualCash: (float) $validated['actual_cash'],
            notes: $notes
        );

        return ApiResponse::success($shift, 'Shift kasir berhasil ditutup.');
    }

    /**
     * Shift Aktif Pengguna Saat Ini
     */
    public function currentShift(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveBranchId($request, $tenantId, $request->query('branch_id') ? (int) $request->query('branch_id') : null);

        $shift = $this->shiftService->getCurrentShift(
            tenantId: $tenantId,
            branchId: $branchId,
            userId: $user->id
        );

        return ApiResponse::success($shift, 'Status shift kasir saat ini.');
    }

    /**
     * Transaksi Kasir POS (Checkout & Pemotongan Stok Persediaan)
     */
    public function checkout(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'branch_id' => 'sometimes|integer',
            'warehouse_id' => 'sometimes|integer',
            'cashier_shift_id' => 'sometimes|nullable|integer',
            'pos_terminal_id' => 'sometimes|nullable|integer',
            'customer_id' => 'sometimes|nullable|integer',
            'recipient_id' => 'sometimes|nullable|integer',
            'recipient_name' => 'sometimes|nullable|string|max:150',
            'recipient_phone' => 'sometimes|nullable|string|max:30',
            'recipient_notes' => 'sometimes|nullable|string|max:255',
            'redeem_points' => 'sometimes|nullable|numeric|min:0',
            'order_type' => 'sometimes|string',
            'offline_sale_uuid' => 'sometimes|nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_variant_id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.discount_percent' => 'sometimes|numeric|min:0',
            'items.*.discount_amount' => 'sometimes|numeric|min:0',
            'transaction_discount_percent' => 'sometimes|numeric|min:0',
            'transaction_discount_amount' => 'sometimes|numeric|min:0',
            'additional_charges' => 'sometimes|array',
            'payments' => 'required|array|min:1',
            'payments.*.payment_method_id' => 'required|integer',
            'payments.*.tender_amount' => 'required|numeric|gt:0',
            'payments.*.reference_number' => 'sometimes|nullable|string',
            'notes' => 'sometimes|nullable|string',
            'table_id' => 'sometimes|nullable|integer',
            'table_number' => 'sometimes|nullable|string',
        ]);

        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveBranchId($request, $tenantId, isset($validated['branch_id']) ? (int) $validated['branch_id'] : null);
        $requestedWarehouseId = (int) ($validated['warehouse_id'] ?? 0);

        // OFF-03: Gudang wajib aktif dan milik cabang aktif (tanpa fallback ke gudang cabang lain)
        if ($requestedWarehouseId > 0) {
            $warehouse = \Illuminate\Support\Facades\DB::table('warehouses')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('id', $requestedWarehouseId)
                ->where('status', 'active')
                ->first();
        } else {
            $warehouse = \Illuminate\Support\Facades\DB::table('warehouses')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('status', 'active')
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->first();
        }

        if (!$warehouse) {
            return ApiResponse::error(
                title: 'Gudang Cabang Tidak Tersedia',
                message: 'Gudang tidak valid atau tidak ada gudang aktif pada cabang ini.',
                statusCode: 422,
                errorCode: 'ERR_WAREHOUSE_NOT_FOUND'
            );
        }

        $warehouseId = (int) $warehouse->id;

        $payload = array_merge($validated, [
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'warehouse_id' => $warehouseId,
            'user_id' => $user->id,
        ]);

        try {
            $sale = $this->posSalesService->checkout($payload);
        } catch (\RuntimeException $e) {
            return ApiResponse::error(
                title: 'Transaksi Kasir Ditolak',
                message: $e->getMessage(),
                statusCode: 422,
                errorCode: 'ERR_POS_CHECKOUT_REJECTED'
            );
        }

        // Bebaskan status meja jika transaksi kasir terkait meja restoran
        if (!empty($validated['table_id'])) {
            RestaurantTable::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', (int) $validated['table_id'])
                ->update([
                    'status' => 'available',
                    'customer_name' => null,
                    'current_cart' => null,
                    'active_sale_id' => $sale->id,
                ]);
        } elseif (!empty($validated['table_number'])) {
            RestaurantTable::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('table_number', $validated['table_number'])
                ->update([
                    'status' => 'available',
                    'customer_name' => null,
                    'current_cart' => null,
                    'active_sale_id' => $sale->id,
                ]);
        }

        return ApiResponse::success($sale, 'Transaksi penjualan berhasil diproses.', 201);
    }

    /**
     * Riwayat Transaksi Kasir
     */
    public function history(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveBranchId($request, $tenantId, $request->query('branch_id') ? (int) $request->query('branch_id') : null);

        $query = Sale::where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->with([
                'items',
                'customer',
                'recipient',
                'user:id,name',
                'receivable',
                'paymentAllocations.payment.paymentMethod',
            ])
            ->orderBy('id', 'desc');

        if ($request->filled('date')) {
            $query->whereDate('created_at', $request->query('date'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhere('id', 'like', "%{$search}%")
                  ->orWhere('notes', 'like', "%{$search}%")
                  ->orWhere('recipient_name', 'like', "%{$search}%")
                  ->orWhere('grand_total', 'like', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                         ->orWhere('phone', 'like', "%{$search}%");
                  })
                  ->orWhereHas('recipient', function ($rq) use ($search) {
                      $rq->where('name', 'like', "%{$search}%")
                         ->orWhere('phone', 'like', "%{$search}%")
                         ->orWhere('notes', 'like', "%{$search}%");
                  })
                  ->orWhereHas('user', function ($uq) use ($search) {
                      $uq->where('name', 'like', "%{$search}%");
                  })
                  ->orWhereHas('items', function ($iq) use ($search) {
                      $iq->where('product_name', 'like', "%{$search}%");
                  });
            });
        }

        $limit = $request->filled('search') ? 100 : 50;
        $sales = $query->limit($limit)->get()->map(function ($sale) {
            $methods = $sale->paymentAllocations
                ->map(fn ($alloc) => $alloc->payment?->paymentMethod?->name)
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($sale->receivable) {
                $methods[] = 'Tempo / Piutang';
            }

            $sale->setAttribute(
                'payment_method_label',
                count($methods) > 0 ? implode(' + ', $methods) : 'Tunai'
            );
            $sale->setAttribute('cashier_name', $sale->user?->name ?? 'Kasir Utama');
            return $sale;
        });

        return ApiResponse::success($sales, 'Daftar riwayat transaksi penjualan.');
    }

    private function resolveTenantId(Request $request): int
    {
        $context = app(\App\Core\Tenancy\TenantContext::class);
        if ($context->hasTenant()) {
            return $context->id();
        }

        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }

        return $tenantId;
    }

    private function resolveBranchId(Request $request, int $tenantId, ?int $requestedBranchId = null): int
    {
        $user = $request->user();
        $branchId = $requestedBranchId && $requestedBranchId > 0
            ? $requestedBranchId
            : (int) ($user?->resolveActiveBranchId() ?? 0);

        if ($branchId <= 0) {
            abort(400, 'Cabang tidak teridentifikasi.');
        }

        $belongsToTenant = \Illuminate\Support\Facades\DB::table('branches')
            ->where('id', $branchId)
            ->where('tenant_id', $tenantId)
            ->exists();

        if (!$belongsToTenant) {
            abort(403, 'Cabang bukan milik tenant aktif.');
        }

        if ($user && !$user->canAccessBranch($branchId, $tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke cabang ini.');
        }

        return $branchId;
    }
}
