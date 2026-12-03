<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'role',
        'status',
        'last_login_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Resolusi dinamis Tenant ID aktif dari Token Abilities atau Hubungan Tenant
     */
    public function getTenantIdAttribute(): int
    {
        // Header X-Tenant-ID sudah divalidasi middleware ValidateTenantHeader (keanggotaan tenant aktif)
        if (request()->header('X-Tenant-ID')) {
            return (int) request()->header('X-Tenant-ID');
        }

        $abilities = $this->currentAccessToken()?->abilities;
        if (is_array($abilities)) {
            foreach ($abilities as $ability) {
                if (str_starts_with($ability, 'tenant:')) {
                    return (int) substr($ability, 7);
                }
            }
        }

        $tenantId = \Illuminate\Support\Facades\DB::table('tenant_users')
            ->where('user_id', $this->id)
            ->where('membership_status', 'active')
            ->value('tenant_id');

        return (int) ($tenantId ?? 1);
    }

    /**
     * Cache hasil pemeriksaan keanggotaan tenant dalam satu request
     *
     * @var array<int, bool>
     */
    protected array $tenantAccessCache = [];

    /**
     * Apakah user berhak beroperasi pada tenant tersebut (dipakai ValidateTenantHeader)
     */
    public function canAccessTenant(int $tenantId): bool
    {
        if ($tenantId <= 0) {
            return false;
        }

        if (strtolower((string) $this->role) === 'super_admin') {
            return true;
        }

        if (array_key_exists($tenantId, $this->tenantAccessCache)) {
            return $this->tenantAccessCache[$tenantId];
        }

        return $this->tenantAccessCache[$tenantId] = \Illuminate\Support\Facades\DB::table('tenant_users')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $this->id)
            ->where('membership_status', 'active')
            ->exists();
    }

    /**
     * Resolusi dinamis Branch ID aktif dari Token Abilities atau Hubungan Cabang
     */
    public function getBranchIdAttribute(): int
    {
        // Header X-Branch-ID sudah divalidasi middleware ValidateTenantHeader (milik tenant aktif)
        if (request()->header('X-Branch-ID')) {
            return (int) request()->header('X-Branch-ID');
        }

        $abilities = $this->currentAccessToken()?->abilities;
        if (is_array($abilities)) {
            foreach ($abilities as $ability) {
                if (str_starts_with($ability, 'branch:')) {
                    return (int) substr($ability, 7);
                }
            }
        }

        $branchId = \Illuminate\Support\Facades\DB::table('user_branch_access')
            ->where('user_id', $this->id)
            ->value('branch_id');

        return (int) ($branchId ?? 1);
    }
}
