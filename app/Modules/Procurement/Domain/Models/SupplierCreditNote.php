<?php

namespace App\Modules\Procurement\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierCreditNote extends Model
{
    use BelongsToTenant;

    protected $table = 'supplier_credit_notes';

    protected $fillable = [
        'tenant_id',
        'supplier_id',
        'purchase_return_id',
        'credit_note_number',
        'credit_note_date',
        'amount',
        'remaining_amount',
        'reason',
        'status', // active, partially_applied, fully_applied, cancelled
    ];

    protected $casts = [
        'credit_note_date' => 'date',
        'amount' => 'decimal:4',
        'remaining_amount' => 'decimal:4',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class, 'purchase_return_id');
    }
}
