<?php

namespace App\Modules\Omnichannel\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class SalesChannel extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'sales_channels';

    protected $fillable = [
        'tenant_id',
        'code',
        'name',
        'channel_type',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
