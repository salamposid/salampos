<?php

namespace App\Modules\Finance\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingPeriod extends Model
{
    use BelongsToTenant;

    protected $table = 'accounting_periods';

    protected $fillable = [
        'tenant_id',
        'period_name',
        'start_date',
        'end_date',
        'status', // open, closed, locked
        'closed_at',
        'closed_by_user_id',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'closed_at' => 'datetime',
    ];

    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }
}
