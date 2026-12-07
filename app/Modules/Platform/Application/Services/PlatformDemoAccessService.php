<?php

namespace App\Modules\Platform\Application\Services;

use App\Models\User;
use App\Modules\Platform\Models\PlatformDemoAccess;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PlatformDemoAccessService
{
    public const PLATFORM_ROLES = ['super_admin', 'platform_support', 'platform_finance'];
    public const DEFAULT_DEMO_BUSINESS_CODE = 'SLM-DEMO-01';

    public function isPlatformUser(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return in_array(strtolower((string) $user->role), self::PLATFORM_ROLES, true);
    }

    public function isSuperAdmin(?User $user): bool
    {
        return $user !== null && strtolower((string) $user->role) === 'super_admin';
    }

    public function isDefaultDemoStore(int $tenantId): bool
    {
        if ($tenantId <= 0) {
            return false;
        }

        return DB::table('tenants')
            ->where('id', $tenantId)
            ->where('business_code', self::DEFAULT_DEMO_BUSINESS_CODE)
            ->where('status', 'active')
            ->exists();
    }

    public function isPlatformDemoTenant(int $tenantId): bool
    {
        if ($tenantId <= 0) {
            return false;
        }

        return DB::table('tenants')
            ->where('id', $tenantId)
            ->where('status', 'active')
            ->where(function ($q) {
                $q->where('is_platform_demo', true)
                    ->orWhere('business_code', self::DEFAULT_DEMO_BUSINESS_CODE);
            })
            ->exists();
    }

    /**
     * Resolve effective demo access level ('view' | 'operational' | 'full') for a user on a tenant.
     * Always returns null for non-demo (customer) tenants — even for super_admin.
     */
    public function resolveDemoAccessLevel(User $user, int $tenantId): ?string
    {
        if ($tenantId <= 0 || $user->status !== 'active') {
            return null;
        }

        if (!$this->isPlatformDemoTenant($tenantId)) {
            return null;
        }

        if ($this->isSuperAdmin($user)) {
            return PlatformDemoAccess::LEVEL_FULL;
        }

        if (!$this->isPlatformUser($user)) {
            return null;
        }

        $level = DB::table('platform_demo_access')
            ->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->value('access_level');

        if (!is_string($level) || !in_array($level, PlatformDemoAccess::LEVELS, true)) {
            if ($this->isDefaultDemoStore($tenantId) && strtolower((string) $user->role) === 'platform_support') {
                return PlatformDemoAccess::LEVEL_OPERATIONAL;
            }

            return null;
        }

        return $level;
    }

    public function canAccessDemoTenant(User $user, int $tenantId): bool
    {
        return $this->resolveDemoAccessLevel($user, $tenantId) !== null;
    }

    /**
     * Extract pinned demo tenant ID if the current Sanctum token is a platform demo token.
     */
    public function extractTokenDemoTenantId(User $user): ?int
    {
        $abilities = $user->currentAccessToken()?->abilities;
        if (!is_array($abilities) || !in_array('platform:demo', $abilities, true)) {
            return null;
        }

        foreach ($abilities as $ability) {
            if (is_string($ability) && str_starts_with($ability, 'tenant:')) {
                $id = (int) substr($ability, 7);
                return $id > 0 ? $id : null;
            }
        }

        return null;
    }

    public function listAccessibleDemoTenants(User $user): array
    {
        if (!$this->isPlatformUser($user) || $user->status !== 'active') {
            return [];
        }

        $expService = app(\App\Modules\SaaS\Application\Services\ExperienceConfigurationService::class);

        if ($this->isSuperAdmin($user)) {
            $tenants = DB::table('tenants')
                ->where(function ($q) {
                    $q->where('is_platform_demo', true)
                        ->orWhere('business_code', self::DEFAULT_DEMO_BUSINESS_CODE);
                })
                ->where('status', 'active')
                ->orderBy('id')
                ->get(['id', 'name', 'slug', 'business_code', 'status', 'is_platform_demo']);

            $plansByTenant = $this->resolveTenantPlanNames($tenants->pluck('id')->all());

            return $tenants->map(fn ($t) => [
                'id' => (int) $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
                'business_code' => $t->business_code,
                'status' => $t->status,
                'is_platform_demo' => (bool) $t->is_platform_demo,
                'experience_mode' => $expService->getTenantMode((int) $t->id),
                'subscription_plan' => $plansByTenant[(int) $t->id] ?? null,
                'access_level' => PlatformDemoAccess::LEVEL_FULL,
                'expires_at' => null,
            ])->values()->all();
        }

        $grantedTenants = DB::table('platform_demo_access as pda')
            ->join('tenants as t', 't.id', '=', 'pda.tenant_id')
            ->where('pda.user_id', $user->id)
            ->where(function ($q) {
                $q->where('t.is_platform_demo', true)
                    ->orWhere('t.business_code', self::DEFAULT_DEMO_BUSINESS_CODE);
            })
            ->where('t.status', 'active')
            ->where(function ($q) {
                $q->whereNull('pda.expires_at')
                    ->orWhere('pda.expires_at', '>', now());
            })
            ->orderBy('t.id')
            ->get([
                't.id',
                't.name',
                't.slug',
                't.business_code',
                't.status',
                't.is_platform_demo',
                'pda.access_level',
                'pda.expires_at',
            ]);

        $tenants = $grantedTenants->keyBy('id');

        if (strtolower((string) $user->role) === 'platform_support') {
            $defaultStore = DB::table('tenants')
                ->where('business_code', self::DEFAULT_DEMO_BUSINESS_CODE)
                ->where('status', 'active')
                ->first(['id', 'name', 'slug', 'business_code', 'status', 'is_platform_demo']);

            if ($defaultStore && !$tenants->has($defaultStore->id)) {
                $defaultStore->access_level = PlatformDemoAccess::LEVEL_OPERATIONAL;
                $defaultStore->expires_at = null;
                $tenants->put($defaultStore->id, $defaultStore);
            }
        }

        $tenants = $tenants->sortBy('id')->values();

        $plansByTenant = $this->resolveTenantPlanNames($tenants->pluck('id')->all());

        return $tenants->map(fn ($t) => [
            'id' => (int) $t->id,
            'name' => $t->name,
            'slug' => $t->slug,
            'business_code' => $t->business_code,
            'status' => $t->status,
            'is_platform_demo' => (bool) $t->is_platform_demo,
            'experience_mode' => $expService->getTenantMode((int) $t->id),
            'subscription_plan' => $plansByTenant[(int) $t->id] ?? null,
            'access_level' => $t->access_level,
            'expires_at' => $t->expires_at,
        ])->values()->all();
    }

    private function resolveTenantPlanNames(array $tenantIds): array
    {
        if (empty($tenantIds)) {
            return [];
        }

        return DB::table('tenant_subscriptions as ts')
            ->join('subscription_plans as sp', 'sp.id', '=', 'ts.subscription_plan_id')
            ->whereIn('ts.tenant_id', $tenantIds)
            ->whereIn('ts.status', ['active', 'trial'])
            ->orderByDesc('ts.id')
            ->get(['ts.tenant_id', 'sp.name'])
            ->unique('tenant_id')
            ->pluck('name', 'tenant_id')
            ->all();
    }

    public function listGrantsForTenant(User $actor, int $tenantId): array
    {
        if (!$this->isSuperAdmin($actor)) {
            throw new AccessDeniedHttpException('Hanya Super Admin Platform yang dapat melihat daftar akses demo.');
        }

        if (!$this->isPlatformDemoTenant($tenantId)) {
            throw ValidationException::withMessages([
                'tenant_id' => 'Tenant bukan merupakan Platform Demo Environment yang sah.',
            ]);
        }

        return DB::table('platform_demo_access as pda')
            ->join('users as u', 'u.id', '=', 'pda.user_id')
            ->leftJoin('users as g', 'g.id', '=', 'pda.granted_by')
            ->where('pda.tenant_id', $tenantId)
            ->orderByDesc('pda.id')
            ->get([
                'pda.id',
                'pda.user_id',
                'u.name as user_name',
                'u.email as user_email',
                'u.role as user_role',
                'pda.tenant_id',
                'pda.access_level',
                'pda.granted_by',
                'g.name as granted_by_name',
                'pda.expires_at',
                'pda.created_at',
                'pda.updated_at',
            ])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'user_id' => (int) $row->user_id,
                'user_name' => $row->user_name,
                'user_email' => $row->user_email,
                'user_role' => $row->user_role,
                'tenant_id' => (int) $row->tenant_id,
                'access_level' => $row->access_level,
                'granted_by' => $row->granted_by ? (int) $row->granted_by : null,
                'granted_by_name' => $row->granted_by_name,
                'expires_at' => $row->expires_at,
                'is_expired' => $row->expires_at !== null && Carbon::parse($row->expires_at)->isPast(),
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])
            ->values()
            ->all();
    }

    public function grantOrUpdateAccess(
        User $actor,
        int $targetUserId,
        int $tenantId,
        string $accessLevel,
        ?Carbon $expiresAt = null,
        ?Request $request = null
    ): PlatformDemoAccess {
        if (!$this->isSuperAdmin($actor)) {
            throw new AccessDeniedHttpException('Hanya Super Admin Platform yang dapat memberikan atau mengubah akses demo.');
        }

        if (!in_array($accessLevel, PlatformDemoAccess::LEVELS, true)) {
            throw ValidationException::withMessages([
                'access_level' => 'Tingkat akses harus berupa view, operational, atau full.',
            ]);
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        if (!$tenant) {
            throw new NotFoundHttpException('Tenant tidak ditemukan.');
        }

        if (!(bool) $tenant->is_platform_demo) {
            throw ValidationException::withMessages([
                'tenant_id' => 'Akses demo hanya dapat diberikan untuk tenant dengan identitas is_platform_demo = true.',
            ]);
        }

        $targetUser = User::find($targetUserId);
        if (!$targetUser || $targetUser->status !== 'active' || !$this->isPlatformUser($targetUser)) {
            throw ValidationException::withMessages([
                'user_id' => 'Pengguna target harus merupakan anggota tim platform yang aktif.',
            ]);
        }

        $existing = PlatformDemoAccess::where('user_id', $targetUserId)
            ->where('tenant_id', $tenantId)
            ->first();

        $oldLevel = $existing?->access_level;
        $oldExpires = $existing?->expires_at?->toIso8601String();

        $record = PlatformDemoAccess::updateOrCreate(
            ['user_id' => $targetUserId, 'tenant_id' => $tenantId],
            [
                'access_level' => $accessLevel,
                'granted_by' => $actor->id,
                'expires_at' => $expiresAt,
            ]
        );

        $action = $existing ? 'DEMO_ACCESS_UPDATED' : 'DEMO_ACCESS_GRANTED';
        $desc = $existing
            ? "Akses demo {$targetUser->name} pada \"{$tenant->name}\" diubah dari {$oldLevel} menjadi {$accessLevel}."
            : "Akses demo ({$accessLevel}) pada \"{$tenant->name}\" diberikan kepada {$targetUser->name}.";

        TenantAuditLogger::logPlatform(
            $request,
            $tenantId,
            $action,
            $desc,
            'important',
            'PlatformDemoAccess',
            $record->id,
            [
                'target_user_id' => $targetUserId,
                'target_user_email' => $targetUser->email,
                'tenant_id' => $tenantId,
                'access_level' => $accessLevel,
                'previous_access_level' => $oldLevel,
                'previous_expires_at' => $oldExpires,
                'expires_at' => $expiresAt?->toIso8601String(),
                'granted_by' => $actor->id,
            ]
        );

        return $record;
    }

    public function revokeAccess(
        User $actor,
        int $targetUserId,
        int $tenantId,
        ?Request $request = null
    ): void {
        if (!$this->isSuperAdmin($actor)) {
            throw new AccessDeniedHttpException('Hanya Super Admin Platform yang dapat mencabut akses demo.');
        }

        $existing = PlatformDemoAccess::where('user_id', $targetUserId)
            ->where('tenant_id', $tenantId)
            ->first();

        if (!$existing) {
            throw new NotFoundHttpException('Data akses demo tidak ditemukan.');
        }

        $oldLevel = $existing->access_level;
        $existingId = $existing->id;
        $existing->delete();

        // Cabut token demo aktif milik user untuk tenant ini secara langsung
        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $targetUserId)
            ->where('name', 'like', "platform_demo_{$targetUserId}_{$tenantId}%")
            ->delete();

        $targetUser = User::find($targetUserId);
        $tenantName = (string) (DB::table('tenants')->where('id', $tenantId)->value('name') ?? "Tenant #{$tenantId}");

        TenantAuditLogger::logPlatform(
            $request,
            $tenantId,
            'DEMO_ACCESS_REVOKED',
            "Akses demo ({$oldLevel}) milik " . ($targetUser?->name ?? "User #{$targetUserId}") . " pada \"{$tenantName}\" telah dicabut.",
            'important',
            'PlatformDemoAccess',
            $existingId,
            [
                'target_user_id' => $targetUserId,
                'tenant_id' => $tenantId,
                'revoked_access_level' => $oldLevel,
                'revoked_by' => $actor->id,
            ]
        );
    }

    public function enterDemoTenant(User $user, int $tenantId, ?Request $request = null): array
    {
        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        if (!$tenant) {
            throw new NotFoundHttpException('Tenant tidak ditemukan.');
        }

        $accessLevel = $this->resolveDemoAccessLevel($user, $tenantId);
        if ($accessLevel === null) {
            TenantAuditLogger::logPlatform(
                $request,
                $tenantId,
                'DEMO_ACCESS_DENIED',
                "Percobaan masuk ke tenant \"{$tenant->name}\" oleh {$user->name} ditolak.",
                'important',
                'Tenant',
                $tenantId,
                [
                    'user_id' => $user->id,
                    'user_role' => $user->role,
                    'is_platform_demo' => (bool) $tenant->is_platform_demo,
                ]
            );

            throw new AccessDeniedHttpException(
                (bool) $tenant->is_platform_demo
                    ? 'Anda tidak memiliki izin akses aktif ke tenant demo ini.'
                    : 'Tenant tujuan bukan Platform Demo Environment.'
            );
        }

        // Hapus token demo sebelumnya agar hanya satu konteks demo aktif per sesi
        $user->tokens()->where('name', 'like', "platform_demo_{$user->id}_%")->delete();

        $tokenName = "platform_demo_{$user->id}_{$tenantId}";
        $abilities = [
            'platform:demo',
            "tenant:{$tenantId}",
            "demo_level:{$accessLevel}",
        ];
        $tokenResult = $user->createToken($tokenName, $abilities);

        TenantAuditLogger::logPlatform(
            $request,
            $tenantId,
            'DEMO_ACCESS_STARTED',
            "{$user->name} memasuki tenant demo \"{$tenant->name}\" dengan level akses {$accessLevel}.",
            'normal',
            'Tenant',
            $tenantId,
            [
                'user_id' => $user->id,
                'user_role' => $user->role,
                'tenant_id' => $tenantId,
                'access_level' => $accessLevel,
            ]
        );

        return [
            'token' => $tokenResult->plainTextToken,
            'token_type' => 'Bearer',
            'mode' => 'platform_demo',
            'access_level' => $accessLevel,
            'tenant' => [
                'id' => (int) $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'business_code' => $tenant->business_code,
                'is_platform_demo' => true,
            ],
        ];
    }

    public function exitDemoTenant(User $user, ?int $explicitTenantId = null, ?Request $request = null): array
    {
        $tokenTenantId = $this->extractTokenDemoTenantId($user);

        if ($tokenTenantId !== null && $explicitTenantId !== null && $explicitTenantId !== $tokenTenantId) {
            TenantAuditLogger::logPlatform(
                $request,
                $tokenTenantId,
                'DEMO_ACCESS_DENIED',
                "Permintaan keluar demo oleh {$user->name} ditolak karena tenant_id ({$explicitTenantId}) tidak cocok dengan sesi demo aktif (#{$tokenTenantId}).",
                'important',
                'Tenant',
                $tokenTenantId,
                [
                    'user_id' => $user->id,
                    'active_demo_tenant_id' => $tokenTenantId,
                    'requested_tenant_id' => $explicitTenantId,
                ]
            );

            throw new AccessDeniedHttpException('Parameter tenant_id tidak cocok dengan konteks tenant demo yang sedang aktif.');
        }

        $tenantId = $tokenTenantId ?? $explicitTenantId;

        if ($tenantId) {
            $accessLevel = $this->resolveDemoAccessLevel($user, $tenantId);
            $tenantName = (string) (DB::table('tenants')->where('id', $tenantId)->value('name') ?? "Tenant #{$tenantId}");

            TenantAuditLogger::logPlatform(
                $request,
                $tenantId,
                'DEMO_ACCESS_ENDED',
                "{$user->name} keluar dari tenant demo \"{$tenantName}\" dan kembali ke Platform Console.",
                'normal',
                'Tenant',
                $tenantId,
                [
                    'user_id' => $user->id,
                    'user_role' => $user->role,
                    'tenant_id' => $tenantId,
                    'access_level' => $accessLevel,
                ]
            );
        }

        // Cabut token demo saat ini / semua token demo milik user
        $currentToken = $user->currentAccessToken();
        if ($currentToken && is_array($currentToken->abilities) && in_array('platform:demo', $currentToken->abilities, true)) {
            $currentToken->delete();
        } else {
            $user->tokens()->where('name', 'like', "platform_demo_{$user->id}_%")->delete();
        }

        return [
            'mode' => 'platform_console',
            'exited_tenant_id' => $tenantId,
        ];
    }
}
