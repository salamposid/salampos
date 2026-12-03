<?php

namespace App\Modules\CRM\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoyaltyTransaction extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'loyalty_transactions';

    protected $fillable = [
        'tenant_id',
        'loyalty_account_id',
        'customer_id',
        'loyalty_program_id',
        'source_type',
        'source_id',
        'transaction_type',
        'points',
        'balance_after',
        'expires_at',
        'created_at',
    ];

    protected $casts = [
        'points' => 'decimal:4',
        'balance_after' => 'decimal:4',
        'expires_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(LoyaltyAccount::class, 'loyalty_account_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(LoyaltyProgram::class, 'loyalty_program_id');
    }
}
