<?php

namespace App\Modules\Inventory\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Catalog\Domain\Models\ProductVariant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryBalance extends Model
{
    use BelongsToTenant;

    protected $table = 'inventory_balances';

    protected $fillable = [
        'tenant_id',
        'warehouse_id',
        'warehouse_location_id',
        'product_variant_id',
        'on_hand_qty',
        'reserved_qty',
        'available_qty',
        'min_stock_qty',
        'max_stock_qty',
        'reorder_point_qty',
    ];

    protected $casts = [
        'on_hand_qty' => 'decimal:6',
        'reserved_qty' => 'decimal:6',
        'available_qty' => 'decimal:6',
        'min_stock_qty' => 'decimal:6',
        'max_stock_qty' => 'decimal:6',
        'reorder_point_qty' => 'decimal:6',
    ];

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }
}
