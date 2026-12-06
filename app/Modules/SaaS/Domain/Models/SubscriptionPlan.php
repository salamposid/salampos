<?php

namespace App\Modules\SaaS\Domain\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model
{
    protected $table = 'subscription_plans';

    protected $fillable = [
        'code',
        'name',
        'description',
        'price_monthly',
        'price_yearly',
        'is_active',
        'is_available_for_new',
        'sort_order',
    ];

    protected $casts = [
        'price_monthly' => 'float',
        'price_yearly' => 'float',
        'is_active' => 'boolean',
        'is_available_for_new' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function planFeatures(): HasMany
    {
        return $this->hasMany(PlanFeature::class, 'subscription_plan_id');
    }

    public function features(): BelongsToMany
    {
        return $this->belongsToMany(
            Feature::class,
            'plan_features',
            'subscription_plan_id',
            'feature_id'
        )->withPivot('is_enabled')->withTimestamps();
    }

    public function entitlements(): HasMany
    {
        return $this->hasMany(PlanEntitlement::class, 'subscription_plan_id');
    }
}
