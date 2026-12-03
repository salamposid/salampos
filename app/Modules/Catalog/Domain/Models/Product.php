<?php

namespace App\Modules\Catalog\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use BelongsToTenant;

    protected $table = 'products';

    protected $fillable = [
        'tenant_id',
        'product_category_id',
        'brand_id',
        'product_code',
        'product_name',
        'slug',
        'product_type',
        'description',
        'image_url',
        'has_variants',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'has_variants' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id');
    }

    public function defaultVariant()
    {
        return $this->hasOne(ProductVariant::class, 'product_id')->where('is_default', true);
    }
}
