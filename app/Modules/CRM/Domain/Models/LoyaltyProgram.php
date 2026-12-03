<?php

namespace App\Modules\CRM\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LoyaltyProgram extends Model
{
    use BelongsToTenant;

    protected $table = 'loyalty_programs';

    protected $fillable = [
        'tenant_id',
        'program_name',
        'points_per_amount',
        'minimum_transaction',
        'redemption_value',
        'expiry_days',
        'is_active',
    ];

    protected $casts = [
        'points_per_amount' => 'decimal:4',
        'minimum_transaction' => 'decimal:4',
        'redemption_value' => 'decimal:4',
        'expiry_days' => 'integer',
        'is_active' => 'boolean',
    ];

    public function accounts(): HasMany
    {
        return $this->hasMany(LoyaltyAccount::class, 'loyalty_program_id');
    }
}
