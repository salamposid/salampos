<?php

namespace App\Modules\Finance\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JournalEntry extends Model
{
    use BelongsToTenant;

    protected $table = 'journal_entries';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'accounting_period_id',
        'entry_number',
        'entry_date',
        'entry_type', // auto, manual, closing, adjusting
        'source_type', // sale, purchase, expense, payment, payroll
        'source_id',
        'reference_number',
        'description',
        'total_debit',
        'total_credit',
        'status', // draft, posted, reversed
        'created_by_user_id',
    ];

    protected $casts = [
        'entry_date' => 'date',
        'total_debit' => 'decimal:4',
        'total_credit' => 'decimal:4',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class, 'journal_entry_id');
    }

    public function accountingPeriod(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class, 'accounting_period_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
