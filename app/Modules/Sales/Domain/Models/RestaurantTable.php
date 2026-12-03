<?php

namespace App\Modules\Sales\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class RestaurantTable extends Model
{
    use BelongsToTenant;

    protected $table = 'restaurant_tables';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'table_number',
        'section',
        'capacity',
        'status',
        'customer_name',
        'current_cart',
        'active_sale_id',
        'notes',
    ];

    protected $casts = [
        'capacity' => 'integer',
        'current_cart' => 'array',
    ];
}
