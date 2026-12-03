<?php

namespace App\Modules\Platform\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebhookDelivery extends Model
{
    use BelongsToTenant;

    protected $table = 'webhook_deliveries';

    protected $fillable = [
        'tenant_id',
        'outbound_webhook_id',
        'event_name',
        'idempotency_key',
        'payload',
        'response_status',
        'response_body',
        'attempt_count',
        'delivery_status', // pending, success, failed, retrying
        'next_retry_at',
        'last_error',
    ];

    protected $casts = [
        'payload' => 'array',
        'attempt_count' => 'integer',
        'response_status' => 'integer',
        'next_retry_at' => 'datetime',
    ];

    public function webhook(): BelongsTo
    {
        return $this->belongsTo(OutboundWebhook::class, 'outbound_webhook_id');
    }
}
