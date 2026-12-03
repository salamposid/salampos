<?php

namespace App\Modules\Inventory\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryTransaction extends Model
{
    use BelongsToTenant;

    protected $table = 'inventory_transactions';

    protected $fillable = [
        'tenant_id',
        'warehouse_id',
        'transaction_number',
        'transaction_type',
        'reference_type',
        'reference_id',
        'transaction_date',
        'notes',
        'created_by_user_id',
    ];

    protected $casts = [
        'transaction_date' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(InventoryTransactionItem::class, 'inventory_transaction_id');
    }
}
