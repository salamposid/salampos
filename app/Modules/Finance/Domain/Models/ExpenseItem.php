<?php

namespace App\Modules\Finance\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpenseItem extends Model
{
    use BelongsToTenant;

    protected $table = 'expense_items';

    protected $fillable = [
        'tenant_id',
        'expense_id',
        'expense_category_id',
        'description',
        'amount',
        'tax_amount',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'tax_amount' => 'decimal:4',
    ];

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class, 'expense_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }
}
