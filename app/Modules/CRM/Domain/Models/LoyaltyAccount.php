<?php

namespace App\Modules\CRM\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoyaltyAccount extends Model
{
    use BelongsToTenant;

    protected $table = 'loyalty_accounts';

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'loyalty_program_id',
        'current_points',
        'lifetime_points',
        'redeemed_points',
    ];

    protected $casts = [
        'current_points' => 'decimal:4',
        'lifetime_points' => 'decimal:4',
        'redeemed_points' => 'decimal:4',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
