<?php

namespace App\Modules\Procurement\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierCreditNoteRedemption extends Model
{
    use BelongsToTenant;

    protected $table = 'supplier_credit_note_redemptions';

    protected $fillable = [
        'tenant_id',
        'supplier_credit_note_id',
        'payable_id',
        'supplier_invoice_id',
        'payable_adjustment_id',
        'idempotency_key',
        'amount',
        'redeemed_by_user_id',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
    ];

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(SupplierCreditNote::class, 'supplier_credit_note_id');
    }
}
