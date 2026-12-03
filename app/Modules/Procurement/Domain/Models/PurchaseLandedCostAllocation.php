<?php

namespace App\Modules\Procurement\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseLandedCostAllocation extends Model
{
    use BelongsToTenant;

    protected $table = 'purchase_landed_cost_allocations';

    protected $fillable = [
        'tenant_id',
        'purchase_landed_cost_id',
        'goods_receipt_item_id',
        'allocated_amount',
    ];

    protected $casts = [
        'allocated_amount' => 'decimal:4',
    ];

    public function landedCost(): BelongsTo
    {
        return $this->belongsTo(PurchaseLandedCost::class, 'purchase_landed_cost_id');
    }

    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class, 'goods_receipt_item_id');
    }
}
