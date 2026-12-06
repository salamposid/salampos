<?php

namespace App\Modules\Platform\Domain\Models;

use Illuminate\Database\Eloquent\Model;

class LandingPageVersion extends Model
{
    protected $table = 'landing_page_versions';

    protected $fillable = [
        'version_number',
        'status',
        'label',
        'content',
        'seo_snapshot',
        'created_by',
        'published_by',
        'published_at',
    ];

    protected $casts = [
        'version_number' => 'integer',
        'content' => 'array',
        'seo_snapshot' => 'array',
        'created_by' => 'integer',
        'published_by' => 'integer',
        'published_at' => 'datetime',
    ];
}
