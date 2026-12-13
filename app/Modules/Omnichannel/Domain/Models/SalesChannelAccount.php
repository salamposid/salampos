<?php

namespace App\Modules\Omnichannel\Domain\Models;

use App\Core\Casts\SafeEncryptedString;
use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesChannelAccount extends Model
{
    use BelongsToTenant;

    protected $table = 'sales_channel_accounts';

    protected $fillable = [
        'tenant_id',
        'sales_channel_id',
        'account_name',
        'external_shop_id',
        'auth_token',
        'refresh_token',
        'token_expires_at',
        'sync_inventory',
        'sync_orders',
        'sync_catalog',
        'is_active',
    ];

    protected $hidden = [
        'auth_token',
        'refresh_token',
    ];

    protected $casts = [
        'auth_token' => SafeEncryptedString::class,
        'refresh_token' => SafeEncryptedString::class,
        'sync_inventory' => 'boolean',
        'sync_orders' => 'boolean',
        'sync_catalog' => 'boolean',
        'is_active' => 'boolean',
        'token_expires_at' => 'datetime',
    ];

    public function channel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class, 'sales_channel_id');
    }

    public function syncLogs(): HasMany
    {
        return $this->hasMany(ChannelSyncLog::class, 'sales_channel_account_id');
    }
}
