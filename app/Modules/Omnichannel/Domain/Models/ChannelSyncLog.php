<?php

namespace App\Modules\Omnichannel\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelSyncLog extends Model
{
    use BelongsToTenant;

    protected $table = 'channel_sync_logs';

    protected $fillable = [
        'tenant_id',
        'sales_channel_account_id',
        'sync_type',
        'status',
        'records_synced',
        'records_failed',
        'error_details',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'records_synced' => 'integer',
        'records_failed' => 'integer',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(SalesChannelAccount::class, 'sales_channel_account_id');
    }
}
