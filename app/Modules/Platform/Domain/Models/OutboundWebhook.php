<?php

namespace App\Modules\Platform\Domain\Models;

use App\Core\Casts\SafeEncryptedString;
use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OutboundWebhook extends Model
{
    use BelongsToTenant;

    protected $table = 'outbound_webhooks';

    protected $fillable = [
        'tenant_id',
        'name',
        'target_url',
        'secret_key',
        'subscribed_events',
        'is_active',
        'retry_limit',
        'timeout_seconds',
        'headers',
    ];

    protected $hidden = [
        'secret_key',
    ];

    protected $casts = [
        'secret_key' => SafeEncryptedString::class,
        'subscribed_events' => 'array',
        'headers' => 'array',
        'is_active' => 'boolean',
        'retry_limit' => 'integer',
        'timeout_seconds' => 'integer',
    ];

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'outbound_webhook_id');
    }
}
