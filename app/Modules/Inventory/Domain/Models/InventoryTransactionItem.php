<?php

namespace App\Modules\Inventory\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Catalog\Domain\Models\ProductVariant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryTransactionItem extends Model
{
    use BelongsToTenant;

    protected $table = 'inventory_transaction_items';

    protected $fillable = [
        'tenant_id',
        'inventory_transaction_id',
        'product_variant_id',
        'warehouse_location_id',
        'inventory_lot_id',
        'quantity',
        'unit_cost',
        'total_cost',
        'balance_after_qty',
        'notes',
    ];

    protected $casts = [
        'quantity' => 'decimal:6',
        'unit_cost' => 'decimal:4',
        'total_cost' => 'decimal:4',
        'balance_after_qty' => 'decimal:6',
    ];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(InventoryTransaction::class, 'inventory_transaction_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
