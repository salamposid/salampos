<?php

namespace App\Modules\Finance\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingPeriod extends Model
{
    use BelongsToTenant;

    protected $table = 'accounting_periods';

    protected $fillable = [
        'tenant_id',
        'period_name',
        'start_date',
        'end_date',
        'status', // open, closed, locked
        'closed_at',
        'closed_by_user_id',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'closed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $period): void {
            if (!$period->start_date || !$period->end_date || !$period->tenant_id) {
                return;
            }

            $startDate = $period->start_date instanceof \DateTimeInterface
                ? $period->start_date->format('Y-m-d')
                : (string) $period->start_date;
            $endDate = $period->end_date instanceof \DateTimeInterface
                ? $period->end_date->format('Y-m-d')
                : (string) $period->end_date;

            if ($endDate < $startDate) {
                throw new \RuntimeException(
                    "Tanggal akhir periode akuntansi ({$endDate}) tidak boleh lebih awal dari tanggal mulai ({$startDate})."
                );
            }

            $overlaps = static::withoutGlobalScopes()
                ->where('tenant_id', $period->tenant_id)
                ->when($period->exists, fn ($q) => $q->where('id', '!=', $period->id))
                ->where('start_date', '<=', $endDate)
                ->where('end_date', '>=', $startDate)
                ->exists();

            if ($overlaps) {
                throw new \RuntimeException(
                    "Rentang tanggal periode akuntansi ({$startDate} s.d. {$endDate}) bertumpuk dengan periode akuntansi lain yang sudah ada."
                );
            }
        });
    }

    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }
}
