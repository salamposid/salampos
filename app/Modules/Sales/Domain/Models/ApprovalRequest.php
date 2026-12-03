<?php

namespace App\Modules\Sales\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprovalRequest extends Model
{
    use BelongsToTenant;

    protected $table = 'approval_requests';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'request_number',
        'source_type',
        'source_id',
        'action_requested',
        'threshold_amount',
        'reason',
        'status',
        'requested_by',
        'responded_by',
        'responded_at',
    ];

    protected $casts = [
        'threshold_amount' => 'decimal:4',
        'responded_at' => 'datetime',
    ];

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }
}
