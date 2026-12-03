<?php

namespace App\Modules\Sales\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    use BelongsToTenant;

    protected $table = 'payments';

    protected $fillable = [
        'tenant_id',
        'payment_number',
        'payment_method_id',
        'payment_date',
        'tender_amount',
        'change_amount',
        'net_amount',
        'payment_type', // sale, receivable_collection, customer_deposit
        'reference_number',
        'status', // pending, completed, failed, refunded
        'idempotency_key',
        'user_id',
    ];

    protected $casts = [
        'payment_date' => 'datetime',
        'tender_amount' => 'decimal:4',
        'change_amount' => 'decimal:4',
        'net_amount' => 'decimal:4',
    ];

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'payment_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
