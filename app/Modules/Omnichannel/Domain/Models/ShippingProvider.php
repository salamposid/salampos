<?php

namespace App\Modules\Omnichannel\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ShippingProvider extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'shipping_providers';

    protected $fillable = [
        'tenant_id',
        'code',
        'name',
        'service_type',
        'tracking_url_template',
        'is_integrated_api',
        'is_active',
    ];

    protected $casts = [
        'is_integrated_api' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function rates(): HasMany
    {
        return $this->hasMany(ShippingRate::class, 'shipping_provider_id');
    }
}
