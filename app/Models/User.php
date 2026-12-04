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
     * Resolusi dinamis Tenant ID aktif dari Header, Token Abilities, atau Keanggotaan Tenant (tanpa fallback ke 1)
     */
    public function resolveActiveTenantId(): ?int
    {
        // Header X-Tenant-ID sudah divalidasi middleware ValidateTenantHeader (keanggotaan tenant aktif)
        if (request()->header('X-Tenant-ID')) {
            $headerTenantId = (int) request()->header('X-Tenant-ID');
            return $headerTenantId > 0 ? $headerTenantId : null;
        }

        $abilities = $this->currentAccessToken()?->abilities;
        if (is_array($abilities)) {
            foreach ($abilities as $ability) {
                if (str_starts_with($ability, 'tenant:')) {
                    $tokenTenantId = (int) substr($ability, 7);
                    return $tokenTenantId > 0 ? $tokenTenantId : null;
                }
            }
        }

        $tenantId = \Illuminate\Support\Facades\DB::table('tenant_users')
            ->where('user_id', $this->id)
            ->where('membership_status', 'active')
            ->value('tenant_id');

        return $tenantId ? (int) $tenantId : null;
    }

    /**
     * Accessor Tenant ID aktif (tanpa fallback ke tenant 1)
     */
    public function getTenantIdAttribute(): ?int
    {
        return $this->resolveActiveTenantId();
    }

    /**
     * Cache hasil pemeriksaan keanggotaan tenant dalam satu request
     *
     * @var array<int, bool>
     */
    protected array $tenantAccessCache = [];

    /**
     * Cache hasil pemeriksaan akses cabang dalam satu request
     *
     * @var array<string, bool>
     */
    protected array $branchAccessCache = [];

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
     * Apakah user berhak mengakses cabang tertentu pada tenant aktif.
     * - Branch harus aktif dan (bila $expectedTenantId diberikan) milik tenant tersebut.
     * - super_admin dan owner tenant berhak mengakses seluruh cabang aktif milik tenant.
     * - Pengguna lain hanya berhak mengakses cabang yang terdaftar di user_branch_access
     *   (kecuali user_branch_access kosong untuk user pada tenant tersebut = akses "Semua Cabang").
     */
    public function canAccessBranch(int $branchId, ?int $expectedTenantId = null): bool
    {
        if ($branchId <= 0) {
            return false;
        }

        $cacheKey = $branchId . ':' . ($expectedTenantId ?? 0);
        if (array_key_exists($cacheKey, $this->branchAccessCache)) {
            return $this->branchAccessCache[$cacheKey];
        }

        $branch = \Illuminate\Support\Facades\DB::table('branches')
            ->where('id', $branchId)
            ->where('status', 'active')
            ->first(['id', 'tenant_id']);

        if (!$branch) {
            return $this->branchAccessCache[$cacheKey] = false;
        }

        $branchTenantId = (int) $branch->tenant_id;
        if ($expectedTenantId !== null && $expectedTenantId > 0 && $branchTenantId !== $expectedTenantId) {
            return $this->branchAccessCache[$cacheKey] = false;
        }

        $role = strtolower((string) $this->role);
        if ($role === 'super_admin') {
            return $this->branchAccessCache[$cacheKey] = true;
        }

        if (!$this->canAccessTenant($branchTenantId)) {
            return $this->branchAccessCache[$cacheKey] = false;
        }

        $isOwner = $role === 'owner'
            || \Illuminate\Support\Facades\DB::table('tenants')
                ->where('id', $branchTenantId)
                ->where('owner_user_id', $this->id)
                ->exists();

        if ($isOwner) {
            return $this->branchAccessCache[$cacheKey] = true;
        }

        $hasRestrictions = \Illuminate\Support\Facades\DB::table('user_branch_access')
            ->where('tenant_id', $branchTenantId)
            ->where('user_id', $this->id)
            ->exists();

        if (!$hasRestrictions) {
            return $this->branchAccessCache[$cacheKey] = true;
        }

        return $this->branchAccessCache[$cacheKey] = \Illuminate\Support\Facades\DB::table('user_branch_access')
            ->where('tenant_id', $branchTenantId)
            ->where('user_id', $this->id)
            ->where('branch_id', $branchId)
            ->exists();
    }

    /**
     * Daftar ID cabang aktif yang boleh diakses user pada tenant tertentu.
     * - Mengembalikan null jika akses tidak dibatasi (super_admin, owner, atau tanpa entri user_branch_access).
     * - Mengembalikan int[] jika user dibatasi pada cabang tertentu melalui user_branch_access.
     * - Mengembalikan [] jika user tidak memiliki akses ke tenant.
     *
     * @return array<int, int>|null
     */
    public function accessibleBranchIds(int $tenantId): ?array
    {
        if ($tenantId <= 0) {
            return [];
        }

        $role = strtolower((string) $this->role);
        if ($role === 'super_admin') {
            return null;
        }

        if (!$this->canAccessTenant($tenantId)) {
            return [];
        }

        $isOwner = $role === 'owner'
            || \Illuminate\Support\Facades\DB::table('tenants')
                ->where('id', $tenantId)
                ->where('owner_user_id', $this->id)
                ->exists();

        if ($isOwner) {
            return null;
        }

        $hasRestrictions = \Illuminate\Support\Facades\DB::table('user_branch_access')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $this->id)
            ->exists();

        if (!$hasRestrictions) {
            return null;
        }

        $ids = \Illuminate\Support\Facades\DB::table('user_branch_access as uba')
            ->join('branches as b', 'b.id', '=', 'uba.branch_id')
            ->where('uba.tenant_id', $tenantId)
            ->where('uba.user_id', $this->id)
            ->where('b.tenant_id', $tenantId)
            ->where('b.status', 'active')
            ->pluck('uba.branch_id')
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return $ids;
    }

    /**
     * Resolusi dinamis Branch ID aktif dari Header, Token Abilities, atau Akses Cabang Tenant (tanpa fallback ke 1)
     */
    public function resolveActiveBranchId(): ?int
    {
        // Header X-Branch-ID sudah divalidasi middleware ValidateTenantHeader (milik tenant aktif)
        if (request()->header('X-Branch-ID')) {
            $headerBranchId = (int) request()->header('X-Branch-ID');
            return $headerBranchId > 0 ? $headerBranchId : null;
        }

        $abilities = $this->currentAccessToken()?->abilities;
        if (is_array($abilities)) {
            foreach ($abilities as $ability) {
                if (str_starts_with($ability, 'branch:')) {
                    $tokenBranchId = (int) substr($ability, 7);
                    return $tokenBranchId > 0 ? $tokenBranchId : null;
                }
            }
        }

        $activeTenantId = $this->resolveActiveTenantId();
        $branchQuery = \Illuminate\Support\Facades\DB::table('user_branch_access')
            ->where('user_id', $this->id);

        if ($activeTenantId) {
            $branchQuery->where('tenant_id', $activeTenantId);
        }

        $branchId = $branchQuery->value('branch_id');
        if ($branchId) {
            return (int) $branchId;
        }

        if ($activeTenantId) {
            $mainBranchId = \Illuminate\Support\Facades\DB::table('branches')
                ->where('tenant_id', $activeTenantId)
                ->where('status', 'active')
                ->orderByDesc('is_main_branch')
                ->orderBy('id')
                ->value('id');

            return $mainBranchId ? (int) $mainBranchId : null;
        }

        return null;
    }

    /**
     * Accessor Branch ID aktif (tanpa fallback ke branch 1)
     */
    public function getBranchIdAttribute(): ?int
    {
        return $this->resolveActiveBranchId();
    }
}
