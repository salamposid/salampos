<?php

namespace App\Modules\Omnichannel\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShippingRate extends Model
{
    use BelongsToTenant;

    protected $table = 'shipping_rates';

    protected $fillable = [
        'tenant_id',
        'shipping_provider_id',
        'origin_city',
        'destination_city',
        'rate_type',
        'base_rate',
        'per_kg_rate',
        'estimated_delivery_days',
        'is_active',
    ];

    protected $casts = [
        'base_rate' => 'decimal:4',
        'per_kg_rate' => 'decimal:4',
        'is_active' => 'boolean',
    ];

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ShippingProvider::class, 'shipping_provider_id');
    }
}
