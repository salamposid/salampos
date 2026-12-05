<?php

namespace App\Modules\Platform\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformDemoAccess extends Model
{
    public const LEVEL_VIEW = 'view';
    public const LEVEL_OPERATIONAL = 'operational';
    public const LEVEL_FULL = 'full';

    public const LEVELS = [
        self::LEVEL_VIEW,
        self::LEVEL_OPERATIONAL,
        self::LEVEL_FULL,
    ];

    protected $table = 'platform_demo_access';

    protected $fillable = [
        'user_id',
        'tenant_id',
        'access_level',
        'granted_by',
        'expires_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'tenant_id' => 'integer',
        'granted_by' => 'integer',
        'expires_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function grantedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
