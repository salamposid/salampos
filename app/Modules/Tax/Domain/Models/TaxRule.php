<?php

namespace App\Modules\Tax\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxRule extends Model
{
    use BelongsToTenant;

    protected $table = 'tax_rules';

    protected $fillable = [
        'tenant_id',
        'tax_rate_id',
        'branch_id',
        'name',
        'scope',
        'is_inclusive',
        'priority',
        'is_compound',
        'is_active',
    ];

    protected $casts = [
        'is_inclusive' => 'boolean',
        'is_compound' => 'boolean',
        'is_active' => 'boolean',
        'priority' => 'integer',
    ];

    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'tax_rate_id');
    }
}
