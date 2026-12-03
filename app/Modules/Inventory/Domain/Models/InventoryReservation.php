<?php

namespace App\Modules\Inventory\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Catalog\Domain\Models\ProductVariant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryReservation extends Model
{
    use BelongsToTenant;

    protected $table = 'inventory_reservations';

    protected $fillable = [
        'tenant_id',
        'warehouse_id',
        'product_variant_id',
        'warehouse_location_id',
        'reservation_type',
        'reference_id',
        'reserved_qty',
        'status',
        'expires_at',
    ];

    protected $casts = [
        'reserved_qty' => 'decimal:6',
        'expires_at' => 'datetime',
    ];

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
