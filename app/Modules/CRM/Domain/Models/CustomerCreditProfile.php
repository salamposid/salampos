<?php

namespace App\Modules\CRM\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerCreditProfile extends Model
{
    use BelongsToTenant;

    protected $table = 'customer_credit_profiles';

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'credit_limit',
        'payment_term_days',
        'allow_overdue_sales',
        'status',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'credit_limit' => 'decimal:4',
        'payment_term_days' => 'integer',
        'allow_overdue_sales' => 'boolean',
        'approved_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
