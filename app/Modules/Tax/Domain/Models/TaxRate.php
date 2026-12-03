<?php

namespace App\Modules\Tax\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaxRate extends Model
{
    use BelongsToTenant;

    protected $table = 'tax_rates';

    protected $fillable = [
        'tenant_id',
        'tax_category_id',
        'name',
        'rate',
        'valid_from',
        'valid_to',
        'is_active',
    ];

    protected $casts = [
        'rate' => 'decimal:4',
        'is_active' => 'boolean',
        'valid_from' => 'date',
        'valid_to' => 'date',
    ];

    public function rules(): HasMany
    {
        return $this->hasMany(TaxRule::class, 'tax_rate_id');
    }
}
