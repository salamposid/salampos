<?php

namespace App\Modules\Omnichannel\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Omnichannel\Application\Services\OmnichannelOrderService;
use App\Modules\Omnichannel\Domain\Models\ChannelSyncLog;
use App\Modules\Omnichannel\Domain\Models\OnlineStore;
use App\Modules\Omnichannel\Domain\Models\SalesChannel;
use App\Modules\Omnichannel\Domain\Models\SalesChannelAccount;
use App\Modules\Omnichannel\Domain\Models\SalesOrder;
use App\Modules\Omnichannel\Domain\Models\SalesOrderPaymentProof;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class OmnichannelOrderController extends Controller
{
    public function __construct(
        protected OmnichannelOrderService $orderService
    ) {}

    /**
     * Daftar Pesanan Masuk Lintas Saluran (Omnichannel Orders)
     * GET /api/v2/omnichannel/orders
     */
    public function orders(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $status = $request->query('status');
        $search = $request->query('q');
        $period = (string) ($request->query('period') ?? 'all');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $baseQuery = SalesOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId);

        if ($search) {
            $baseQuery->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_phone', 'like', "%{$search}%");
            });
        }

        $now = now();
        if ($period === 'today') {
            $baseQuery->whereBetween('created_at', [$now->copy()->startOfDay(), $now->copy()->endOfDay()]);
        } elseif ($period === '2d') {
            $baseQuery->whereBetween('created_at', [$now->copy()->subDay()->startOfDay(), $now->copy()->endOfDay()]);
        } elseif ($period === '7d') {
            $baseQuery->whereBetween('created_at', [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay()]);
        } elseif ($period === '30d') {
            $baseQuery->whereBetween('created_at', [$now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay()]);
        } elseif ($period === 'custom') {
            if ($startDate) {
                $baseQuery->whereDate('created_at', '>=', $startDate);
            }
            if ($endDate) {
                $baseQuery->whereDate('created_at', '<=', $endDate);
            }
        }

        $rawCounts = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $statusCounts = ['all' => 0];
        foreach (['pending', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled'] as $st) {
            $count = (int) ($rawCounts[$st] ?? 0);
            $statusCounts[$st] = $count;
            $statusCounts['all'] += $count;
        }

        $query = (clone $baseQuery)
            ->with(['items.variant.product', 'customer', 'onlineStore', 'paymentProofs.verifiedByUser:id,name'])
            ->latest('id');

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        $orders = $query->paginate(20);
        $payload = $orders->toArray();
        $payload['status_counts'] = $statusCounts;

        return ApiResponse::success($payload, 'Daftar pesanan omnichannel berhasil dimuat.');
    }

    /**
     * Buat Pesanan Masuk Online & Lakukan Reservasi Stok
     * POST /api/v2/omnichannel/orders
     */
    public function createOrder(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'online_store_id' => 'sometimes|nullable|integer',
            'warehouse_id' => 'required|integer',
            'customer_id' => 'sometimes|nullable|integer',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'sometimes|nullable|string',
            'customer_email' => 'sometimes|nullable|email',
            'shipping_address' => 'sometimes|nullable|string',
            'shipping_city' => 'sometimes|nullable|string',
            'shipping_postal_code' => 'sometimes|nullable|string',
            'shipping_cost' => 'sometimes|numeric|min:0',
            'payment_method' => 'sometimes|string',
            'items' => 'required|array|min:1',
            'items.*.product_variant_id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.discount_amount' => 'sometimes|numeric|min:0',
            'notes' => 'sometimes|nullable|string',
        ]);

        $payload = array_merge($validated, [
            'tenant_id' => $user->tenant_id,
        ]);

        $order = $this->orderService->createOnlineOrder($payload);

        return ApiResponse::success($order, 'Pesanan online berhasil dibuat dan stok direservasi.', 201);
    }

    /**
     * Konfirmasi Pesanan Online & Eksekusi Mutasi Stok Penjualan
     * POST /api/v2/omnichannel/orders/{id}/confirm
     */
    public function confirmOrder(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);

        // Cabang, gudang, dan metode pembayaran wajib milik tenant pemanggil
        $validated = $request->validate([
            'branch_id' => ['sometimes', 'integer', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
            'payment_method_id' => ['sometimes', 'nullable', 'integer', Rule::exists('payment_methods', 'id')->where('tenant_id', $tenantId)],
            'cashier_shift_id' => 'sometimes|nullable|integer',
            'marketplace_fee_amount' => 'sometimes|numeric|min:0',
            'tax_withheld_amount' => 'sometimes|numeric|min:0',
            'tax_mode' => 'sometimes|in:store_tax,withheld_by_marketplace,non_taxable',
        ]);

        $omniSettings = $this->readOmnichannelSettings($tenantId);
        $branchId = !empty($validated['branch_id'])
            ? (int) $validated['branch_id']
            : $this->tenantBranchId($tenantId, (int) ($omniSettings['default_branch_id'] ?? 0));
        $warehouseId = (int) $validated['warehouse_id'];
        $paymentMethodId = !empty($validated['payment_method_id']) ? (int) $validated['payment_method_id'] : null;
        $cashierShiftId = !empty($validated['cashier_shift_id']) ? (int) $validated['cashier_shift_id'] : null;
        $marketplaceFeeAmount = (float) ($validated['marketplace_fee_amount'] ?? 0);
        $taxWithheldAmount = (float) ($validated['tax_withheld_amount'] ?? 0);
        $taxMode = (string) ($validated['tax_mode'] ?? 'store_tax');

        $result = $this->orderService->confirmOrder(
            tenantId: $tenantId,
            orderId: $id,
            branchId: $branchId,
            warehouseId: $warehouseId,
            userId: $user->id,
            paymentMethodId: $paymentMethodId,
            cashierShiftId: $cashierShiftId,
            marketplaceFeeAmount: $marketplaceFeeAmount,
            taxWithheldAmount: $taxWithheldAmount,
            taxMode: $taxMode
        );

        return ApiResponse::success($result, 'Pesanan online berhasil dikonfirmasi dan dokumen penjualan diterbitkan.');
    }

    /**
     * Batalkan Pesanan Online & Lepas Reservasi Stok
     * POST /api/v2/omnichannel/orders/{id}/cancel
     */
    public function cancelOrder(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();
        $role = strtolower((string) ($user?->role ?? 'cashier'));
        $isManager = in_array($role, ['owner', 'admin', 'super_admin', 'supervisor', 'finance'], true);
        if (!$isManager) {
            $settings = $this->readOmnichannelSettings($tenantId);
            $designatedIds = array_map('intval', $settings['designated_user_ids'] ?? []);
            $isHandler = $settings['cashier_handler_mode'] === 'all_cashiers'
                || in_array((int) ($user?->id ?? 0), $designatedIds, true);
            if (!$isHandler) {
                return ApiResponse::error(
                    title: 'Akses Ditolak',
                    message: 'Anda tidak memiliki izin untuk membatalkan pesanan online.',
                    statusCode: 403,
                    errorCode: 'ERR_FORBIDDEN'
                );
            }
        }

        try {
            $order = $this->orderService->cancelOrder(
                tenantId: $tenantId,
                orderId: $id
            );
        } catch (\RuntimeException $e) {
            return ApiResponse::error(
                title: 'Gagal Membatalkan Pesanan',
                message: $e->getMessage(),
                statusCode: 422,
                errorCode: 'ERR_ORDER_CANCEL_FAILED'
            );
        }

        return ApiResponse::success($order, 'Pesanan online berhasil dibatalkan dan reservasi stok dilepaskan.');
    }

    /**
     * Daftar Saluran Penjualan Aktif & Marketplace (Tanpa POS Fisik)
     * GET /api/v2/omnichannel/channels
     */
    public function channels(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);

        // Pastikan 5 saluran default ada untuk tenant
        $this->ensureDefaultChannels($tenantId);

        // Hapus saluran POS fisik dari daftar saluran omnichannel
        SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('channel_type', 'pos')
            ->delete();

        $permanentCodes = ['WEBSTORE', 'shopee', 'tokopedia', 'tiktok', 'whatsapp'];
        $channelRules = $this->readChannelRules($tenantId);

        $channels = SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('channel_type', '!=', 'pos')
            ->orderBy('id')
            ->get()
            ->map(function (SalesChannel $ch) use ($permanentCodes, $channelRules) {
                $rule = $channelRules[(string) $ch->id] ?? [];
                return array_merge($ch->toArray(), [
                    'is_default' => in_array($ch->code, $permanentCodes, true),
                    'fee_percent' => (float) ($rule['fee_percent'] ?? 0),
                    'fixed_fee' => (float) ($rule['fixed_fee'] ?? 0),
                    'tax_mode' => (string) ($rule['tax_mode'] ?? 'store_tax'),
                ]);
            });

        return ApiResponse::success($channels, 'Daftar saluran penjualan omnichannel.');
    }

    /**
     * Simpan Aturan Biaya Tambahan & Mode Pajak Per Saluran
     * POST /api/v2/omnichannel/channels/{id}/rules
     */
    public function updateChannelRules(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $channel = SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('id', $id)
            ->firstOrFail();

        $validated = $request->validate([
            'fee_percent' => 'required|numeric|min:0|max:100',
            'fixed_fee' => 'required|numeric|min:0',
            'tax_mode' => 'required|in:store_tax,withheld_by_marketplace,non_taxable',
        ]);

        $rules = $this->readChannelRules($tenantId);
        $rules[(string) $channel->id] = [
            'fee_percent' => (float) $validated['fee_percent'],
            'fixed_fee' => (float) $validated['fixed_fee'],
            'tax_mode' => (string) $validated['tax_mode'],
        ];

        DB::table('tenant_settings')->updateOrInsert(
            ['tenant_id' => $tenantId, 'setting_key' => 'omnichannel_channel_rules'],
            [
                'setting_value' => json_encode($rules, JSON_UNESCAPED_UNICODE),
                'setting_type' => 'json',
                'is_encrypted' => false,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return ApiResponse::success(
            array_merge($channel->toArray(), $rules[(string) $channel->id]),
            "Aturan biaya & pajak {$channel->name} berhasil disimpan."
        );
    }

    protected function readChannelRules(int $tenantId): array
    {
        $row = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'omnichannel_channel_rules')
            ->first();

        if (!$row || empty($row->setting_value)) {
            return [];
        }

        $decoded = json_decode((string) $row->setting_value, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Daftar Pemetaan SKU Marketplace -> Produk Varian Gudang
     * GET /api/v2/omnichannel/channels/{id}/sku-mappings
     */
    public function getChannelSkuMappings(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $channel = SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('id', $id)
            ->firstOrFail();

        $variants = DB::table('product_variants as pv')
            ->join('products as p', 'pv.product_id', '=', 'p.id')
            ->where('p.tenant_id', $tenantId)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->select('pv.id as product_variant_id', 'p.product_name', 'pv.variant_name', 'pv.sku')
            ->orderBy('p.product_name')
            ->get();

        $variantMap = $variants->keyBy('product_variant_id');
        $allMappings = $this->readSkuMappings($tenantId);
        $channelMap = $allMappings[(string) $channel->id] ?? [];

        $mappings = collect($channelMap)->map(function ($variantId, $externalSku) use ($variantMap) {
            $v = $variantMap->get((int) $variantId);
            return [
                'external_sku' => (string) $externalSku,
                'product_variant_id' => (int) $variantId,
                'product_name' => $v->product_name ?? "Varian #{$variantId}",
                'internal_sku' => $v->sku ?? '-',
            ];
        })->values();

        return ApiResponse::success([
            'channel' => $channel,
            'mappings' => $mappings,
            'variants' => $variants,
        ], 'Pemetaan SKU saluran berhasil dimuat.');
    }

    /**
     * Simpan Pemetaan SKU Marketplace -> Produk Varian Gudang
     * POST /api/v2/omnichannel/channels/{id}/sku-mappings
     */
    public function saveChannelSkuMapping(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $channel = SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('id', $id)
            ->firstOrFail();

        $validated = $request->validate([
            'external_sku' => 'required|string|max:100',
            'product_variant_id' => 'required|integer|min:1',
        ]);

        $extSku = strtoupper(trim($validated['external_sku']));
        $allMappings = $this->readSkuMappings($tenantId);
        $channelKey = (string) $channel->id;
        if (!isset($allMappings[$channelKey]) || !is_array($allMappings[$channelKey])) {
            $allMappings[$channelKey] = [];
        }
        $allMappings[$channelKey][$extSku] = (int) $validated['product_variant_id'];

        $this->writeSkuMappings($tenantId, $allMappings);

        return ApiResponse::success([
            'external_sku' => $extSku,
            'product_variant_id' => (int) $validated['product_variant_id'],
        ], "Pemetaan SKU {$extSku} berhasil disimpan.");
    }

    /**
     * Hapus Pemetaan SKU Saluran
     * DELETE /api/v2/omnichannel/channels/{id}/sku-mappings
     */
    public function deleteChannelSkuMapping(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $extSku = strtoupper(trim((string) ($request->query('external_sku') ?? $request->input('external_sku') ?? '')));

        $allMappings = $this->readSkuMappings($tenantId);
        $channelKey = (string) $id;
        if (isset($allMappings[$channelKey][$extSku])) {
            unset($allMappings[$channelKey][$extSku]);
            $this->writeSkuMappings($tenantId, $allMappings);
        }

        return ApiResponse::success(null, "Pemetaan SKU {$extSku} berhasil dihapus.");
    }

    protected function readSkuMappings(int $tenantId): array
    {
        $row = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'omnichannel_sku_mappings')
            ->first();

        if (!$row || empty($row->setting_value)) {
            return [];
        }

        $decoded = json_decode((string) $row->setting_value, true);
        return is_array($decoded) ? $decoded : [];
    }

    protected function writeSkuMappings(int $tenantId, array $mappings): void
    {
        DB::table('tenant_settings')->updateOrInsert(
            ['tenant_id' => $tenantId, 'setting_key' => 'omnichannel_sku_mappings'],
            [
                'setting_value' => json_encode($mappings, JSON_UNESCAPED_UNICODE),
                'setting_type' => 'json',
                'is_encrypted' => false,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    /**
     * Tambah Saluran Penjualan Tambahan (Kustom)
     * POST /api/v2/omnichannel/channels
     */
    public function createChannel(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'channel_type' => 'required|in:marketplace,social_commerce,webstore',
            'code' => 'nullable|string|max:50',
        ]);

        $baseCode = Str::slug(($validated['code'] ?? '') ?: $validated['name'], '_');
        if ($baseCode === '') {
            $baseCode = 'channel_' . strtolower(Str::random(4));
        }

        $code = $baseCode;
        $suffix = 1;
        while (
            SalesChannel::withoutGlobalScopes()
                ->withTrashed()
                ->where('tenant_id', $tenantId)
                ->where('code', $code)
                ->exists()
        ) {
            $code = $baseCode . '_' . $suffix++;
        }

        $channel = SalesChannel::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'code' => $code,
            'name' => trim($validated['name']),
            'channel_type' => $validated['channel_type'],
            'is_active' => true,
        ]);

        return ApiResponse::success(
            array_merge($channel->toArray(), ['is_default' => false]),
            "Saluran {$channel->name} berhasil ditambahkan.",
            201
        );
    }

    /**
     * Hapus Saluran Penjualan Tambahan (5 Saluran Permanen Tidak Dapat Dihapus)
     * DELETE /api/v2/omnichannel/channels/{id}
     */
    public function deleteChannel(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $channel = SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('id', $id)
            ->firstOrFail();

        $permanentCodes = ['WEBSTORE', 'shopee', 'tokopedia', 'tiktok', 'whatsapp'];
        if (in_array($channel->code, $permanentCodes, true)) {
            return ApiResponse::error(
                title: 'Tidak Dapat Dihapus',
                message: '5 saluran bawaan permanen tidak dapat dihapus. Anda dapat menonaktifkannya lewat toggle.',
                statusCode: 422
            );
        }

        $channel->delete();

        return ApiResponse::success(null, "Saluran {$channel->name} berhasil dihapus.");
    }

    /**
     * Toggle status aktif saluran penjualan
     * POST /api/v2/omnichannel/channels/{id}/toggle
     */
    public function toggleChannel(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);

        $channel = SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('id', $id)
            ->firstOrFail();

        $channel->update([
            'is_active' => !$channel->is_active,
        ]);

        $statusStr = $channel->is_active ? 'diaktifkan' : 'dinonaktifkan';
        return ApiResponse::success($channel, "Saluran {$channel->name} berhasil {$statusStr}.");
    }

    /**
     * Eksekusi Sinkronisasi Katalog & Stok Marketplace
     * POST /api/v2/omnichannel/sync
     */
    public function syncChannels(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        $settings = $this->readOmnichannelSettings($tenantId);
        $warehouseId = (int) ($settings['default_warehouse_id'] ?? 1);

        $stockCount = (int) DB::table('inventory_balances')
            ->where('tenant_id', $tenantId)
            ->when($warehouseId > 0, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->count();

        $accounts = SalesChannelAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get();

        if ($accounts->isEmpty()) {
            $this->ensureDefaultChannels($tenantId);
            $firstChannel = SalesChannel::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->first();
            if ($firstChannel) {
                $accounts = collect([
                    SalesChannelAccount::withoutGlobalScopes()->create([
                        'tenant_id' => $tenantId,
                        'sales_channel_id' => $firstChannel->id,
                        'account_name' => 'Official Store',
                        'external_shop_id' => 'SHOP-' . strtoupper(Str::random(6)),
                        'is_active' => true,
                    ]),
                ]);
            }
        }

        $logs = [];
        foreach ($accounts as $account) {
            $logs[] = ChannelSyncLog::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'sales_channel_account_id' => $account->id,
                'sync_type' => 'local_inventory_snapshot',
                'status' => 'local_only',
                'records_synced' => $stockCount,
                'records_failed' => 0,
                'error_details' => 'Mode Connector Lokal / Webhook (Beta): snapshot stok lokal dicatat; sinkronisasi Open API eksternal marketplace belum diaktifkan.',
                'started_at' => now()->subSeconds(1),
                'finished_at' => now(),
            ]);
        }

        return ApiResponse::success([
            'logs' => $logs,
            'mode' => 'local_webhook_beta',
            'external_api_synced' => false,
            'synced_accounts' => count($logs),
            'records_synced' => $stockCount,
            'synced_at' => now()->toIso8601String(),
            'message' => "Snapshot stok lokal ({$stockCount} SKU) dicatat untuk " . count($logs) . " akun. Integrasi Open API eksternal marketplace masih dalam mode Connector Lokal / Webhook (Beta).",
        ], 'Snapshot stok lokal omnichannel berhasil dicatat (Mode Beta).');
    }

    /**
     * Daftar Akun Saluran & Marketplace Terhubung
     * GET /api/v2/omnichannel/accounts
     */
    public function accounts(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $this->ensureDefaultChannels($tenantId);

        $accounts = SalesChannelAccount::withoutGlobalScopes()
            ->with('channel')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_active')
            ->orderBy('id')
            ->get()
            ->map(function (SalesChannelAccount $acc) {
                $code = $acc->channel?->code ?? 'channel';
                return array_merge($acc->toArray(), [
                    'webhook_url' => url("/api/v2/omnichannel/webhooks/{$code}"),
                    'has_token' => !empty($acc->auth_token),
                ]);
            });

        return ApiResponse::success($accounts, 'Daftar akun saluran marketplace.');
    }

    /**
     * Simpan / Perbarui Akun Saluran Marketplace
     * POST /api/v2/omnichannel/accounts
     */
    public function saveAccount(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'id' => 'sometimes|nullable|integer',
            'sales_channel_id' => 'required|integer',
            'account_name' => 'required|string|max:150',
            'external_shop_id' => 'nullable|string|max:100',
            'auth_token' => 'nullable|string',
            'sync_inventory' => 'boolean',
            'sync_orders' => 'boolean',
            'sync_catalog' => 'boolean',
            'is_active' => 'boolean',
        ]);

        $channel = SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', (int) $validated['sales_channel_id'])
            ->firstOrFail();

        $payload = [
            'tenant_id' => $tenantId,
            'sales_channel_id' => $channel->id,
            'account_name' => $validated['account_name'],
            'external_shop_id' => $validated['external_shop_id'] ?? null,
            'sync_inventory' => $validated['sync_inventory'] ?? true,
            'sync_orders' => $validated['sync_orders'] ?? true,
            'sync_catalog' => $validated['sync_catalog'] ?? true,
            'is_active' => $validated['is_active'] ?? true,
        ];

        if (!empty($validated['auth_token'])) {
            $payload['auth_token'] = $validated['auth_token'];
        }

        if (!empty($validated['id'])) {
            $account = SalesChannelAccount::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', (int) $validated['id'])
                ->firstOrFail();
            $account->update($payload);
        } else {
            $account = SalesChannelAccount::withoutGlobalScopes()->create($payload);
        }

        return ApiResponse::success($account->load('channel'), 'Akun saluran marketplace berhasil disimpan.');
    }

    /**
     * Toggle Status Aktif Akun Saluran
     * POST /api/v2/omnichannel/accounts/{id}/toggle
     */
    public function toggleAccount(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $account = SalesChannelAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->firstOrFail();

        $account->update(['is_active' => !$account->is_active]);

        return ApiResponse::success($account->load('channel'), 'Status akun saluran diperbarui.');
    }

    /**
     * Hapus Akun Saluran
     * DELETE /api/v2/omnichannel/accounts/{id}
     */
    public function deleteAccount(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $account = SalesChannelAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->firstOrFail();

        $account->delete();

        return ApiResponse::success(null, 'Akun saluran berhasil dihapus.');
    }

    /**
     * Riwayat Log Sinkronisasi Saluran
     * GET /api/v2/omnichannel/sync-logs
     */
    public function syncLogs(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $logs = ChannelSyncLog::withoutGlobalScopes()
            ->with('account.channel')
            ->where('tenant_id', $tenantId)
            ->latest('id')
            ->limit(25)
            ->get();

        return ApiResponse::success($logs, 'Riwayat log sinkronisasi omnichannel.');
    }

    /**
     * Pengaturan Operasional Omnichannel & Penugasan Kasir Online
     * GET /api/v2/omnichannel/settings
     */
    public function getSettings(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $settings = $this->readOmnichannelSettings($tenantId);

        // Hanya karyawan yang merupakan anggota aktif tenant ini yang boleh ditugaskan
        $employees = DB::table('users')
            ->where('role', '!=', 'super_admin')
            ->where('status', 'active')
            ->whereIn('id', DB::table('tenant_users')
                ->select('user_id')
                ->where('tenant_id', $tenantId)
                ->where('membership_status', 'active'))
            ->select('id', 'name', 'email', 'role')
            ->orderBy('name')
            ->get();

        return ApiResponse::success([
            'settings' => $settings,
            'employees' => $employees,
        ], 'Pengaturan operasional omnichannel.');
    }

    /**
     * Simpan Pengaturan Operasional Omnichannel
     * POST /api/v2/omnichannel/settings
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $role = strtolower((string) ($request->user()?->role ?? ''));
        if (!in_array($role, ['owner', 'admin', 'super_admin', 'supervisor'], true)) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya pemilik atau admin toko yang dapat mengubah pengaturan pembayaran dan operasional omnichannel.',
                statusCode: 403,
                errorCode: 'ERR_FORBIDDEN'
            );
        }

        $validated = $request->validate([
            'default_branch_id' => 'required|integer|min:1',
            'default_warehouse_id' => 'required|integer|min:1',
            'cashier_handler_mode' => 'required|in:all_cashiers,designated',
            'designated_user_ids' => 'array',
            // Kasir yang ditunjuk wajib anggota aktif tenant ini, bukan user toko lain
            'designated_user_ids.*' => [
                'integer',
                Rule::exists('tenant_users', 'user_id')
                    ->where('tenant_id', $tenantId)
                    ->where('membership_status', 'active'),
            ],
            'reservation_ttl_minutes' => 'required|integer|min:5|max:1440',
            'auto_sync_stock' => 'boolean',
            'notify_cashier_on_order' => 'boolean',
            'pickup_in_store_enabled' => 'boolean',
            'delivery_enabled' => 'boolean',
            'min_order_amount' => 'numeric|min:0',
            'bank_transfer_enabled' => 'boolean',
            'bank_accounts' => 'nullable|array|max:10',
            'bank_accounts.*.bank_name' => 'required_with:bank_accounts|string|max:80',
            'bank_accounts.*.account_number' => 'required_with:bank_accounts|string|max:60',
            'bank_accounts.*.account_holder' => 'required_with:bank_accounts|string|max:120',
            'bank_transfer_note' => 'nullable|string|max:500',
            'qris_enabled' => 'boolean',
            'qris_image_url' => ['nullable', 'string', 'max:500', 'regex:/^(\/storage\/|https?:\/\/)/i'],
            'qris_merchant_name' => 'nullable|string|max:120',
            'qris_note' => 'nullable|string|max:500',
        ]);

        $existing = $this->readOmnichannelSettings($tenantId);
        $bankAccounts = array_key_exists('bank_accounts', $validated)
            ? array_values(array_map(fn ($acc) => [
                'bank_name' => trim((string) $acc['bank_name']),
                'account_number' => trim((string) $acc['account_number']),
                'account_holder' => trim((string) $acc['account_holder']),
            ], $validated['bank_accounts'] ?? []))
            : ($existing['bank_accounts'] ?? []);

        $payload = [
            'default_branch_id' => (int) $validated['default_branch_id'],
            'default_warehouse_id' => (int) $validated['default_warehouse_id'],
            'cashier_handler_mode' => $validated['cashier_handler_mode'],
            'designated_user_ids' => array_values(array_unique(array_map('intval', $validated['designated_user_ids'] ?? []))),
            'reservation_ttl_minutes' => (int) $validated['reservation_ttl_minutes'],
            'auto_sync_stock' => (bool) ($validated['auto_sync_stock'] ?? true),
            'notify_cashier_on_order' => (bool) ($validated['notify_cashier_on_order'] ?? true),
            'pickup_in_store_enabled' => (bool) ($validated['pickup_in_store_enabled'] ?? true),
            'delivery_enabled' => (bool) ($validated['delivery_enabled'] ?? true),
            'min_order_amount' => (float) ($validated['min_order_amount'] ?? 0),
            'bank_transfer_enabled' => (bool) ($validated['bank_transfer_enabled'] ?? ($existing['bank_transfer_enabled'] ?? true)),
            'bank_accounts' => $bankAccounts,
            'bank_transfer_note' => array_key_exists('bank_transfer_note', $validated)
                ? ($validated['bank_transfer_note'] ? trim((string) $validated['bank_transfer_note']) : null)
                : ($existing['bank_transfer_note'] ?? null),
            'qris_enabled' => (bool) ($validated['qris_enabled'] ?? ($existing['qris_enabled'] ?? true)),
            'qris_image_url' => array_key_exists('qris_image_url', $validated)
                ? ($validated['qris_image_url'] ? trim((string) $validated['qris_image_url']) : null)
                : ($existing['qris_image_url'] ?? null),
            'qris_merchant_name' => array_key_exists('qris_merchant_name', $validated)
                ? ($validated['qris_merchant_name'] ? trim((string) $validated['qris_merchant_name']) : null)
                : ($existing['qris_merchant_name'] ?? null),
            'qris_note' => array_key_exists('qris_note', $validated)
                ? ($validated['qris_note'] ? trim((string) $validated['qris_note']) : null)
                : ($existing['qris_note'] ?? null),
        ];

        DB::table('tenant_settings')->updateOrInsert(
            ['tenant_id' => $tenantId, 'setting_key' => 'omnichannel_settings'],
            [
                'setting_value' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'setting_type' => 'json',
                'is_encrypted' => false,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        // Sinkronkan juga ke tabel kanonikal store_settings bila online_store sudah ada
        $store = OnlineStore::withoutGlobalScopes()->where('tenant_id', $tenantId)->first();
        if ($store) {
            DB::table('store_settings')->updateOrInsert(
                ['online_store_id' => $store->id],
                [
                    'tenant_id' => $tenantId,
                    'min_order_amount' => $payload['min_order_amount'],
                    'stock_reservation_minutes' => $payload['reservation_ttl_minutes'],
                    'pickup_in_store_enabled' => $payload['pickup_in_store_enabled'],
                    'delivery_enabled' => $payload['delivery_enabled'],
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        }

        return ApiResponse::success([
            'settings' => $payload,
        ], 'Pengaturan operasional omnichannel berhasil disimpan.');
    }

    /**
     * Unggah Gambar QRIS Statis Toko Online
     * POST /api/v2/omnichannel/settings/qris-image
     */
    public function uploadQrisImage(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $role = strtolower((string) ($request->user()?->role ?? ''));
        if (!in_array($role, ['owner', 'admin', 'super_admin', 'supervisor'], true)) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya pemilik atau admin toko yang dapat mengunggah gambar QRIS toko.',
                statusCode: 403,
                errorCode: 'ERR_FORBIDDEN'
            );
        }

        $request->validate([
            'qris_image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp', 'max:2048'],
        ]);

        $qrisFile = $request->file('qris_image');
        if (@getimagesize($qrisFile->getRealPath()) === false) {
            return ApiResponse::error(
                title: 'Gambar QRIS Tidak Valid',
                message: 'File yang diunggah bukan gambar JPG, PNG, atau WEBP yang valid.',
                statusCode: 422,
                errorCode: 'ERR_INVALID_IMAGE_CONTENT'
            );
        }

        $path = $qrisFile->store("storefront_qris/tenant_{$tenantId}", 'public');
        $url = '/storage/' . ltrim($path, '/');

        $settings = $this->readOmnichannelSettings($tenantId);
        $settings['qris_image_url'] = $url;
        $settings['qris_enabled'] = true;

        DB::table('tenant_settings')->updateOrInsert(
            ['tenant_id' => $tenantId, 'setting_key' => 'omnichannel_settings'],
            [
                'setting_value' => json_encode($settings, JSON_UNESCAPED_UNICODE),
                'setting_type' => 'json',
                'is_encrypted' => false,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return ApiResponse::success([
            'qris_image_url' => $url,
            'settings' => $settings,
        ], 'Gambar QRIS statis toko berhasil diunggah.');
    }

    private function ensurePaymentVerificationAuthorized(Request $request): ?JsonResponse
    {
        $role = strtolower((string) ($request->user()?->role ?? ''));
        if (!in_array($role, ['owner', 'admin', 'super_admin', 'supervisor', 'finance'], true)) {
            return ApiResponse::error(
                title: 'Akses Verifikasi Ditolak',
                message: 'Hanya pemilik, admin, supervisor, atau finance yang berwenang memverifikasi bukti pembayaran.',
                statusCode: 403,
                errorCode: 'ERR_FORBIDDEN'
            );
        }

        return null;
    }

    /**
     * Daftar Riwayat Bukti Pembayaran Pesanan Online
     * GET /api/v2/omnichannel/orders/{id}/payment-proofs
     */
    public function listPaymentProofs(Request $request, int $id): JsonResponse
    {
        if ($authErr = $this->ensurePaymentVerificationAuthorized($request)) {
            return $authErr;
        }

        $tenantId = $this->resolveTenantId($request);
        $order = SalesOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$order) {
            return ApiResponse::error(
                title: 'Pesanan Tidak Ditemukan',
                message: 'Pesanan tidak ditemukan pada tenant ini.',
                statusCode: 404,
                errorCode: 'ERR_ORDER_NOT_FOUND'
            );
        }

        $proofs = SalesOrderPaymentProof::withoutGlobalScopes()
            ->with('verifiedByUser:id,name')
            ->where('tenant_id', $tenantId)
            ->where('sales_order_id', $order->id)
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success([
            'order' => $order,
            'proofs' => $proofs,
        ], 'Riwayat bukti pembayaran berhasil dimuat.');
    }

    /**
     * Setujui Bukti Pembayaran Manual & Jalankan Konfirmasi Resmi
     * POST /api/v2/omnichannel/orders/{id}/payment-proofs/{proofId}/approve
     */
    public function approvePaymentProof(Request $request, int $id, int $proofId): JsonResponse
    {
        if ($authErr = $this->ensurePaymentVerificationAuthorized($request)) {
            return $authErr;
        }

        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        $validated = $request->validate([
            'branch_id' => ['sometimes', 'nullable', 'integer', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'warehouse_id' => ['sometimes', 'nullable', 'integer', Rule::exists('warehouses', 'id')->where('tenant_id', $tenantId)],
            'payment_method_id' => ['sometimes', 'nullable', 'integer', Rule::exists('payment_methods', 'id')->where('tenant_id', $tenantId)],
            'cashier_shift_id' => 'sometimes|nullable|integer',
        ]);

        $omniSettings = $this->readOmnichannelSettings($tenantId);
        $branchId = !empty($validated['branch_id'])
            ? (int) $validated['branch_id']
            : $this->tenantBranchId($tenantId, (int) ($omniSettings['default_branch_id'] ?? 0));
        $warehouseId = !empty($validated['warehouse_id'])
            ? (int) $validated['warehouse_id']
            : (int) ($omniSettings['default_warehouse_id'] ?? $this->tenantWarehouseId($tenantId));

        $result = $this->orderService->approvePaymentProof(
            tenantId: $tenantId,
            orderId: $id,
            proofId: $proofId,
            userId: (int) $user->id,
            branchId: $branchId,
            warehouseId: $warehouseId,
            paymentMethodId: !empty($validated['payment_method_id']) ? (int) $validated['payment_method_id'] : null,
            cashierShiftId: !empty($validated['cashier_shift_id']) ? (int) $validated['cashier_shift_id'] : null
        );

        $msg = !empty($result['already_verified'])
            ? 'Bukti pembayaran ini sudah disetujui sebelumnya.'
            : 'Bukti pembayaran disetujui, pembayaran dicatat, dan pesanan dikonfirmasi.';

        return ApiResponse::success($result, $msg);
    }

    /**
     * Tolak Bukti Pembayaran Manual dengan Alasan Wajib
     * POST /api/v2/omnichannel/orders/{id}/payment-proofs/{proofId}/reject
     */
    public function rejectPaymentProof(Request $request, int $id, int $proofId): JsonResponse
    {
        if ($authErr = $this->ensurePaymentVerificationAuthorized($request)) {
            return $authErr;
        }

        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $result = $this->orderService->rejectPaymentProof(
            tenantId: $tenantId,
            orderId: $id,
            proofId: $proofId,
            userId: (int) $user->id,
            rejectionReason: $validated['rejection_reason']
        );

        return ApiResponse::success($result, 'Bukti pembayaran ditolak. Pelanggan dapat mengunggah ulang bukti yang valid.');
    }

    /**
     * Unduh / Lihat File Bukti Pembayaran Pesanan (Terisolasi Per Tenant)
     * GET /api/v2/omnichannel/orders/{id}/payment-proofs/{proofId}/file
     */
    public function downloadPaymentProof(Request $request, int $id, int $proofId)
    {
        if ($authErr = $this->ensurePaymentVerificationAuthorized($request)) {
            return $authErr;
        }

        $tenantId = $this->resolveTenantId($request);
        $proof = SalesOrderPaymentProof::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('sales_order_id', $id)
            ->where('id', $proofId)
            ->first();

        if (!$proof) {
            return ApiResponse::error(
                title: 'Bukti Pembayaran Tidak Ditemukan',
                message: 'Bukti pembayaran tidak ditemukan pada pesanan toko ini.',
                statusCode: 404,
                errorCode: 'ERR_PAYMENT_PROOF_NOT_FOUND'
            );
        }

        $disk = Storage::disk($proof->file_disk ?: 'local');
        if (!$disk->exists($proof->file_path)) {
            return ApiResponse::error(
                title: 'File Bukti Tidak Tersedia',
                message: 'File bukti pembayaran tidak ditemukan di penyimpanan.',
                statusCode: 404,
                errorCode: 'ERR_PAYMENT_PROOF_FILE_MISSING'
            );
        }

        return $disk->response($proof->file_path, $proof->original_filename ?: basename($proof->file_path));
    }

    /**
     * Profil Toko Online Mandiri Tenant (Storefront)
     * GET /api/v2/omnichannel/store
     */
    public function getStore(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);

        $store = OnlineStore::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->first();

        if (!$store) {
            $tenant = DB::table('tenants')->where('id', $tenantId)->first();
            $opMeta = DB::table('tenant_settings')
                ->where('tenant_id', $tenantId)
                ->where('setting_key', 'store_operational_settings')
                ->first();
            $opDecoded = $opMeta && !empty($opMeta->setting_value)
                ? json_decode((string) $opMeta->setting_value, true)
                : [];

            $storeName = $tenant->name ?? 'Toko SalamPOS Online';
            $slug = Str::slug($tenant->slug ?? $storeName) ?: 'toko-' . $tenantId;
            $tagline = $opDecoded['slogan'] ?? 'Belanja Mudah, Cepat & Amanah';

            $store = OnlineStore::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'name' => $storeName,
                'slug' => $slug,
                'domain' => $slug . '.' . config('app.base_domain', 'salampos.my.id'),
                'tagline' => $tagline,
                'description' => 'Melayani pengambilan di toko maupun pengiriman cepat.',
                'primary_color' => '#0D9488',
                'is_published' => true,
            ]);
        }

        return ApiResponse::success($store, 'Profil toko online tenant.');
    }

    /**
     * Perbarui Status Fulfillment / Pengiriman Pesanan Online (Packing -> Kirim -> Selesai)
     * POST /api/v2/omnichannel/orders/{id}/status
     */
    public function updateOrderStatus(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();
        $role = strtolower((string) ($user?->role ?? 'cashier'));
        $isManager = in_array($role, ['owner', 'admin', 'super_admin', 'supervisor', 'finance'], true);
        if (!$isManager) {
            $settings = $this->readOmnichannelSettings($tenantId);
            $designatedIds = array_map('intval', $settings['designated_user_ids'] ?? []);
            $isHandler = $settings['cashier_handler_mode'] === 'all_cashiers'
                || in_array((int) ($user?->id ?? 0), $designatedIds, true);
            if (!$isHandler) {
                return ApiResponse::error(
                    title: 'Akses Ditolak',
                    message: 'Anda tidak memiliki izin untuk memperbarui status pemrosesan pesanan online.',
                    statusCode: 403,
                    errorCode: 'ERR_FORBIDDEN'
                );
            }
        }

        $validated = $request->validate([
            'status' => 'required|in:processing,shipped,delivered',
            'courier_name' => 'nullable|string|max:100',
            'tracking_number' => 'nullable|string|max:100',
        ]);

        $order = DB::transaction(function () use ($tenantId, $id, $validated) {
            $order = SalesOrder::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $id)
                ->lockForUpdate()
                ->firstOrFail();

            $currentStatus = (string) $order->status;
            $nextStatus = (string) $validated['status'];

            if (in_array($currentStatus, ['pending', 'cancelled'], true)) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(ApiResponse::error(
                    title: 'Status Tidak Valid',
                    message: 'Konfirmasi pesanan terlebih dahulu sebelum memproses packing atau pengiriman.',
                    statusCode: 422,
                    errorCode: 'ERR_INVALID_STATUS_TRANSITION'
                ));
            }

            if ($currentStatus === 'delivered') {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(ApiResponse::error(
                    title: 'Pesanan Sudah Selesai',
                    message: 'Pesanan yang sudah selesai (delivered) bersifat final dan tidak dapat diubah lagi.',
                    statusCode: 422,
                    errorCode: 'ERR_INVALID_STATUS_TRANSITION'
                ));
            }

            $isPickupOrder = empty(trim((string) ($order->shipping_address ?? '')));
            $allowedTransitions = [
                'confirmed' => ['processing', 'shipped'],
                'processing' => $isPickupOrder ? ['shipped', 'delivered'] : ['shipped'],
                'shipped' => ['delivered'],
            ];

            $allowedNext = $allowedTransitions[$currentStatus] ?? [];
            if (!in_array($nextStatus, $allowedNext, true)) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(ApiResponse::error(
                    title: 'Transisi Status Tidak Diizinkan',
                    message: "Transisi status dari '{$currentStatus}' ke '{$nextStatus}' tidak diizinkan.",
                    statusCode: 422,
                    errorCode: 'ERR_INVALID_STATUS_TRANSITION'
                ));
            }

            $effectiveCourier = trim((string) ($validated['courier_name'] ?? ''));
            $effectiveWaybill = trim((string) ($validated['tracking_number'] ?? ''));

            // Pertahankan resi lama jika ada dan tidak diisi ulang; jika Kurir Toko tanpa resi, generate KT-XXXXXXXX unik
            $existingNotesWaybill = '';
            if (preg_match('/Pengiriman:\s*[^|(]+?\s*\(Resi:\s*([^)]+)\)/i', (string) ($order->notes ?? ''), $m)) {
                $candidateExisting = trim((string) ($m[1] ?? ''));
                if ($candidateExisting !== '' && $candidateExisting !== '-') {
                    $existingNotesWaybill = $candidateExisting;
                }
            }

            if ($effectiveWaybill === '' && $existingNotesWaybill !== '') {
                $effectiveWaybill = $existingNotesWaybill;
            }

            if (
                $nextStatus === 'shipped'
                && strcasecmp($effectiveCourier, 'Kurir Toko') === 0
                && $effectiveWaybill === ''
            ) {
                $effectiveWaybill = $this->generateKurirTokoWaybill();
            }

            if ($effectiveCourier !== '' || $effectiveWaybill !== '') {
                $courierLabel = $effectiveCourier !== '' ? $effectiveCourier : 'Kurir';
                $resiLabel = $effectiveWaybill !== '' ? $effectiveWaybill : '-';
                $candidateNote = "Pengiriman: {$courierLabel} (Resi: {$resiLabel})";
                $cleanedNotes = collect(explode('|', (string) ($order->notes ?? '')))
                    ->map(fn ($part) => trim($part))
                    ->filter(fn ($part) => $part !== '' && !preg_match('/^Pengiriman:/i', $part))
                    ->values()
                    ->all();
                $cleanedNotes[] = $candidateNote;
                $order->notes = implode(' | ', $cleanedNotes);
            }

            $order->status = $nextStatus;
            $order->save();

            // Catat/perbarui fulfillment & shipment terstruktur jika status shipped/delivered atau ada nomor resi (AUD3-MED-05)
            $waybill = $effectiveWaybill;
            if (in_array($nextStatus, ['shipped', 'delivered'], true) || $waybill !== '') {
                $providerId = (int) ($order->shipping_provider_id ?: DB::table('shipping_providers')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->value('id'));

                if ($providerId > 0) {
                    $warehouseId = (int) (DB::table('warehouses')
                        ->where('tenant_id', $tenantId)
                        ->where('branch_id', $order->branch_id)
                        ->where('status', 'active')
                        ->orderByDesc('is_default')
                        ->value('id') ?: DB::table('warehouses')->where('tenant_id', $tenantId)->where('status', 'active')->value('id'));

                    if ($warehouseId > 0) {
                        $fulfillment = DB::table('order_fulfillments')
                            ->where('tenant_id', $tenantId)
                            ->where('sales_order_id', $order->id)
                            ->first();

                        if (!$fulfillment) {
                            $fulfillmentId = DB::table('order_fulfillments')->insertGetId([
                                'tenant_id' => $tenantId,
                                'sales_order_id' => $order->id,
                                'warehouse_id' => $warehouseId,
                                'fulfillment_number' => 'FUL-' . $order->order_number,
                                'status' => $nextStatus === 'delivered' ? 'delivered' : 'shipped',
                                'packed_at' => now(),
                                'shipped_at' => $nextStatus === 'shipped' ? now() : null,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        } else {
                            $fulfillmentId = (int) $fulfillment->id;
                            DB::table('order_fulfillments')->where('id', $fulfillmentId)->update([
                                'status' => $nextStatus === 'delivered' ? 'delivered' : 'shipped',
                                'shipped_at' => $fulfillment->shipped_at ?: ($nextStatus === 'shipped' ? now() : null),
                                'updated_at' => now(),
                            ]);
                        }

                        $shipStatus = $nextStatus === 'delivered' ? 'delivered' : 'in_transit';
                        $existingShip = DB::table('shipments')
                            ->where('tenant_id', $tenantId)
                            ->where('order_fulfillment_id', $fulfillmentId)
                            ->first();

                        if ($existingShip) {
                            DB::table('shipments')->where('id', $existingShip->id)->update([
                                'waybill_number' => $waybill !== '' ? $waybill : $existingShip->waybill_number,
                                'status' => $shipStatus,
                                'shipped_date' => $existingShip->shipped_date ?: now(),
                                'delivered_date' => $nextStatus === 'delivered' ? now() : $existingShip->delivered_date,
                                'updated_at' => now(),
                            ]);
                        } else {
                            DB::table('shipments')->insert([
                                'tenant_id' => $tenantId,
                                'order_fulfillment_id' => $fulfillmentId,
                                'shipping_provider_id' => $providerId,
                                'waybill_number' => $waybill !== '' ? $waybill : 'RESI-' . $order->order_number,
                                'shipping_cost_actual' => (float) ($order->shipping_cost ?? 0),
                                'status' => $shipStatus,
                                'shipped_date' => now(),
                                'delivered_date' => $nextStatus === 'delivered' ? now() : null,
                                'receiver_name' => $order->customer_name,
                                'notes' => !empty($validated['courier_name']) ? "Kurir: {$validated['courier_name']}" : null,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }
                }
            }

            if ($effectiveWaybill !== '') {
                $order->setAttribute('tracking_number', $effectiveWaybill);
            }
            if ($effectiveCourier !== '') {
                $order->setAttribute('courier_name', $effectiveCourier);
            }

            return $order;
        }, 5);

        return ApiResponse::success($order, 'Status fulfillment pesanan online berhasil diperbarui.');
    }

    /**
     * Generator nomor resi unik Kurir Toko (KT-XXXXXXXX, acak aman-baca, collision-checked).
     */
    private function generateKurirTokoWaybill(): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $maxIdx = strlen($alphabet) - 1;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = 'KT-';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, $maxIdx)];
            }
            $exists = DB::table('shipments')->where('waybill_number', $code)->exists();
            if (!$exists) {
                return $code;
            }
        }

        return 'KT-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
    }

    /**
     * Antrean Pesanan Online untuk Kasir yang Ditunjuk
     * GET /api/v2/omnichannel/cashier-queue
     */
    public function cashierQueue(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        $settings = $this->readOmnichannelSettings($tenantId);
        $requestedBranchId = (int) ($request->query('branch_id') ?? 0);
        $targetBranchId = (int) $settings['default_branch_id'];

        $role = strtolower((string) ($user?->role ?? 'cashier'));
        $demoLevel = ($user instanceof \App\Models\User)
            ? app(\App\Modules\Platform\Application\Services\PlatformDemoAccessService::class)->resolveDemoAccessLevel($user, $tenantId)
            : null;
        $isManager = in_array($role, ['owner', 'admin', 'super_admin', 'supervisor'], true)
            || in_array($demoLevel, ['operational', 'full'], true);
        $designatedIds = array_map('intval', $settings['designated_user_ids'] ?? []);
        $branchAllowed = $isManager || $requestedBranchId === 0 || $requestedBranchId === $targetBranchId;
        $isHandler =
            $branchAllowed &&
            ($isManager ||
                $settings['cashier_handler_mode'] === 'all_cashiers' ||
                in_array((int) ($user?->id ?? 0), $designatedIds, true));

        $pickupWarehouse = DB::table('warehouses')
            ->where('tenant_id', $tenantId)
            ->where('id', (int) $settings['default_warehouse_id'])
            ->select('id', 'name', 'warehouse_code', 'address')
            ->first();

        if (!$isHandler) {
            return ApiResponse::success([
                'is_handler' => false,
                'notify_cashier_on_order' => (bool) $settings['notify_cashier_on_order'],
                'default_warehouse_id' => (int) $settings['default_warehouse_id'],
                'default_branch_id' => $targetBranchId,
                'pickup_warehouse' => $pickupWarehouse,
                'pending_count' => 0,
                'orders' => [],
            ], 'User tidak ditunjuk untuk menangani pesanan online cabang ini.');
        }

        $pendingQuery = SalesOrder::withoutGlobalScopes()
            ->with(['items', 'onlineStore'])
            ->where('tenant_id', $tenantId)
            ->where('status', 'pending')
            ->latest('id');

        $pendingCount = (clone $pendingQuery)->count();
        $orders = $pendingQuery->limit(15)->get();

        return ApiResponse::success([
            'is_handler' => true,
            'notify_cashier_on_order' => (bool) $settings['notify_cashier_on_order'],
            'default_warehouse_id' => (int) $settings['default_warehouse_id'],
            'default_branch_id' => $targetBranchId,
            'pickup_warehouse' => $pickupWarehouse,
            'pending_count' => $pendingCount,
            'orders' => $orders,
        ], 'Antrean pesanan online kasir.');
    }

    /**
     * Endpoint Webhook Masuk Marketplace
     * POST /api/v2/omnichannel/webhooks/{channelCode}
     */
    public function handleWebhook(Request $request, string $channelCode): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'sometimes|integer|min:1',
            'external_shop_id' => 'nullable|string|max:120',
            'external_order_id' => 'nullable|string|max:120',
            'payment_status' => 'nullable|string|in:pending,paid,settlement,settled',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:40',
            'shipping_address' => 'nullable|string|max:500',
            'shipping_city' => 'nullable|string|max:100',
            'items' => 'required|array|min:1',
            'items.*.product_variant_id' => 'nullable|integer',
            'items.*.sku' => 'nullable|string|max:100',
            'items.*.external_sku' => 'nullable|string|max:100',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.discount_amount' => 'sometimes|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ]);

        // API-04: Wajibkan identitas akun marketplace eksplisit (external_shop_id atau tenant_id) dan tolak bila ambigu
        if (empty($validated['external_shop_id']) && empty($validated['tenant_id'])) {
            return ApiResponse::error(
                title: 'Identitas Akun Webhook Wajib Diisi',
                message: 'Webhook marketplace wajib menyertakan external_shop_id atau tenant_id.',
                statusCode: 401,
                errorCode: 'ERR_AMBIGUOUS_WEBHOOK_ACCOUNT'
            );
        }

        // Resolusi akun saluran & verifikasi signature/secret webhook (tanpa fallback ke tenant 1)
        $accountQuery = SalesChannelAccount::withoutGlobalScopes()
            ->where('is_active', true)
            ->whereHas('channel', function ($q) use ($channelCode) {
                $q->withoutGlobalScopes()->where('code', $channelCode)->whereNull('deleted_at');
            });

        if (!empty($validated['external_shop_id'])) {
            $accountQuery->where('external_shop_id', $validated['external_shop_id']);
        }
        if (!empty($validated['tenant_id'])) {
            $accountQuery->where('tenant_id', (int) $validated['tenant_id']);
        }

        $matchingAccounts = $accountQuery->limit(2)->get();
        if ($matchingAccounts->count() > 1) {
            return ApiResponse::error(
                title: 'Akun Saluran Ambigu',
                message: 'Terdapat lebih dari satu akun marketplace yang cocok. Sertakan external_shop_id dan tenant_id yang unik.',
                statusCode: 409,
                errorCode: 'ERR_AMBIGUOUS_WEBHOOK_ACCOUNT'
            );
        }

        $account = $matchingAccounts->first();
        if (!$account) {
            return ApiResponse::error(
                title: 'Akun Saluran Tidak Ditemukan',
                message: 'Akun marketplace aktif tidak ditemukan untuk webhook ini.',
                statusCode: 401,
                errorCode: 'ERR_INVALID_WEBHOOK_SIGNATURE'
            );
        }

        $expectedSecret = trim((string) ($account->auth_token ?? ''));
        $providedSecret = (string) ($request->header('X-Webhook-Secret') ?? '');
        $providedSig = (string) ($request->header('X-Webhook-Signature') ?? '');

        $signatureValid = false;
        if ($expectedSecret !== '') {
            if ($providedSecret !== '' && hash_equals($expectedSecret, $providedSecret)) {
                $signatureValid = true;
            } elseif ($providedSig !== '' && hash_equals(hash_hmac('sha256', (string) $request->getContent(), $expectedSecret), $providedSig)) {
                $signatureValid = true;
            }
        }

        if (!$signatureValid) {
            return ApiResponse::error(
                title: 'Webhook Tidak Terotorisasi',
                message: 'Signature atau token webhook marketplace tidak valid.',
                statusCode: 401,
                errorCode: 'ERR_INVALID_WEBHOOK_SIGNATURE'
            );
        }

        $tenantId = (int) ($account?->tenant_id ?? $validated['tenant_id'] ?? 0);
        if ($tenantId <= 0) {
            return ApiResponse::error(
                title: 'Tenant Tidak Teridentifikasi',
                message: 'Akun marketplace tidak terhubung ke tenant aktif.',
                statusCode: 400,
                errorCode: 'ERR_TENANT_UNRESOLVED'
            );
        }

        if (!empty($validated['external_order_id'])) {
            $existingOrder = \App\Modules\Omnichannel\Domain\Models\SalesOrder::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('external_order_id', $validated['external_order_id'])
                ->first();

            if ($existingOrder) {
                return ApiResponse::success([
                    'order' => $existingOrder,
                    'already_processed' => true,
                ], 'Webhook idempotent: pesanan eksternal sudah tercatat.');
            }
        }

        $channel = SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('code', $channelCode)
            ->first();

        if ($channel && !$channel->is_active) {
            return ApiResponse::error(
                title: 'Saluran Nonaktif',
                message: "Saluran {$channel->name} sedang dinonaktifkan.",
                statusCode: 403
            );
        }

        $settings = $this->readOmnichannelSettings($tenantId);
        $allMappings = $this->readSkuMappings($tenantId);
        $channelMappings = $channel ? ($allMappings[(string) $channel->id] ?? []) : [];

        $resolvedItems = [];
        foreach ($validated['items'] as $rawItem) {
            $variantId = !empty($rawItem['product_variant_id']) ? (int) $rawItem['product_variant_id'] : null;
            $lookupSku = strtoupper(trim((string) ($rawItem['external_sku'] ?? $rawItem['sku'] ?? '')));

            if (!$variantId && $lookupSku !== '') {
                if (isset($channelMappings[$lookupSku])) {
                    $variantId = (int) $channelMappings[$lookupSku];
                } else {
                    $matched = DB::table('product_variants as pv')
                        ->join('products as p', 'pv.product_id', '=', 'p.id')
                        ->where('p.tenant_id', $tenantId)
                        ->whereRaw('UPPER(pv.sku) = ?', [$lookupSku])
                        ->value('pv.id');
                    if ($matched) {
                        $variantId = (int) $matched;
                    }
                }
            }

            if (!$variantId) {
                return ApiResponse::error(
                    title: 'SKU Tidak Dikenali',
                    message: "SKU '{$lookupSku}' belum dipetakan ke produk gudang mana pun di saluran ini.",
                    statusCode: 422
                );
            }

            $resolvedItems[] = [
                'product_variant_id' => $variantId,
                'quantity' => (float) $rawItem['quantity'],
                'unit_price' => (float) $rawItem['unit_price'],
                'discount_amount' => (float) ($rawItem['discount_amount'] ?? 0),
            ];
        }

        $rawPayStatus = strtolower((string) ($validated['payment_status'] ?? 'pending'));
        $resolvedPayStatus = in_array($rawPayStatus, ['paid', 'settlement', 'settled'], true) ? 'paid' : 'pending';

        $order = $this->orderService->createOnlineOrder([
            'tenant_id' => $tenantId,
            'sales_channel_account_id' => $account?->id,
            'external_order_id' => $validated['external_order_id'] ?? null,
            'warehouse_id' => (int) $settings['default_warehouse_id'],
            'customer_name' => $validated['customer_name'],
            'customer_phone' => $validated['customer_phone'] ?? null,
            'shipping_address' => $validated['shipping_address'] ?? null,
            'shipping_city' => $validated['shipping_city'] ?? null,
            'payment_method' => 'marketplace_' . $channelCode,
            'payment_status' => $resolvedPayStatus,
            'notes' => $validated['notes'] ?? ("Order via Webhook " . strtoupper($channelCode)),
            'items' => $resolvedItems,
        ]);

        return ApiResponse::success($order, 'Webhook pesanan marketplace diterima.', 201);
    }

    /**
     * Simulasi Order Masuk Marketplace untuk Pengujian End-to-End
     * POST /api/v2/omnichannel/simulate-marketplace-order
     */
    public function simulateMarketplaceOrder(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);
        $channelId = (int) ($request->input('sales_channel_id') ?? 0);

        $channel = SalesChannel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->when($channelId > 0, fn ($q) => $q->where('id', $channelId))
            ->where('is_active', true)
            ->first();

        if (!$channel) {
            return ApiResponse::error(
                title: 'Saluran Tidak Aktif',
                message: 'Aktifkan minimal satu saluran marketplace terlebih dahulu.',
                statusCode: 422
            );
        }

        $settings = $this->readOmnichannelSettings($tenantId);
        $warehouseId = (int) $settings['default_warehouse_id'];

        $variant = DB::table('product_variants as pv')
            ->join('products as p', 'pv.product_id', '=', 'p.id')
            ->join('inventory_balances as ib', function ($join) use ($warehouseId) {
                $join->on('ib.product_variant_id', '=', 'pv.id')
                    ->where('ib.warehouse_id', '=', $warehouseId);
            })
            ->leftJoin('price_list_items as pli', function ($join) {
                $join->on('pli.product_variant_id', '=', 'pv.id')
                    ->where('pli.min_quantity', '<=', 1);
            })
            ->where('p.tenant_id', $tenantId)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->where('ib.available_qty', '>=', 1)
            ->select('pv.id', DB::raw('COALESCE(pli.unit_price, 15000) as unit_price'))
            ->first();

        if (!$variant) {
            return ApiResponse::error(
                title: 'Stok Gudang Kosong',
                message: 'Tidak ada produk dengan stok tersedia di gudang online untuk disimulasikan.',
                statusCode: 422
            );
        }

        $account = SalesChannelAccount::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('sales_channel_id', $channel->id)
            ->first();

        if (!$account) {
            $account = SalesChannelAccount::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'sales_channel_id' => $channel->id,
                'account_name' => $channel->name . ' Official',
                'external_shop_id' => strtoupper($channel->code) . '-' . rand(1000, 9999),
                'is_active' => true,
            ]);
        }

        $order = $this->orderService->createOnlineOrder([
            'tenant_id' => $tenantId,
            'sales_channel_account_id' => $account->id,
            'warehouse_id' => $warehouseId,
            'customer_name' => 'Pembeli ' . $channel->name,
            'customer_phone' => '0812' . rand(10000000, 99999999),
            'shipping_address' => 'Jl. Merdeka No. ' . rand(1, 99),
            'shipping_city' => 'Kediri',
            'payment_method' => 'marketplace_' . $channel->code,
            'payment_status' => 'paid',
            'notes' => "Simulasi Order {$channel->name} ({$account->account_name})",
            'items' => [
                [
                    'product_variant_id' => (int) $variant->id,
                    'quantity' => 1,
                    'unit_price' => (float) $variant->unit_price,
                    'discount_amount' => 0,
                ],
            ],
        ]);

        ChannelSyncLog::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'sales_channel_account_id' => $account->id,
            'sync_type' => 'order',
            'status' => 'success',
            'records_synced' => 1,
            'records_failed' => 0,
            'started_at' => now()->subSecond(),
            'finished_at' => now(),
        ]);

        return ApiResponse::success($order, "Simulasi order {$channel->name} berhasil dibuat.", 201);
    }

    /**
     * Cabang default yang dijamin milik tenant (abaikan nilai pengaturan yang menunjuk tenant lain)
     */
    protected function tenantBranchId(int $tenantId, int $preferredId): int
    {
        if ($preferredId > 0) {
            $ownId = (int) (DB::table('branches')
                ->where('tenant_id', $tenantId)
                ->where('id', $preferredId)
                ->value('id') ?? 0);

            if ($ownId > 0) {
                return $ownId;
            }
        }

        return (int) (DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_main_branch')
            ->orderBy('id')
            ->value('id') ?? 0);
    }

    protected function readOmnichannelSettings(int $tenantId): array
    {
        $defaultBranchId = (int) (DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_main_branch')
            ->orderBy('id')
            ->value('id') ?? 1);

        $defaultWarehouseId = (int) (DB::table('warehouses')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->value('id') ?? 1);

        $defaults = [
            'default_branch_id' => $defaultBranchId,
            'default_warehouse_id' => $defaultWarehouseId,
            'cashier_handler_mode' => 'all_cashiers',
            'designated_user_ids' => [],
            'reservation_ttl_minutes' => 30,
            'auto_sync_stock' => true,
            'notify_cashier_on_order' => true,
            'pickup_in_store_enabled' => true,
            'delivery_enabled' => true,
            'min_order_amount' => 0,
            'bank_transfer_enabled' => true,
            'bank_accounts' => [],
            'bank_transfer_note' => null,
            'qris_enabled' => true,
            'qris_image_url' => null,
            'qris_merchant_name' => null,
            'qris_note' => null,
        ];

        $row = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'omnichannel_settings')
            ->first();

        if (!$row || empty($row->setting_value)) {
            return $defaults;
        }

        $decoded = json_decode((string) $row->setting_value, true);
        return is_array($decoded) ? array_merge($defaults, $decoded) : $defaults;
    }

    /**
     * Perbarui Profil Toko Online Mandiri
     * POST /api/v2/omnichannel/store
     */
    public function updateStore(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9-]+$/'],
            'tagline' => 'nullable|string|max:200',
            'description' => 'nullable|string',
            'primary_color' => 'nullable|string|max:20',
            'is_published' => 'boolean',
        ]);

        $normalizedSlug = strtolower(trim($validated['slug']));
        $reservedSlugs = config('app.reserved_subdomains', ['www', 'api', 'app', 'console', 'toko']);
        if (in_array($normalizedSlug, $reservedSlugs, true)) {
            return ApiResponse::error(
                title: 'Slug Tidak Tersedia',
                message: "Subdomain '{$normalizedSlug}' dicadangkan oleh sistem. Gunakan nama slug toko yang lain.",
                statusCode: 422,
                errorCode: 'ERR_RESERVED_SUBDOMAIN'
            );
        }

        $store = OnlineStore::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->first();

        $duplicateSlug = OnlineStore::withoutGlobalScopes()
            ->where('slug', $normalizedSlug)
            ->when($store, fn ($q) => $q->where('id', '!=', $store->id))
            ->exists();

        if ($duplicateSlug) {
            return ApiResponse::error(
                title: 'Slug Sudah Digunakan',
                message: "Subdomain '{$normalizedSlug}' sudah digunakan oleh toko lain.",
                statusCode: 422,
                errorCode: 'ERR_DUPLICATE_SLUG'
            );
        }

        $validated['slug'] = $normalizedSlug;
        $validated['domain'] = $normalizedSlug . '.' . config('app.base_domain', 'salampos.my.id');

        if (!$store) {
            $store = OnlineStore::withoutGlobalScopes()->create(array_merge($validated, ['tenant_id' => $tenantId]));
        } else {
            $store->update($validated);
        }

        return ApiResponse::success($store, 'Profil toko online berhasil diperbarui.');
    }

    /**
     * Daftar & Konfigurasi Visibilitas Produk Webstore vs Khusus Offline
     * GET /api/v2/omnichannel/webstore-catalog
     */
    public function getWebstoreCatalog(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $config = $this->readWebstoreCatalogConfig($tenantId);

        $products = DB::table('product_variants as pv')
            ->join('products as p', 'pv.product_id', '=', 'p.id')
            ->leftJoin('product_categories as pc', 'p.product_category_id', '=', 'pc.id')
            ->leftJoin('price_list_items as pli', function ($join) {
                $join->on('pli.product_variant_id', '=', 'pv.id')
                    ->where('pli.min_quantity', '<=', 1);
            })
            ->where('p.tenant_id', $tenantId)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->select(
                'pv.id as product_variant_id',
                'p.product_name',
                'pv.variant_name',
                'pv.sku',
                DB::raw("COALESCE(pc.name, 'Umum') as category"),
                DB::raw('CAST(COALESCE(pli.unit_price, 0) AS UNSIGNED) as price')
            )
            ->orderBy('p.product_name')
            ->get()
            ->unique('product_variant_id')
            ->values();

        return ApiResponse::success([
            'visibility_mode' => $config['visibility_mode'],
            'excluded_variant_ids' => $config['excluded_variant_ids'],
            'included_variant_ids' => $config['included_variant_ids'],
            'products' => $products,
        ], 'Konfigurasi katalog webstore berhasil dimuat.');
    }

    /**
     * Simpan Konfigurasi Visibilitas Produk Webstore
     * POST /api/v2/omnichannel/webstore-catalog
     */
    public function saveWebstoreCatalog(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'visibility_mode' => 'required|in:all_except_excluded,selected_only',
            'excluded_variant_ids' => 'array',
            'excluded_variant_ids.*' => 'integer',
            'included_variant_ids' => 'array',
            'included_variant_ids.*' => 'integer',
        ]);

        $payload = [
            'visibility_mode' => $validated['visibility_mode'],
            'excluded_variant_ids' => array_values(array_unique(array_map('intval', $validated['excluded_variant_ids'] ?? []))),
            'included_variant_ids' => array_values(array_unique(array_map('intval', $validated['included_variant_ids'] ?? []))),
        ];

        DB::table('tenant_settings')->updateOrInsert(
            ['tenant_id' => $tenantId, 'setting_key' => 'omnichannel_webstore_catalog'],
            [
                'setting_value' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'setting_type' => 'json',
                'is_encrypted' => false,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return ApiResponse::success($payload, 'Daftar produk webstore berhasil disimpan.');
    }

    protected function readWebstoreCatalogConfig(int $tenantId): array
    {
        $defaults = [
            'visibility_mode' => 'all_except_excluded',
            'excluded_variant_ids' => [],
            'included_variant_ids' => [],
        ];

        $row = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'omnichannel_webstore_catalog')
            ->first();

        if (!$row || empty($row->setting_value)) {
            return $defaults;
        }

        $decoded = json_decode((string) $row->setting_value, true);
        return is_array($decoded) ? array_merge($defaults, $decoded) : $defaults;
    }

    /**
     * Inisialisasi 5 saluran default kanonikal SalamPOS
     */
    protected function ensureDefaultChannels(int $tenantId): void
    {
        $defaults = [
            ['code' => 'WEBSTORE', 'name' => 'Webstore SalamPOS', 'channel_type' => 'webstore', 'is_active' => true],
            ['code' => 'shopee', 'name' => 'Shopee Indonesia', 'channel_type' => 'marketplace', 'is_active' => true],
            ['code' => 'tokopedia', 'name' => 'Tokopedia', 'channel_type' => 'marketplace', 'is_active' => true],
            ['code' => 'tiktok', 'name' => 'TikTok Shop', 'channel_type' => 'marketplace', 'is_active' => false],
            ['code' => 'whatsapp', 'name' => 'WhatsApp Commerce', 'channel_type' => 'social_commerce', 'is_active' => true],
        ];

        foreach ($defaults as $item) {
            $existing = SalesChannel::withoutGlobalScopes()
                ->withTrashed()
                ->where('tenant_id', $tenantId)
                ->where('code', $item['code'])
                ->first();

            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restore();
                }
            } else {
                SalesChannel::withoutGlobalScopes()->create(array_merge($item, ['tenant_id' => $tenantId]));
            }
        }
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

    /**
     * Phase 2C: Daftar katalog template tersedia & template aktif milik tenant.
     * GET /api/v2/omnichannel/store/templates
     */
    public function getStoreTemplates(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $service = app(\App\Modules\Omnichannel\Application\Services\TenantStoreTemplateService::class);

        return ApiResponse::success(
            $service->getStoreTemplatesForTenant($tenantId),
            'Daftar template toko online berhasil diambil.'
        );
    }

    /**
     * Phase 2C: Pilih template aktif dari katalog untuk toko tenant.
     * POST /api/v2/omnichannel/store/templates/select
     */
    public function selectStoreTemplate(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'template_key' => ['required', 'string', 'max:64'],
        ]);

        $service = app(\App\Modules\Omnichannel\Application\Services\TenantStoreTemplateService::class);
        $data = $service->selectTemplate($tenantId, $validated['template_key']);

        return ApiResponse::success($data, 'Template storefront berhasil diterapkan.');
    }

    /**
     * Phase 2C: Simpan personalisasi template aktif milik tenant.
     * PUT /api/v2/omnichannel/store/templates/customization
     */
    public function updateStoreTemplateCustomization(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'customization' => ['required', 'array'],
        ]);

        $service = app(\App\Modules\Omnichannel\Application\Services\TenantStoreTemplateService::class);
        $data = $service->updateCustomization($tenantId, $validated['customization']);

        return ApiResponse::success($data, 'Personalisasi tampilan toko berhasil disimpan.');
    }

    /**
     * Phase 2C: Preview template/personalisasi dengan data toko tenant tanpa menyimpan perubahan.
     * POST /api/v2/omnichannel/store/templates/preview
     */
    public function previewStoreTemplate(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $validated = $request->validate([
            'template_key' => ['nullable', 'string', 'max:64'],
            'customization' => ['nullable', 'array'],
        ]);

        $service = app(\App\Modules\Omnichannel\Application\Services\TenantStoreTemplateService::class);
        $bundle = $service->buildTenantPreviewBundle(
            tenantId: $tenantId,
            templateKey: $validated['template_key'] ?? null,
            draftCustomization: $validated['customization'] ?? null
        );

        return ApiResponse::success($bundle, 'Preview tampilan toko berhasil disiapkan.');
    }
}
