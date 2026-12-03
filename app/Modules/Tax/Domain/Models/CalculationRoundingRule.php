<?php

namespace App\Modules\Tax\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CalculationRoundingRule extends Model
{
    use BelongsToTenant;

    protected $table = 'calculation_rounding_rules';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'currency_code',
        'rounding_method',
        'rounding_unit',
        'apply_to_cash_only',
        'is_active',
    ];

    protected $casts = [
        'rounding_unit' => 'decimal:4',
        'apply_to_cash_only' => 'boolean',
        'is_active' => 'boolean',
    ];
}
