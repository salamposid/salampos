<?php

namespace App\Modules\Omnichannel\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class OnlineStore extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'online_stores';

    protected $fillable = [
        'tenant_id',
        'name',
        'slug',
        'domain',
        'tagline',
        'description',
        'logo_url',
        'banner_url',
        'primary_color',
        'template_key',
        'template_version',
        'template_customization',
        'is_published',
    ];

    protected $casts = [
        'is_published' => 'boolean',
        'template_customization' => 'array',
    ];
}
