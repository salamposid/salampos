<?php

namespace App\Modules\Sales\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PaymentMethod extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'payment_methods';

    protected $fillable = [
        'tenant_id',
        'code',
        'name',
        'type',
        'is_cash',
        'requires_approval',
        'fee_percentage',
        'fee_fixed',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_cash' => 'boolean',
        'requires_approval' => 'boolean',
        'is_active' => 'boolean',
        'fee_percentage' => 'decimal:4',
        'fee_fixed' => 'decimal:4',
        'sort_order' => 'integer',
    ];
}
