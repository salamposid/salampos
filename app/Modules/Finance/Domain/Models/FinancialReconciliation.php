<?php

namespace App\Modules\Finance\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancialReconciliation extends Model
{
    use BelongsToTenant;

    protected $table = 'financial_reconciliations';

    protected $fillable = [
        'tenant_id',
        'financial_account_id',
        'reconciliation_number',
        'statement_date',
        'statement_balance',
        'book_balance',
        'difference',
        'status',
        'notes',
        'reconciled_by_user_id',
    ];

    protected $casts = [
        'statement_date' => 'date',
        'statement_balance' => 'decimal:4',
        'book_balance' => 'decimal:4',
        'difference' => 'decimal:4',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by_user_id');
    }
}
