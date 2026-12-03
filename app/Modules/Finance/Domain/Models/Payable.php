<?php

namespace App\Modules\Finance\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Procurement\Domain\Models\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Payable extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'payables';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'supplier_id',
        'supplier_invoice_id',
        'payable_number',
        'source_type', // supplier_invoice, manual_entry
        'source_id',
        'issue_date',
        'due_date',
        'original_amount',
        'paid_amount',
        'remaining_amount',
        'status', // unpaid, partially_paid, paid, written_off
        'notes',
    ];

    protected $casts = [
        'issue_date' => 'date',
        'due_date' => 'date',
        'original_amount' => 'decimal:4',
        'paid_amount' => 'decimal:4',
        'remaining_amount' => 'decimal:4',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }
}
