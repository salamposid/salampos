<?php

namespace App\Modules\Tax\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class DiscountApprovalRule extends Model
{
    use BelongsToTenant;

    protected $table = 'discount_approval_rules';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'approver_role_id',
        'threshold_type',
        'threshold_value',
        'is_active',
    ];

    protected $casts = [
        'threshold_value' => 'decimal:4',
        'is_active' => 'boolean',
    ];
}
