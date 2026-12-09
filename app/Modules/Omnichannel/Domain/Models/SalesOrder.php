<?php

namespace App\Modules\Omnichannel\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\CRM\Domain\Models\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SalesOrder extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'sales_orders';

    protected $fillable = [
        'tenant_id',
        'order_number',
        'idempotency_key',
        'payload_fingerprint',
        'online_store_id',
        'sales_channel_account_id',
        'customer_id',
        'customer_name',
        'customer_phone',
        'customer_email',
        'shipping_address',
        'shipping_city',
        'shipping_postal_code',
        'delivery_method',
        'shipping_provider_id',
        'shipping_rate_id',
        'shipping_service_name',
        'subtotal',
        'discount_amount',
        'shipping_cost',
        'marketplace_fee_amount',
        'tax_withheld_amount',
        'tax_mode',
        'net_payout_amount',
        'tax_amount',
        'grand_total',
        'payment_method',
        'payment_status',
        'payment_instructions_snapshot',
        'status',
        'notes',
    ];

    protected $casts = [
        'subtotal' => 'decimal:4',
        'discount_amount' => 'decimal:4',
        'shipping_cost' => 'decimal:4',
        'tax_amount' => 'decimal:4',
        'grand_total' => 'decimal:4',
        'payment_instructions_snapshot' => 'array',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class, 'sales_order_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id')->withTrashed();
    }

    public function onlineStore(): BelongsTo
    {
        return $this->belongsTo(OnlineStore::class, 'online_store_id');
    }

    public function paymentProofs(): HasMany
    {
        return $this->hasMany(SalesOrderPaymentProof::class, 'sales_order_id')->orderByDesc('created_at');
    }
}
