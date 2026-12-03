<?php

namespace App\Modules\Finance\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class FinancialAccount extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'financial_accounts';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'account_code',
        'account_name',
        'account_type', // cash, bank, ewallet, clearing
        'bank_name',
        'account_number',
        'currency_code',
        'current_balance',
        'is_active',
    ];

    protected $casts = [
        'current_balance' => 'decimal:4',
        'is_active' => 'boolean',
    ];

    public function transactions(): HasMany
    {
        return $this->hasMany(FinancialTransaction::class, 'financial_account_id');
    }
}
