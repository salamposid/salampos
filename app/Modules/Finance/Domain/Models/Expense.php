<?php

namespace App\Modules\Finance\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Expense extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'expenses';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'financial_account_id',
        'expense_number',
        'expense_date',
        'total_amount',
        'payee_name',
        'status',
        'notes',
        'created_by_user_id',
        'approved_by_user_id',
    ];

    protected $casts = [
        'expense_date' => 'date',
        'total_amount' => 'decimal:4',
    ];

    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ExpenseItem::class, 'expense_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
