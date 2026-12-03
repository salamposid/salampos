<?php

namespace App\Modules\Catalog\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductUnitConversion extends Model
{
    use BelongsToTenant;

    protected $table = 'product_unit_conversions';

    protected $fillable = [
        'tenant_id',
        'product_variant_id',
        'unit_id',
        'conversion_factor',
        'is_purchase_unit',
        'is_sales_unit',
        'is_default_purchase',
        'is_default_sales',
    ];

    protected $casts = [
        'conversion_factor' => 'decimal:6',
        'is_purchase_unit' => 'boolean',
        'is_sales_unit' => 'boolean',
        'is_default_purchase' => 'boolean',
        'is_default_sales' => 'boolean',
    ];

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }
}
