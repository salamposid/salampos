<?php

namespace App\Modules\CRM\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerMergeLog extends Model
{
    use BelongsToTenant;

    protected $table = 'customer_merge_logs';

    protected $fillable = [
        'tenant_id',
        'source_customer_id',
        'target_customer_id',
        'reason',
        'details',
        'merged_by',
        'merged_at',
    ];

    protected $casts = [
        'details' => 'array',
        'merged_at' => 'datetime',
    ];

    public function sourceCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'source_customer_id')->withTrashed();
    }

    public function targetCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'target_customer_id')->withTrashed();
    }

    public function mergedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'merged_by');
    }
}
