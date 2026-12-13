<?php

namespace App\Modules\Omnichannel\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Modules\Catalog\Domain\Models\ProductVariant;
use App\Modules\Inventory\Application\Services\InventoryService;
use App\Modules\Inventory\Domain\Models\InventoryReservation;
use App\Modules\Omnichannel\Domain\Models\SalesOrder;
use App\Modules\Omnichannel\Domain\Models\SalesOrderItem;
use App\Modules\Omnichannel\Domain\Models\SalesOrderPaymentProof;
use App\Modules\Sales\Domain\Models\Payment;
use App\Modules\Sales\Domain\Models\PaymentAllocation;
use App\Modules\Sales\Domain\Models\PaymentMethod;
use App\Modules\Sales\Domain\Models\Sale;
use App\Core\Api\ApiResponse;
use App\Modules\Sales\Domain\Models\SaleItem;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class OmnichannelOrderService
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected OutboxService $outboxService
    ) {}

    public function generateNextOrderNumber(int $tenantId, ?CarbonInterface $date = null): string
    {
        $targetDate = ($date ?? Carbon::now())->copy();
        $dateKey = $targetDate->format('Y-m-d');
        $dateStr = $targetDate->format('Ymd');
        $prefix = "SO-{$dateStr}-";

        // Atomic initialization without pre-insert gap lock (prevents InnoDB 1213 deadlock)
        DB::table('sales_order_sequences')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'sequence_date' => $dateKey,
            'last_number' => 0,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        // Acquire exclusive record lock on the guaranteed-existing sequence row
        $seq = DB::table('sales_order_sequences')
            ->where('tenant_id', $tenantId)
            ->where('sequence_date', $dateKey)
            ->lockForUpdate()
            ->first();

        $currentLast = (int) ($seq->last_number ?? 0);

        if ($currentLast === 0) {
            $existingOrders = DB::table('sales_orders')
                ->where('tenant_id', $tenantId)
                ->where('order_number', 'like', $prefix . '%')
                ->pluck('order_number');

            $prefixLen = strlen($prefix);
            $maxExisting = 0;
            foreach ($existingOrders as $orderNum) {
                $suffix = (int) substr((string) $orderNum, $prefixLen);
                if ($suffix > $maxExisting) {
                    $maxExisting = $suffix;
                }
            }

            $currentLast = max($currentLast, $maxExisting);
        }

        $next = $currentLast + 1;
        $candidate = sprintf('SO-%s-%04d', $dateStr, $next);

        while (
            DB::table('sales_orders')
                ->where('tenant_id', $tenantId)
                ->where('order_number', $candidate)
                ->exists()
        ) {
            $next++;
            $candidate = sprintf('SO-%s-%04d', $dateStr, $next);
        }

        DB::table('sales_order_sequences')
            ->where('tenant_id', $tenantId)
            ->where('sequence_date', $dateKey)
            ->update([
                'last_number' => $next,
                'updated_at' => Carbon::now(),
            ]);

        return $candidate;
    }

    /**
     * Buat Pesanan Masuk Online & Lakukan Soft-Reservation Stok 30 Menit
     */
    public function createOnlineOrder(array $payload): SalesOrder
    {
        $tenantId = (int) $payload['tenant_id'];
        $warehouseId = (int) $payload['warehouse_id'];
        $itemsInput = $payload['items'] ?? [];
        $idempotencyKey = isset($payload['idempotency_key']) && trim((string) $payload['idempotency_key']) !== ''
            ? trim((string) $payload['idempotency_key'])
            : null;
        $payloadFingerprint = isset($payload['payload_fingerprint']) && trim((string) $payload['payload_fingerprint']) !== ''
            ? trim((string) $payload['payload_fingerprint'])
            : null;
        $orderDate = isset($payload['order_date']) && $payload['order_date'] instanceof Carbon
            ? $payload['order_date']
            : null;

        if (empty($itemsInput)) {
            throw new RuntimeException("Item pesanan tidak boleh kosong.");
        }

        try {
            return DB::transaction(function () use (
                $tenantId,
                $warehouseId,
                $itemsInput,
                $payload,
                $idempotencyKey,
                $payloadFingerprint,
                $orderDate
            ) {
                if ($idempotencyKey !== null) {
                    $existing = SalesOrder::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing) {
                        if (
                            $payloadFingerprint !== null &&
                            $existing->payload_fingerprint !== null &&
                            !hash_equals((string) $existing->payload_fingerprint, $payloadFingerprint)
                        ) {
                            throw new HttpResponseException(ApiResponse::error(
                                title: 'Konflik Idempotency Checkout',
                                message: 'Kunci idempotency sudah digunakan untuk detail pesanan yang berbeda.',
                                statusCode: HttpResponse::HTTP_CONFLICT,
                                errorCode: 'ERR_IDEMPOTENCY_CONFLICT'
                            ));
                        }

                        $existing->load('items');
                        $existing->setAttribute('was_idempotent_replay', true);
                        return $existing;
                    }
                }

                $orderNumber = $this->generateNextOrderNumber($tenantId, $orderDate);

                $subtotal = 0.0;
                $totalItemDiscount = 0.0;

                // Urutkan item berdasarkan product_variant_id secara konsisten untuk mencegah deadlock saat lockForUpdate paralel
            usort(
                $itemsInput,
                static fn (array $a, array $b) => ((int) ($a['product_variant_id'] ?? 0)) <=> ((int) ($b['product_variant_id'] ?? 0))
            );

            foreach ($itemsInput as $item) {
                    $qty = (float) ($item['quantity'] ?? 1);
                    $price = (float) ($item['unit_price'] ?? 0);
                    $disc = (float) ($item['discount_amount'] ?? 0);
                    $subtotal += ($qty * $price);
                    $totalItemDiscount += $disc;
                }

                $shippingCost = (float) ($payload['shipping_cost'] ?? 0.0);
                $orderDiscount = (float) ($payload['discount_amount'] ?? $totalItemDiscount);
                $grandTotal = max(0.0, $subtotal - $orderDiscount + $shippingCost);

                // 1. Simpan SalesOrder
                $order = SalesOrder::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'order_number' => $orderNumber,
                    'idempotency_key' => $idempotencyKey,
                    'payload_fingerprint' => $payloadFingerprint,
                    'online_store_id' => $payload['online_store_id'] ?? null,
                'sales_channel_account_id' => $payload['sales_channel_account_id'] ?? null,
                'customer_id' => $payload['customer_id'] ?? null,
                'customer_name' => $payload['customer_name'] ?? 'Pelanggan Online',
                'customer_phone' => $payload['customer_phone'] ?? null,
                'customer_email' => $payload['customer_email'] ?? null,
                'shipping_address' => $payload['shipping_address'] ?? null,
                'shipping_city' => $payload['shipping_city'] ?? null,
                'shipping_postal_code' => $payload['shipping_postal_code'] ?? null,
                'delivery_method' => $payload['delivery_method'] ?? null,
                'shipping_provider_id' => $payload['shipping_provider_id'] ?? null,
                'shipping_rate_id' => $payload['shipping_rate_id'] ?? null,
                'shipping_service_name' => $payload['shipping_service_name'] ?? null,
                'subtotal' => $subtotal,
                'discount_amount' => $orderDiscount,
                'shipping_cost' => $shippingCost,
                'tax_amount' => 0.0,
                'grand_total' => $grandTotal,
                'payment_method' => $payload['payment_method'] ?? 'bank_transfer',
                'payment_status' => $payload['payment_status'] ?? 'unpaid',
                'payment_instructions_snapshot' => $payload['payment_instructions_snapshot'] ?? null,
                'status' => 'pending',
                'notes' => $payload['notes'] ?? null,
            ]);

            // 2. Simpan Item & Reservasi Stok Fisik di Gudang (TTL sesuai pengaturan Omnichannel)
            $ttlMinutes = 30;
            $settingRow = DB::table('tenant_settings')
                ->where('tenant_id', $tenantId)
                ->where('setting_key', 'omnichannel_settings')
                ->first();
            if ($settingRow && !empty($settingRow->setting_value)) {
                $decoded = json_decode((string) $settingRow->setting_value, true);
                if (is_array($decoded) && !empty($decoded['reservation_ttl_minutes'])) {
                    $ttlMinutes = max(5, min(1440, (int) $decoded['reservation_ttl_minutes']));
                }
            }

            // Urutkan item berdasarkan product_variant_id secara konsisten untuk mencegah deadlock saat lockForUpdate paralel
            usort(
                $itemsInput,
                static fn (array $a, array $b) => ((int) ($a['product_variant_id'] ?? 0)) <=> ((int) ($b['product_variant_id'] ?? 0))
            );

            foreach ($itemsInput as $item) {
                $variantId = (int) $item['product_variant_id'];
                $qty = (float) $item['quantity'];
                $price = (float) $item['unit_price'];
                $disc = (float) ($item['discount_amount'] ?? 0);
                $itemSubtotal = ($qty * $price) - $disc;

                // Varian wajib milik tenant pemesan agar produk toko lain tidak bisa dipesan
                // Pastikan relasi product juga bypass global scope karena checkout storefront bersifat publik (tanpa auth)
                $variant = ProductVariant::withoutGlobalScopes()
                    ->with(['product' => fn ($q) => $q->withoutGlobalScopes()])
                    ->where('tenant_id', $tenantId)
                    ->where('id', $variantId)
                    ->first();

                if (!$variant) {
                    throw ValidationException::withMessages([
                        'items' => "Produk varian #{$variantId} tidak terdaftar pada toko ini.",
                    ]);
                }

                $resolvedProductName = $variant->product?->product_name
                    ?: DB::table('products')->where('id', $variant->product_id)->value('product_name')
                    ?: 'Produk';

                SalesOrderItem::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'sales_order_id' => $order->id,
                    'product_variant_id' => $variantId,
                    'product_name' => $resolvedProductName,
                    'variant_name' => $variant->variant_name,
                    'sku' => $variant->sku,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'discount_amount' => $disc,
                    'subtotal' => $itemSubtotal,
                ]);

                // Soft-reservation di Modul 4
                $this->inventoryService->reserveStock(
                    tenantId: $tenantId,
                    warehouseId: $warehouseId,
                    productVariantId: $variantId,
                    quantity: $qty,
                    reservationType: 'omnichannel',
                    referenceId: $order->id,
                    ttlMinutes: $ttlMinutes
                );
            }

            // 3. Tulis Domain Event ke Transactional Outbox
            $envelope = EventEnvelope::create(
                eventType: 'omnichannel.order.created',
                aggregateType: 'SalesOrder',
                aggregateId: $order->id,
                tenantId: $tenantId,
                branchId: null,
                data: [
                    'order_id' => $order->id,
                    'order_number' => $orderNumber,
                    'grand_total' => $grandTotal,
                    'warehouse_id' => $warehouseId,
                    'created_at' => Carbon::now()->toIso8601String(),
                ]
            );
            $this->outboxService->record($envelope);

            return $order->load('items');
        }, 5);
        } catch (UniqueConstraintViolationException $e) {
            if ($idempotencyKey !== null) {
                $existing = SalesOrder::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    if (
                        $payloadFingerprint !== null &&
                        $existing->payload_fingerprint !== null &&
                        !hash_equals((string) $existing->payload_fingerprint, $payloadFingerprint)
                    ) {
                        throw new HttpResponseException(ApiResponse::error(
                            title: 'Konflik Idempotency Checkout',
                            message: 'Kunci idempotency sudah digunakan untuk detail pesanan yang berbeda.',
                            statusCode: HttpResponse::HTTP_CONFLICT,
                            errorCode: 'ERR_IDEMPOTENCY_CONFLICT'
                        ));
                    }

                    $existing->load('items');
                    $existing->setAttribute('was_idempotent_replay', true);
                    return $existing;
                }
            }
            throw $e;
        }
    }

    /**
     * Konfirmasi Pesanan Online & Konversi Menjadi Dokumen Penjualan Resmi (Sale Modul 3)
     */
    public function confirmOrder(
        int $tenantId,
        int $orderId,
        int $branchId,
        int $warehouseId,
        int $userId,
        ?int $paymentMethodId = null,
        ?int $cashierShiftId = null,
        float $marketplaceFeeAmount = 0.0,
        float $taxWithheldAmount = 0.0,
        string $taxMode = 'store_tax'
    ): array {
        return DB::transaction(function () use (
            $tenantId,
            $orderId,
            $branchId,
            $warehouseId,
            $userId,
            $paymentMethodId,
            $cashierShiftId,
            $marketplaceFeeAmount,
            $taxWithheldAmount,
            $taxMode
        ) {
            $order = SalesOrder::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $orderId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->status !== 'pending') {
                throw new RuntimeException("Hanya pesanan berstatus 'pending' yang dapat dikonfirmasi.");
            }

            // API-07: Pastikan 1 sales_order_id tidak menghasilkan transaksi Sale ganda
            $existingSale = Sale::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('sales_order_id', $order->id)
                ->lockForUpdate()
                ->first();
            if ($existingSale) {
                throw new RuntimeException("Pesanan #{$order->order_number} sudah pernah dikonversi menjadi transaksi penjualan ({$existingSale->invoice_number}).");
            }

            // OP-HIGH-02: Pastikan metode pembayaran valid, aktif, dan milik tenant agar Sale paid selalu memiliki Payment & PaymentAllocation
            $resolvedPm = null;
            if ($paymentMethodId !== null) {
                $resolvedPm = PaymentMethod::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('id', $paymentMethodId)
                    ->where('is_active', true)
                    ->first();

                if (!$resolvedPm) {
                    throw new HttpResponseException(ApiResponse::error(
                        title: 'Metode Pembayaran Tidak Valid',
                        message: 'Metode pembayaran tidak ditemukan, nonaktif, atau bukan milik tenant ini.',
                        statusCode: HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
                        errorCode: 'ERR_INVALID_PAYMENT_METHOD'
                    ));
                }
            } else {
                $resolvedPmId = $this->resolveDefaultActivePaymentMethodId($tenantId, (string) ($order->payment_method ?? ''));
                if (!$resolvedPmId) {
                    throw new HttpResponseException(ApiResponse::error(
                        title: 'Metode Pembayaran Diperlukan',
                        message: 'Tenant belum memiliki metode pembayaran aktif untuk mencatat pembayaran pesanan.',
                        statusCode: HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
                        errorCode: 'ERR_PAYMENT_METHOD_REQUIRED'
                    ));
                }
                $resolvedPm = PaymentMethod::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('id', $resolvedPmId)
                    ->firstOrFail();
            }

            $effectivePaymentMethodId = (int) $resolvedPm->id;
            $isCashMethod = (bool) $resolvedPm->is_cash;

            // 1. Dapatkan reservasi aktif pesanan ini
            $reservations = InventoryReservation::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('reference_id', $order->id)
                ->where('reservation_type', 'omnichannel')
                ->where('status', 'active')
                ->get();

            // 2. Buat Dokumen Penjualan Resmi (Sale) dengan sequence atomik
            $dateStr = Carbon::now()->format('Ymd');
            $invoiceNumber = app(\App\Modules\Sales\Application\Services\PosSalesService::class)
                ->generateNextInvoiceNumber($tenantId, $branchId, 'INV-ONL', 4);

            $effectiveTaxAmount = in_array($taxMode, ['withheld_by_marketplace', 'non_taxable'], true)
                ? 0.0
                : (float) $order->tax_amount;
            $fee = max(0.0, $marketplaceFeeAmount);
            $taxWithheld = $taxMode === 'non_taxable' ? 0.0 : max(0.0, $taxWithheldAmount);
            $netPayout = max(0.0, (float) $order->grand_total - $fee - $taxWithheld);

            $extraNotes = [];
            if ($fee > 0) {
                $extraNotes[] = 'Biaya Marketplace: Rp ' . number_format($fee, 0, ',', '.');
            }
            if ($taxMode === 'withheld_by_marketplace') {
                $extraNotes[] = 'Pajak Dipotong Marketplace: Rp ' . number_format($taxWithheld, 0, ',', '.');
            } elseif ($taxMode === 'non_taxable') {
                $extraNotes[] = 'Barang Tidak Kena Pajak (Bebas Pajak)';
            }
            if ($fee > 0 || $taxWithheld > 0) {
                $extraNotes[] = 'Net Payout: Rp ' . number_format($netPayout, 0, ',', '.');
            }

            $sale = Sale::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'pos_terminal_id' => null,
                'cashier_shift_id' => $cashierShiftId,
                'customer_id' => $order->customer_id,
                'user_id' => $userId,
                'sales_order_id' => $order->id,
                'invoice_number' => $invoiceNumber,
                'offline_sale_uuid' => null,
                'sale_date' => Carbon::now(),
                'order_type' => 'online',
                'subtotal' => $order->subtotal,
                'discount_amount' => $order->discount_amount,
                'tax_amount' => $effectiveTaxAmount,
                'additional_charges_amount' => $order->shipping_cost,
                'marketplace_fee_amount' => $fee,
                'tax_withheld_amount' => $taxWithheld,
                'tax_mode' => $taxMode,
                'net_payout_amount' => $netPayout,
                'rounding_amount' => 0.0,
                'grand_total' => $order->grand_total,
                'paid_amount' => $order->grand_total,
                'change_amount' => 0.0,
                'payment_status' => 'paid',
                'status' => 'completed',
                'notes' => trim("Konversi dari Pesanan Online #{$order->order_number}" . (!empty($extraNotes) ? ' | ' . implode(' | ', $extraNotes) : '')),
            ]);

            // 3. Penuhi Reservasi dan Catat SaleItem
            $orderItems = SalesOrderItem::withoutGlobalScopes()
                ->where('sales_order_id', $order->id)
                ->get();

            foreach ($orderItems as $item) {
                // Cari reservasi terkait
                $res = $reservations->firstWhere('product_variant_id', $item->product_variant_id);
                $unitCost = 0.0;

                if ($res) {
                    $fulfillResult = $this->inventoryService->fulfillReservation(
                        tenantId: $tenantId,
                        reservationId: $res->id,
                        transactionType: 'online_sale',
                        referenceType: 'Sale',
                        referenceId: $sale->id,
                        userId: $userId
                    );
                    $unitCost = $fulfillResult['unit_cost'] ?? 0.0;
                } else {
                    // Fallback jika tidak ada reservasi langsung potong stok
                    $stockOut = $this->inventoryService->recordStockOut(
                        tenantId: $tenantId,
                        warehouseId: $warehouseId,
                        productVariantId: $item->product_variant_id,
                        quantity: (float) $item->quantity,
                        transactionType: 'online_sale',
                        referenceType: 'Sale',
                        referenceId: $sale->id,
                        userId: $userId,
                        notes: "Penjualan Online {$invoiceNumber}"
                    );
                    $unitCost = $stockOut['unit_cost'] ?? 0.0;
                }

                $variant = ProductVariant::withoutGlobalScopes()
                    ->with('baseUnit')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $item->product_variant_id)
                    ->first();

                SaleItem::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'sale_id' => $sale->id,
                    'product_variant_id' => $item->product_variant_id,
                    'unit_id' => $variant ? $variant->base_unit_id : null,
                    'product_name' => $item->product_name,
                    'variant_name' => $item->variant_name,
                    'sku' => $item->sku,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'unit_cost' => $unitCost,
                    'discount_percent' => 0.0,
                    'discount_amount' => $item->discount_amount,
                    'tax_amount' => 0.0,
                    'subtotal' => $item->subtotal,
                    'total' => $item->subtotal,
                ]);
            }

            // 4. Wajib Catat Payment & PaymentAllocation untuk Sale berstatus paid
            $payNumber = sprintf('PAY-ONL-%s-%04d', $dateStr, $sale->id);
            $payment = Payment::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'payment_number' => $payNumber,
                'payment_method_id' => $effectivePaymentMethodId,
                'payment_date' => Carbon::now(),
                'tender_amount' => $order->grand_total,
                'change_amount' => 0.0,
                'net_amount' => $netPayout,
                'payment_type' => 'sale',
                'reference_number' => $order->order_number,
                'status' => 'completed',
                'idempotency_key' => (string) Str::uuid(),
                'user_id' => $userId,
            ]);
            $createdPaymentId = (int) $payment->id;

            PaymentAllocation::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'payment_id' => $payment->id,
                'allocatable_type' => 'sale',
                'allocatable_id' => $sale->id,
                'amount' => $order->grand_total,
            ]);

            // 4b. Auto-Journaling SAK EMKM & Buku Kas untuk Pesanan Online yang Dikonfirmasi (BF-OMNI-001)
            $glService = app(\App\Modules\Finance\Application\Services\GeneralLedgerService::class);
            $glService->createSaleJournal($sale->load('items'));
            if ($netPayout > 0.0001) {
                $finAccountId = $glService->resolveDefaultFinancialAccountId(
                    tenantId: $tenantId,
                    isCash: $isCashMethod,
                    branchId: $branchId
                );
                $glService->recordFinancialTransaction(
                    tenantId: $tenantId,
                    financialAccountId: $finAccountId,
                    direction: 'in',
                    amount: $netPayout,
                    sourceType: 'online_sale',
                    sourceId: (int) $sale->id,
                    paymentId: $createdPaymentId,
                    notes: "Penjualan Online {$order->order_number} ({$invoiceNumber})",
                    userId: $userId
                );
            }

            // 5. Update Status Pesanan Online
            $order->marketplace_fee_amount = $fee;
            $order->tax_withheld_amount = $taxWithheld;
            $order->tax_mode = $taxMode;
            $order->net_payout_amount = $netPayout;
            $order->status = 'confirmed';
            $order->payment_status = 'paid';
            $order->save();

            // 6. Tulis Domain Event ke Transactional Outbox
            $envelope = EventEnvelope::create(
                eventType: 'omnichannel.order.confirmed',
                aggregateType: 'SalesOrder',
                aggregateId: $order->id,
                tenantId: $tenantId,
                branchId: $branchId,
                data: [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'sale_id' => $sale->id,
                    'invoice_number' => $invoiceNumber,
                    'grand_total' => $order->grand_total,
                    'marketplace_fee_amount' => $fee,
                    'tax_withheld_amount' => $taxWithheld,
                    'tax_mode' => $taxMode,
                    'net_payout' => $netPayout,
                    'confirmed_at' => Carbon::now()->toIso8601String(),
                ]
            );
            $this->outboxService->record($envelope);

            return [
                'order' => $order->fresh(),
                'sale' => $sale->load('items'),
                'financial_breakdown' => [
                    'gross_total' => (float) $order->grand_total,
                    'marketplace_fee_amount' => $fee,
                    'tax_withheld_amount' => $taxWithheld,
                    'tax_mode' => $taxMode,
                    'net_payout' => $netPayout,
                ],
            ];
        }, 5);
    }

    /**
     * Batalkan Pesanan Online dan Lepas Reservasi Stok
     */
    public function cancelOrder(int $tenantId, int $orderId): SalesOrder
    {
        return DB::transaction(function () use ($tenantId, $orderId) {
            $order = SalesOrder::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $orderId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->status !== 'pending') {
                throw new RuntimeException("Pesanan dengan status '{$order->status}' tidak dapat dibatalkan langsung. Gunakan alur Retur/Void untuk pesanan yang sudah dikonfirmasi.");
            }

            $reservations = InventoryReservation::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('reference_id', $order->id)
                ->where('reservation_type', 'omnichannel')
                ->where('status', 'active')
                ->get();

            foreach ($reservations as $res) {
                $this->inventoryService->releaseReservation($tenantId, $res->id);
            }

            $order->status = 'cancelled';
            $order->save();

            // Tulis Domain Event Pembatalan ke Transactional Outbox (AUD3-MED-05)
            $envelope = EventEnvelope::create(
                eventType: 'omnichannel.order.cancelled',
                aggregateType: 'SalesOrder',
                aggregateId: $order->id,
                tenantId: $tenantId,
                branchId: $order->branch_id ? (int) $order->branch_id : null,
                data: [
                    'sales_order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'cancelled_at' => now()->toIso8601String(),
                ]
            );
            $this->outboxService->record($envelope);

            return $order;
        });
    }

    /**
     * Setujui Bukti Pembayaran Manual & Konfirmasi Pesanan melalui Business Engine Resmi
     */
    public function approvePaymentProof(
        int $tenantId,
        int $orderId,
        int $proofId,
        int $userId,
        int $branchId,
        int $warehouseId,
        ?int $paymentMethodId = null,
        ?int $cashierShiftId = null
    ): array {
        return DB::transaction(function () use (
            $tenantId,
            $orderId,
            $proofId,
            $userId,
            $branchId,
            $warehouseId,
            $paymentMethodId,
            $cashierShiftId
        ) {
            $order = SalesOrder::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $orderId)
                ->lockForUpdate()
                ->firstOrFail();

            $proof = SalesOrderPaymentProof::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('sales_order_id', $orderId)
                ->where('id', $proofId)
                ->lockForUpdate()
                ->firstOrFail();

            // Idempotent replay jika bukti ini sudah diverifikasi sebelumnya
            if ($proof->verification_status === 'verified') {
                $existingSale = Sale::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('sales_order_id', $orderId)
                    ->with('items')
                    ->first();

                return [
                    'already_verified' => true,
                    'proof' => $proof->load('verifiedByUser:id,name'),
                    'order' => $order,
                    'sale' => $existingSale,
                ];
            }

            if ($proof->verification_status === 'rejected') {
                throw new HttpResponseException(ApiResponse::error(
                    title: 'Bukti Pembayaran Sudah Ditolak',
                    message: 'Bukti pembayaran yang sudah ditolak tidak dapat disetujui.',
                    statusCode: HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_PROOF_ALREADY_REJECTED'
                ));
            }

            // Bukti lama tidak boleh disetujui bila sudah ada bukti lebih baru
            $hasNewerProof = SalesOrderPaymentProof::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('sales_order_id', $orderId)
                ->where('id', '>', $proofId)
                ->exists();

            if ($hasNewerProof) {
                throw new HttpResponseException(ApiResponse::error(
                    title: 'Bukti Pembayaran Sudah Kedaluwarsa',
                    message: 'Pelanggan telah mengunggah bukti pembayaran yang lebih baru. Verifikasi bukti terbaru.',
                    statusCode: HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_SUPERSEDED_PAYMENT_PROOF'
                ));
            }

            $existingSale = Sale::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('sales_order_id', $orderId)
                ->lockForUpdate()
                ->first();

            if ($order->payment_status === 'paid' || $order->status !== 'pending' || $existingSale) {
                throw new HttpResponseException(ApiResponse::error(
                    title: 'Pesanan Sudah Dibayar / Dikonfirmasi',
                    message: 'Pesanan ini sudah lunas atau dikonfirmasi sebelumnya sehingga tidak dapat diproses ulang.',
                    statusCode: HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_ORDER_ALREADY_PAID'
                ));
            }

            $resolvedPaymentMethodId = $paymentMethodId;
            if ($resolvedPaymentMethodId !== null) {
                $selectedPm = PaymentMethod::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('id', $resolvedPaymentMethodId)
                    ->where('is_active', true)
                    ->first();

                if (!$selectedPm || (bool) $selectedPm->is_cash) {
                    throw new HttpResponseException(ApiResponse::error(
                        title: 'Metode Pembayaran Tidak Sesuai',
                        message: 'Persetujuan bukti transfer/QRIS hanya boleh menggunakan metode pembayaran non-tunai (Transfer/QRIS/E-Wallet), bukan tunai.',
                        statusCode: HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
                        errorCode: 'ERR_INVALID_PAYMENT_METHOD_FOR_PROOF'
                    ));
                }
            } else {
                $resolvedPaymentMethodId = $this->resolveNonCashPaymentMethodId($tenantId, (string) ($order->payment_method ?? ''));
                if (!$resolvedPaymentMethodId) {
                    throw new HttpResponseException(ApiResponse::error(
                        title: 'Metode Pembayaran Non-Tunai Diperlukan',
                        message: 'Tenant belum memiliki metode pembayaran non-tunai aktif untuk menyetujui bukti transfer/QRIS.',
                        statusCode: HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
                        errorCode: 'ERR_INVALID_PAYMENT_METHOD_FOR_PROOF'
                    ));
                }
            }

            $proof->verification_status = 'verified';
            $proof->verified_by_user_id = $userId;
            $proof->verified_at = Carbon::now();
            $proof->rejection_reason = null;
            $proof->save();

            // Jalankan Business Engine resmi (Sale, SaleItem, Payment, PaymentAllocation, GL, CashBook)
            $confirmResult = $this->confirmOrder(
                tenantId: $tenantId,
                orderId: $orderId,
                branchId: $branchId,
                warehouseId: $warehouseId,
                userId: $userId,
                paymentMethodId: $resolvedPaymentMethodId,
                cashierShiftId: $cashierShiftId
            );

            return [
                'already_verified' => false,
                'proof' => $proof->fresh()->load('verifiedByUser:id,name'),
                'order' => $confirmResult['order'],
                'sale' => $confirmResult['sale'],
                'financial_breakdown' => $confirmResult['financial_breakdown'],
            ];
        }, 5);
    }

    /**
     * Tolak Bukti Pembayaran Manual dengan Alasan Wajib (Mempertahankan Histori & File)
     */
    public function rejectPaymentProof(
        int $tenantId,
        int $orderId,
        int $proofId,
        int $userId,
        string $rejectionReason
    ): array {
        return DB::transaction(function () use ($tenantId, $orderId, $proofId, $userId, $rejectionReason) {
            $order = SalesOrder::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $orderId)
                ->lockForUpdate()
                ->firstOrFail();

            $proof = SalesOrderPaymentProof::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('sales_order_id', $orderId)
                ->where('id', $proofId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($proof->verification_status !== 'pending') {
                throw new HttpResponseException(ApiResponse::error(
                    title: 'Bukti Sudah Diverifikasi',
                    message: "Bukti pembayaran berstatus '{$proof->verification_status}' tidak dapat ditolak.",
                    statusCode: HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_PROOF_NOT_PENDING'
                ));
            }

            if ($order->payment_status === 'paid' || $order->status !== 'pending') {
                throw new HttpResponseException(ApiResponse::error(
                    title: 'Pesanan Sudah Dibayar / Dikonfirmasi',
                    message: 'Pesanan yang sudah lunas atau dikonfirmasi tidak dapat diubah status pembayarannya.',
                    statusCode: HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_ORDER_ALREADY_PAID'
                ));
            }

            $proof->verification_status = 'rejected';
            $proof->verified_by_user_id = $userId;
            $proof->verified_at = Carbon::now();
            $proof->rejection_reason = trim($rejectionReason);
            $proof->save();

            // Hanya ubah payment_status order jika tidak ada bukti pending lebih baru
            $hasNewerPending = SalesOrderPaymentProof::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('sales_order_id', $orderId)
                ->where('id', '>', $proofId)
                ->where('verification_status', 'pending')
                ->exists();

            if (!$hasNewerPending) {
                $order->payment_status = 'failed';
                $order->save();
            }

            return [
                'proof' => $proof->fresh()->load('verifiedByUser:id,name'),
                'order' => $order->fresh(),
            ];
        }, 5);
    }

    private function resolveNonCashPaymentMethodId(int $tenantId, string $preferredMethod): ?int
    {
        $methods = PaymentMethod::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('is_cash', false)
            ->get();

        if ($methods->isEmpty()) {
            return null;
        }

        $preferred = strtolower($preferredMethod);
        if ($preferred !== '') {
            $match = $methods->first(function (PaymentMethod $m) use ($preferred) {
                $code = strtolower((string) ($m->code ?? ''));
                $name = strtolower((string) ($m->name ?? ''));
                return str_contains($code, $preferred) || str_contains($name, $preferred);
            });
            if ($match) {
                return (int) $match->id;
            }
        }

        return (int) $methods->first()->id;
    }

    private function resolveDefaultActivePaymentMethodId(int $tenantId, string $preferredMethod): ?int
    {
        $methods = PaymentMethod::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('is_cash')
            ->orderBy('id')
            ->get();

        if ($methods->isEmpty()) {
            return null;
        }

        $preferred = strtolower($preferredMethod);
        if ($preferred !== '') {
            $match = $methods->first(function (PaymentMethod $m) use ($preferred) {
                $code = strtolower((string) ($m->code ?? ''));
                $name = strtolower((string) ($m->name ?? ''));
                return str_contains($code, $preferred) || str_contains($name, $preferred);
            });
            if ($match) {
                return (int) $match->id;
            }
        }

        $nonCash = $methods->first(fn (PaymentMethod $m) => !$m->is_cash);
        return (int) ($nonCash?->id ?? $methods->first()->id);
    }
}
