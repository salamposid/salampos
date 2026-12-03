<?php

namespace App\Modules\Finance\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\CRM\Domain\Models\Customer;
use App\Modules\Sales\Domain\Models\Sale;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Receivable extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'receivables';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'customer_id',
        'receivable_number',
        'source_type', // sale, manual_entry
        'source_id',
        'sale_id',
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

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id')->withTrashed();
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }
}
