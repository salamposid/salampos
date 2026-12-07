<?php

namespace App\Modules\Omnichannel\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesOrderPaymentProof extends Model
{
    use BelongsToTenant;

    protected $table = 'sales_order_payment_proofs';

    protected $fillable = [
        'tenant_id',
        'sales_order_id',
        'payment_method',
        'sender_name',
        'sender_bank',
        'transfer_amount',
        'file_path',
        'file_disk',
        'original_filename',
        'mime_type',
        'file_size_bytes',
        'verification_status',
        'verified_by_user_id',
        'verified_at',
        'rejection_reason',
        'notes',
    ];

    protected $casts = [
        'transfer_amount' => 'decimal:4',
        'file_size_bytes' => 'integer',
        'verified_at' => 'datetime',
    ];

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function verifiedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_user_id');
    }
}
