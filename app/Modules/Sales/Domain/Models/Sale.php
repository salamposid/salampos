<?php

namespace App\Modules\Sales\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use App\Modules\CRM\Domain\Models\Customer;
use App\Modules\CRM\Domain\Models\CustomerRecipient;
use App\Modules\Finance\Domain\Models\Receivable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Sale extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'sales';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'warehouse_id',
        'pos_terminal_id',
        'cashier_shift_id',
        'customer_id',
        'recipient_id',
        'recipient_name',
        'user_id',
        'sales_order_id',
        'invoice_number',
        'offline_sale_uuid',
        'sale_date',
        'order_type',
        'subtotal',
        'discount_amount',
        'tax_amount',
        'additional_charges_amount',
        'marketplace_fee_amount',
        'tax_withheld_amount',
        'tax_mode',
        'net_payout_amount',
        'rounding_amount',
        'grand_total',
        'paid_amount',
        'store_credit_amount',
        'change_amount',
        'payment_status',
        'status',
        'notes',
        'receipt_snapshot',
    ];

    protected $casts = [
        'sale_date' => 'datetime',
        'subtotal' => 'decimal:4',
        'discount_amount' => 'decimal:4',
        'tax_amount' => 'decimal:4',
        'additional_charges_amount' => 'decimal:4',
        'marketplace_fee_amount' => 'decimal:4',
        'tax_withheld_amount' => 'decimal:4',
        'net_payout_amount' => 'decimal:4',
        'rounding_amount' => 'decimal:4',
        'grand_total' => 'decimal:4',
        'paid_amount' => 'decimal:4',
        'store_credit_amount' => 'decimal:4',
        'change_amount' => 'decimal:4',
        'receipt_snapshot' => 'array',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class, 'sale_id');
    }

    public function cashierShift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'cashier_shift_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id')->withTrashed();
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(CustomerRecipient::class, 'recipient_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function receivable(): HasOne
    {
        return $this->hasOne(Receivable::class, 'sale_id');
    }

    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'allocatable_id')
            ->where('allocatable_type', 'sale');
    }
}
