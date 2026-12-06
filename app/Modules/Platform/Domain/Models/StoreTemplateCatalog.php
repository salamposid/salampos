<?php

namespace App\Modules\Platform\Domain\Models;

use Illuminate\Database\Eloquent\Model;

class StoreTemplateCatalog extends Model
{
    protected $table = 'store_template_catalogs';

    protected $fillable = [
        'template_key',
        'is_available',
        'is_featured',
        'sort_order',
        'catalog_category',
        'badge_label',
        'marketing_description',
        'thumbnail_url',
        'preview_images',
        'updated_by',
    ];

    protected $casts = [
        'is_available' => 'boolean',
        'is_featured' => 'boolean',
        'sort_order' => 'integer',
        'preview_images' => 'array',
        'updated_by' => 'integer',
    ];
}
