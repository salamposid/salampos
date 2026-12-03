<?php

namespace App\Modules\Procurement\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseLandedCost extends Model
{
    use BelongsToTenant;

    protected $table = 'purchase_landed_costs';

    protected $fillable = [
        'tenant_id',
        'goods_receipt_id',
        'cost_type',
        'cost_name',
        'amount',
        'allocation_method',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
    ];

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PurchaseLandedCostAllocation::class, 'purchase_landed_cost_id');
    }
}
