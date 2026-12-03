<?php

namespace App\Modules\Reporting\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReportSchedule extends Model
{
    use BelongsToTenant;

    protected $table = 'report_schedules';

    protected $fillable = [
        'tenant_id',
        'report_definition_id',
        'name',
        'frequency',
        'cron_expression',
        'format',
        'parameters',
        'is_active',
        'next_run_at',
        'last_run_at',
    ];

    protected $casts = [
        'parameters' => 'array',
        'is_active' => 'boolean',
        'next_run_at' => 'datetime',
        'last_run_at' => 'datetime',
    ];

    public function definition(): BelongsTo
    {
        return $this->belongsTo(ReportDefinition::class, 'report_definition_id');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(ReportSubscription::class, 'report_schedule_id');
    }
}
