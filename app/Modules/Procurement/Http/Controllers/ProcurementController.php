<?php

namespace App\Modules\Procurement\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Modules\Procurement\Application\Services\GoodsReceiptService;
use App\Modules\Procurement\Application\Services\PurchaseOrderService;
use App\Modules\Procurement\Application\Services\PurchaseReturnService;
use App\Modules\Procurement\Application\Services\SupplierInvoiceService;
use App\Modules\Procurement\Domain\Models\GoodsReceipt;
use App\Modules\Procurement\Domain\Models\PurchaseOrder;
use App\Modules\Procurement\Domain\Models\Supplier;
use App\Modules\Procurement\Domain\Models\SupplierInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ProcurementController
{
    public function __construct(
        protected PurchaseOrderService $poService,
        protected GoodsReceiptService $grService,
        protected SupplierInvoiceService $invoiceService,
        protected PurchaseReturnService $returnService
    ) {}

    /**
     * Daftar rekanan supplier
     * GET /api/v2/procurement/suppliers
     */
    public function suppliers(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $search = $request->query('q');

        $query = Supplier::withoutGlobalScopes()
            ->where('tenant_id', $tenantId);

        if (!$request->boolean('include_inactive')) {
            $query->where('is_active', true);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $suppliers = $query->paginate(20);

        return ApiResponse::success($suppliers, 'Daftar pemasok/supplier.');
    }

    /**
     * Daftarkan supplier baru
     * POST /api/v2/procurement/suppliers
     */
    public function storeSupplier(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'company_name' => ['nullable', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:100'],
            'address' => ['nullable', 'string'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
        ]);

        $tenantId = $this->resolveTenantId($request);
        $code = $validated['code'] ?? ('SUPP-' . strtoupper(Str::random(6)));

        $supplier = Supplier::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'code' => $code,
            'name' => $validated['name'],
            'company_name' => $validated['company_name'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'address' => $validated['address'] ?? null,
            'payment_terms_days' => $validated['payment_terms_days'] ?? 0,
            'credit_limit' => $validated['credit_limit'] ?? 0,
            'is_active' => true,
        ]);

        return ApiResponse::success($supplier, 'Supplier berhasil didaftarkan.', Response::HTTP_CREATED);
    }

    private function hasSupplierTransactions(int $tenantId, int $supplierId): bool
    {
        $tables = [
            'purchase_orders',
            'goods_receipts',
            'supplier_invoices',
            'purchase_returns',
            'supplier_advances',
            'supplier_credit_notes',
        ];

        foreach ($tables as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('tenant_id', $tenantId)->where('supplier_id', $supplierId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detail & riwayat transaksi supplier
     * GET /api/v2/procurement/suppliers/{id}
     */
    public function showSupplier(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $supplier = Supplier::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->firstOrFail();

        $orders = PurchaseOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('supplier_id', $id)
            ->orderByDesc('id')
            ->limit(15)
            ->get(['id', 'po_number', 'po_date', 'total_amount', 'status']);

        $invoices = SupplierInvoice::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('supplier_id', $id)
            ->orderByDesc('id')
            ->limit(15)
            ->get(['id', 'invoice_number', 'supplier_invoice_number', 'invoice_date', 'due_date', 'total_amount', 'outstanding_amount', 'status']);

        $totalOrders = PurchaseOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('supplier_id', $id)
            ->count();

        $totalOrderedAmount = (float) PurchaseOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('supplier_id', $id)
            ->sum('total_amount');

        $outstandingAmount = (float) SupplierInvoice::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('supplier_id', $id)
            ->sum('outstanding_amount');

        return ApiResponse::success([
            'supplier' => $supplier,
            'summary' => [
                'total_orders' => $totalOrders,
                'total_ordered_amount' => $totalOrderedAmount,
                'total_invoices' => $invoices->count(),
                'outstanding_amount' => $outstandingAmount,
                'can_hard_delete' => !$this->hasSupplierTransactions($tenantId, $id),
            ],
            'recent_orders' => $orders,
            'recent_invoices' => $invoices,
        ], 'Detail profil & riwayat supplier.');
    }

    /**
     * Perbarui data supplier
     * PUT /api/v2/procurement/suppliers/{id}
     */
    public function updateSupplier(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $supplier = Supplier::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->firstOrFail();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'company_name' => ['nullable', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:100'],
            'address' => ['nullable', 'string'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
        ]);

        $supplier->update([
            'code' => $validated['code'] ?? $supplier->code,
            'name' => $validated['name'],
            'company_name' => $validated['company_name'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'address' => $validated['address'] ?? null,
            'payment_terms_days' => $validated['payment_terms_days'] ?? 0,
            'credit_limit' => $validated['credit_limit'] ?? 0,
        ]);

        return ApiResponse::success($supplier->fresh(), 'Data supplier berhasil diperbarui.');
    }

    /**
     * Aktifkan / nonaktifkan supplier
     * POST /api/v2/procurement/suppliers/{id}/toggle-status
     */
    public function toggleSupplierStatus(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $supplier = Supplier::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->firstOrFail();

        $supplier->is_active = !$supplier->is_active;
        $supplier->save();

        return ApiResponse::success(
            $supplier,
            $supplier->is_active ? 'Supplier berhasil diaktifkan kembali.' : 'Supplier berhasil dinonaktifkan (diarsipkan).'
        );
    }

    /**
     * Hapus permanen (hard delete) supplier yang belum pernah bertransaksi
     * DELETE /api/v2/procurement/suppliers/{id}
     */
    public function destroySupplier(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $supplier = Supplier::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->firstOrFail();

        if ($this->hasSupplierTransactions($tenantId, $id)) {
            return ApiResponse::error(
                title: 'Supplier Memiliki Riwayat Transaksi',
                message: 'Supplier yang sudah memiliki PO, penerimaan barang, atau faktur tidak dapat dihapus permanen. Gunakan fitur Nonaktifkan untuk mengarsipkannya.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_SUPPLIER_HAS_TRANSACTIONS'
            );
        }

        $supplierName = $supplier->name;
        $supplier->forceDelete();

        return ApiResponse::success(['id' => $id], "Supplier \"{$supplierName}\" berhasil dihapus permanen.");
    }

    /**
     * Buat Purchase Order
     * POST /api/v2/procurement/orders
     */
    public function createOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_variant_id' => ['required', 'integer'],
            'items.*.unit_id' => ['nullable', 'integer'],
            'items.*.ordered_qty' => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'expected_delivery_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveBranchId($request, $tenantId);
        $user = $request->user();

        try {
            $po = $this->poService->createPurchaseOrder(
                tenantId: $tenantId,
                branchId: $branchId,
                supplierId: (int) $validated['supplier_id'],
                items: $validated['items'],
                expectedDeliveryDate: $validated['expected_delivery_date'] ?? null,
                notes: $validated['notes'] ?? null,
                userId: $user?->id
            );
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return ApiResponse::error('Gagal Membuat Purchase Order', $e->getMessage(), 422, 'ERR_PO_CREATE_FAILED');
        }

        return ApiResponse::success($po, 'Purchase Order berhasil diterbitkan.', Response::HTTP_CREATED);
    }

    /**
     * Daftar Purchase Orders
     * GET /api/v2/procurement/orders
     */
    public function orders(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $scope = $this->resolveBranchScope(
            $request,
            $tenantId,
            $request->header('X-Branch-ID') ?? $request->query('branch_id')
        );

        $query = PurchaseOrder::withoutGlobalScopes()
            ->with(['supplier', 'items.variant.product', 'items.unit'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id');

        if ($scope['branch_id'] !== null) {
            $query->where('branch_id', $scope['branch_id']);
        } elseif ($scope['allowed_branch_ids'] !== null) {
            if (empty($scope['allowed_branch_ids'])) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('branch_id', $scope['allowed_branch_ids']);
            }
        }

        $orders = $query->paginate(20);

        return ApiResponse::success($orders, 'Daftar Purchase Orders.');
    }

    /**
     * Detail Purchase Order
     * GET /api/v2/procurement/orders/{id}
     */
    public function showOrder(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        $order = PurchaseOrder::withoutGlobalScopes()
            ->with(['supplier', 'items.variant.product', 'items.unit'])
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->firstOrFail();

        if ($user && !$user->canAccessBranch((int) $order->branch_id, $tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke Purchase Order cabang ini.');
        }

        return ApiResponse::success($order, 'Detail Purchase Order.');
    }

    /**
     * Daftar Riwayat Penerimaan Barang (Goods Receipts)
     * GET /api/v2/procurement/receipts
     */
    public function receipts(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $scope = $this->resolveBranchScope(
            $request,
            $tenantId,
            $request->header('X-Branch-ID') ?? $request->query('branch_id')
        );

        $query = GoodsReceipt::withoutGlobalScopes()
            ->with(['supplier', 'warehouse', 'purchaseOrder', 'items.variant.product'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id');

        if ($scope['branch_id'] !== null) {
            $query->where('branch_id', $scope['branch_id']);
        } elseif ($scope['allowed_branch_ids'] !== null) {
            if (empty($scope['allowed_branch_ids'])) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('branch_id', $scope['allowed_branch_ids']);
            }
        }

        $receipts = $query->paginate(20);

        return ApiResponse::success($receipts, 'Daftar Penerimaan Barang.');
    }

    /**
     * Terima barang fisik dari PO (Goods Receipt) & Alokasi Landed Cost
     * POST /api/v2/procurement/receipts
     */
    public function receiveGoods(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'purchase_order_id' => ['required', 'integer'],
            'warehouse_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_order_item_id' => ['required', 'integer'],
            'items.*.received_qty' => ['required', 'numeric', 'min:0.0001'],
            'items.*.rejected_qty' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'delivery_order_number' => ['nullable', 'string', 'max:100'],
            'landed_cost' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        $po = PurchaseOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', (int) $validated['purchase_order_id'])
            ->firstOrFail();

        if ($user && !$user->canAccessBranch((int) $po->branch_id, $tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses untuk menerima barang pada cabang Purchase Order ini.');
        }

        $warehouse = DB::table('warehouses')
            ->where('id', (int) $validated['warehouse_id'])
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->first();

        if (!$warehouse) {
            abort(422, 'Gudang penerimaan tidak ditemukan atau tidak aktif pada toko ini.');
        }

        $hasBranchMapping = DB::table('branch_warehouse')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', (int) $po->branch_id)
            ->where('warehouse_id', (int) $warehouse->id)
            ->where('status', 'active')
            ->exists();

        if (!$hasBranchMapping) {
            abort(422, 'Gudang penerimaan tidak terhubung aktif dengan cabang pada Purchase Order.');
        }

        if ($user && !$user->canAccessWarehouse((int) $warehouse->id, (int) $po->branch_id, $tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke gudang penerimaan untuk cabang ini.');
        }

        $gr = $this->grService->receiveFromPurchaseOrder(
            tenantId: $tenantId,
            purchaseOrderId: (int) $po->id,
            warehouseId: (int) $warehouse->id,
            receivedItems: $validated['items'],
            deliveryOrderNumber: $validated['delivery_order_number'] ?? null,
            userId: $user?->id,
            notes: $validated['notes'] ?? null,
            landedCost: (float) ($validated['landed_cost'] ?? 0.0)
        );

        return ApiResponse::success($gr, 'Barang fisik berhasil diterima dan stok persediaan telah diperbarui.', Response::HTTP_CREATED);
    }

    /**
     * Daftar Faktur Tagihan Supplier (Bills)
     * GET /api/v2/procurement/invoices
     */
    public function invoices(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $supplierId = $request->query('supplier_id') ? (int) $request->query('supplier_id') : null;
        $status = $request->query('status');
        $search = $request->query('q');

        $invoices = $this->invoiceService->getInvoices(
            tenantId: $tenantId,
            supplierId: $supplierId,
            status: $status,
            search: $search,
            perPage: (int) $request->query('per_page', 20)
        );

        return ApiResponse::success($invoices, 'Daftar Faktur Tagihan Supplier (Accounts Payable).');
    }

    /**
     * Catat Faktur Tagihan Supplier Baru (3-Way Matching)
     * POST /api/v2/procurement/invoices
     */
    public function storeInvoice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'supplier_invoice_number' => ['required', 'string', 'max:100'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['required', 'date'],
            'purchase_order_id' => ['nullable', 'integer'],
            'goods_receipt_ids' => ['nullable', 'array'],
            'goods_receipt_ids.*' => ['integer'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.goods_receipt_item_id' => ['nullable', 'integer'],
            'items.*.product_variant_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'tax_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveBranchId($request, $tenantId);
        $user = $request->user();

        try {
            $invoice = $this->invoiceService->createSupplierInvoice(
                tenantId: $tenantId,
                branchId: $branchId,
                supplierId: (int) $validated['supplier_id'],
                supplierInvoiceNumber: $validated['supplier_invoice_number'],
                invoiceDate: $validated['invoice_date'],
                dueDate: $validated['due_date'],
                purchaseOrderId: isset($validated['purchase_order_id']) ? (int) $validated['purchase_order_id'] : null,
                items: $validated['items'],
                goodsReceiptIds: $validated['goods_receipt_ids'] ?? [],
                discountAmount: (float) ($validated['discount_amount'] ?? 0.0),
                taxAmount: (float) ($validated['tax_amount'] ?? 0.0),
                notes: $validated['notes'] ?? null,
                userId: $user?->id
            );
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return ApiResponse::error('Gagal Membuat Faktur Pemasok', $e->getMessage(), 422, 'ERR_INVOICE_CREATE_FAILED');
        }

        return ApiResponse::success($invoice, 'Faktur tagihan pemasok berhasil diterbitkan dan kewajiban utang usaha telah dicatat.', Response::HTTP_CREATED);
    }

    /**
     * Detail Faktur Tagihan Supplier
     * GET /api/v2/procurement/invoices/{id}
     */
    public function showInvoice(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $invoice = $this->invoiceService->getInvoiceDetail($tenantId, $id);

        return ApiResponse::success($invoice, 'Detail Faktur Tagihan Supplier.');
    }

    /**
     * Catat Biaya Landed Cost Tambahan ke Goods Receipt
     * POST /api/v2/procurement/receipts/{id}/landed-costs
     */
    public function recordLandedCost(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'cost_type' => ['required', 'in:freight,customs,insurance,handling,other'],
            'cost_name' => ['required', 'string', 'max:150'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'allocation_method' => ['nullable', 'in:value,quantity,weight,volume'],
        ]);

        $tenantId = $this->resolveTenantId($request);

        $landedCost = $this->invoiceService->recordLandedCost(
            tenantId: $tenantId,
            goodsReceiptId: $id,
            costType: $validated['cost_type'],
            costName: $validated['cost_name'],
            amount: (float) $validated['amount'],
            allocationMethod: $validated['allocation_method'] ?? 'value'
        );

        return ApiResponse::success($landedCost, 'Biaya landed cost berhasil dicatat dan dialokasikan ke barang penerimaan.', Response::HTTP_CREATED);
    }

    /**
     * Setujui Purchase Order yang berstatus pending_approval / draft (BF-PROC-001)
     * POST /api/v2/procurement/orders/{id}/approve
     */
    public function approveOrder(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        try {
            $po = $this->poService->approvePurchaseOrder($tenantId, $id, (int) $user->id);
        } catch (\RuntimeException $e) {
            return ApiResponse::error('Gagal Menyetujui PO', $e->getMessage(), 422, 'ERR_PO_APPROVE_FAILED');
        }

        return ApiResponse::success($po, 'Purchase Order berhasil disetujui.');
    }

    /**
     * Batalkan Purchase Order yang belum diterima (BF-PROC-001)
     * POST /api/v2/procurement/orders/{id}/cancel
     */
    public function cancelOrder(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $po = $this->poService->cancelPurchaseOrder($tenantId, $id, $validated['reason'] ?? null);
        } catch (\RuntimeException $e) {
            return ApiResponse::error('Gagal Membatalkan PO', $e->getMessage(), 422, 'ERR_PO_CANCEL_FAILED');
        }

        return ApiResponse::success($po, 'Purchase Order berhasil dibatalkan.');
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

    private function resolveBranchId(Request $request, int $tenantId): int
    {
        $user = $request->user();
        $branchId = (int) ($request->header('X-Branch-ID') ?? $user?->resolveActiveBranchId() ?? 0);

        if ($branchId <= 0) {
            abort(400, 'Cabang tidak teridentifikasi.');
        }

        if ($user && !$user->canAccessBranch($branchId, $tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke cabang ini.');
        }

        return $branchId;
    }

    /**
     * Daftar Retur Pembelian (Purchase Returns)
     * GET /api/v2/procurement/returns
     */
    public function returns(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $scope = $this->resolveBranchScope(
            $request,
            $tenantId,
            $request->header('X-Branch-ID') ?? $request->query('branch_id')
        );

        $returns = $this->returnService->listReturns(
            tenantId: $tenantId,
            branchId: $scope['branch_id'],
            allowedBranchIds: $scope['allowed_branch_ids'],
            supplierId: $request->query('supplier_id') ? (int) $request->query('supplier_id') : null,
            status: $request->query('status')
        );

        return ApiResponse::success($returns, 'Daftar retur pembelian.');
    }

    /**
     * Buat Retur Pembelian Baru
     * POST /api/v2/procurement/returns
     */
    public function storeReturn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'warehouse_id' => ['required', 'integer'],
            'goods_receipt_id' => ['nullable', 'integer'],
            'return_date' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.reason' => ['nullable', 'string', 'max:255'],
        ]);

        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveBranchId($request, $tenantId);
        $user = $request->user();

        if ($user && !$user->canAccessWarehouse((int) $validated['warehouse_id'], $branchId, $tenantId)) {
            return ApiResponse::error('Akses Gudang Ditolak', 'Anda tidak memiliki akses ke gudang yang dipilih.', 403, 'ERR_FORBIDDEN_WAREHOUSE_ACCESS');
        }

        try {
            $ret = $this->returnService->createPurchaseReturn(
                tenantId: $tenantId,
                branchId: $branchId,
                warehouseId: (int) $validated['warehouse_id'],
                supplierId: (int) $validated['supplier_id'],
                items: $validated['items'],
                goodsReceiptId: isset($validated['goods_receipt_id']) ? (int) $validated['goods_receipt_id'] : null,
                returnDate: $validated['return_date'] ?? null,
                reason: $validated['reason'] ?? null,
                userId: $user?->id
            );
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return ApiResponse::error('Gagal Membuat Retur Pembelian', $e->getMessage(), 422, 'ERR_PURCHASE_RETURN_CREATE_FAILED');
        }

        return ApiResponse::success($ret, 'Draft retur pembelian berhasil dibuat.', Response::HTTP_CREATED);
    }

    public function approveReturn(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        try {
            $ret = $this->returnService->approvePurchaseReturn($tenantId, $id, $user?->id);
        } catch (\RuntimeException $e) {
            return ApiResponse::error('Gagal Menyetujui Retur Pembelian', $e->getMessage(), 422, 'ERR_PURCHASE_RETURN_APPROVE_FAILED');
        }

        return ApiResponse::success($ret, 'Retur pembelian berhasil disetujui.');
    }

    public function completeReturn(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        try {
            $ret = $this->returnService->completePurchaseReturn($tenantId, $id, $user?->id);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ApiResponse::error('Stok Tidak Mencukupi', collect($e->errors())->flatten()->first() ?: $e->getMessage(), 422, 'ERR_INSUFFICIENT_STOCK');
        } catch (\RuntimeException $e) {
            return ApiResponse::error('Gagal Menyelesaikan Retur Pembelian', $e->getMessage(), 422, 'ERR_PURCHASE_RETURN_COMPLETE_FAILED');
        }

        return ApiResponse::success($ret, 'Retur pembelian selesai: stok dikurangi dan akuntansi diperbarui.');
    }

    public function cancelReturn(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        try {
            $ret = $this->returnService->cancelPurchaseReturn($tenantId, $id, $user?->id);
        } catch (\RuntimeException $e) {
            return ApiResponse::error('Gagal Membatalkan Retur Pembelian', $e->getMessage(), 422, 'ERR_PURCHASE_RETURN_CANCEL_FAILED');
        }

        return ApiResponse::success($ret, 'Retur pembelian dibatalkan.');
    }

    public function creditNotes(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $notes = $this->returnService->listCreditNotes(
            tenantId: $tenantId,
            supplierId: $request->query('supplier_id') ? (int) $request->query('supplier_id') : null,
            status: $request->query('status')
        );

        return ApiResponse::success($notes, 'Daftar nota kredit pemasok.');
    }

    public function redeemCreditNote(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        $validated = $request->validate([
            'payable_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = app(\App\Modules\Finance\Application\Services\AccountsPayableService::class)->redeemCreditNote(
                tenantId: $tenantId,
                creditNoteId: $id,
                payableId: (int) $validated['payable_id'],
                amount: (float) $validated['amount'],
                userId: $user?->id,
                idempotencyKey: $validated['idempotency_key'] ?? $request->header('X-Idempotency-Key'),
                notes: $validated['notes'] ?? null
            );
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return ApiResponse::error('Tidak Ditemukan', 'Nota kredit atau tagihan hutang tidak ditemukan.', 404, 'ERR_CREDIT_NOTE_NOT_FOUND');
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return ApiResponse::error('Gagal Menggunakan Nota Kredit', $e->getMessage(), 422, 'ERR_CREDIT_NOTE_REDEEM_FAILED');
        }

        return ApiResponse::success($result, 'Nota kredit pemasok berhasil digunakan.');
    }

    public function creditNoteRedemptions(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $rows = \App\Modules\Procurement\Domain\Models\SupplierCreditNoteRedemption::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('supplier_credit_note_id', $id)
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success($rows, 'Riwayat penggunaan nota kredit pemasok.');
    }

    /**
     * Resolusi cakupan cabang untuk daftar PO dan penerimaan barang.
     *
     * @return array{branch_id: int|null, allowed_branch_ids: array<int, int>|null}
     */
    private function resolveBranchScope(Request $request, int $tenantId, mixed $rawBranch = null): array
    {
        $user = $request->user();

        if ($rawBranch !== null && $rawBranch !== '' && $rawBranch !== 'all') {
            $branchId = (int) $rawBranch;
            if ($branchId <= 0) {
                abort(403, 'Cabang tidak valid.');
            }
            if ($user && !$user->canAccessBranch($branchId, $tenantId)) {
                abort(403, 'Akun Anda tidak memiliki akses ke cabang ini.');
            }

            return [
                'branch_id' => $branchId,
                'allowed_branch_ids' => [$branchId],
            ];
        }

        $allowed = $user ? $user->accessibleBranchIds($tenantId) : null;
        if ($allowed === null) {
            return [
                'branch_id' => null,
                'allowed_branch_ids' => null,
            ];
        }

        return [
            'branch_id' => count($allowed) === 1 ? $allowed[0] : null,
            'allowed_branch_ids' => $allowed,
        ];
    }
}
