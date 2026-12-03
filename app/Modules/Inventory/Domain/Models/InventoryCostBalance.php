<?php

namespace App\Modules\Inventory\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Catalog\Domain\Models\ProductVariant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryCostBalance extends Model
{
    use BelongsToTenant;

    protected $table = 'inventory_cost_balances';

    protected $fillable = [
        'tenant_id',
        'warehouse_id',
        'product_variant_id',
        'total_quantity',
        'total_value',
        'moving_average_cost',
        'last_calculated_at',
    ];

    protected $casts = [
        'total_quantity' => 'decimal:6',
        'total_value' => 'decimal:4',
        'moving_average_cost' => 'decimal:4',
        'last_calculated_at' => 'datetime',
    ];

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
