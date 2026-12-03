<?php

namespace App\Modules\Finance\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use App\Modules\Sales\Domain\Models\Payment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancialTransaction extends Model
{
    use BelongsToTenant;

    protected $table = 'financial_transactions';

    protected $fillable = [
        'tenant_id',
        'financial_account_id',
        'transaction_number',
        'transaction_date',
        'direction', // in, out
        'amount',
        'balance_after',
        'source_type', // payment, expense, other_income, transfer, advance
        'source_id',
        'payment_id',
        'idempotency_key',
        'notes',
        'created_by_user_id',
    ];

    protected $casts = [
        'transaction_date' => 'datetime',
        'amount' => 'decimal:4',
        'balance_after' => 'decimal:4',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
