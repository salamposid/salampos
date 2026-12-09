<?php

namespace App\Modules\CRM\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CustomerStoreCreditLedger extends Model
{
    use BelongsToTenant;

    protected $table = 'customer_store_credit_ledgers';

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'transaction_type',
        'amount',
        'balance_before',
        'balance_after',
        'reference_type',
        'reference_id',
        'idempotency_key',
        'created_by',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'balance_before' => 'decimal:4',
        'balance_after' => 'decimal:4',
    ];
}
