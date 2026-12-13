<?php

namespace App\Core\Authorization;

use App\Core\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PermissionService
{
    public function __construct(
        protected TenantContext $tenantContext
    ) {}

    /**
     * Resolve and build AccessContext for the active user in the active tenant (and active branch — AUTH-04).
     */
    public function resolveAccessContext(int $userId, ?int $tenantId = null, ?int $branchId = null): AccessContext
    {
        $tenantId = $tenantId ?? $this->tenantContext->id();
        $effectiveBranchId = $branchId ?? $this->tenantContext->branchId();

        // 1. Cek apakah user adalah owner tenant
        $tenant = DB::table('tenants')
            ->where('id', $tenantId)
            ->first();

        $isOwner = ($tenant && (int)$tenant->owner_user_id === $userId);

        // 2. Ambil cabang yang diizinkan dari user_branch_access
        $accessibleBranchIds = DB::table('user_branch_access')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->pluck('branch_id')
            ->map(fn($id) => (int)$id)
            ->all();

        // 3. Ambil role assignments yang berlaku pada cabang aktif (branch_id = null atau cocok dengan cabang aktif)
        $assignments = DB::table('user_role_assignments')
            ->join('roles', 'user_role_assignments.role_id', '=', 'roles.id')
            ->where('user_role_assignments.tenant_id', $tenantId)
            ->where('user_role_assignments.user_id', $userId)
            ->when($effectiveBranchId !== null && $effectiveBranchId > 0, function ($q) use ($effectiveBranchId) {
                $q->where(function ($sub) use ($effectiveBranchId) {
                    $sub->whereNull('user_role_assignments.branch_id')
                        ->orWhere('user_role_assignments.branch_id', $effectiveBranchId);
                });
            })
            ->select('roles.id as role_id', 'roles.name as role_name', 'user_role_assignments.branch_id')
            ->get();

        $roles = $assignments->pluck('role_name')->unique()->all();
        $roleIds = $assignments->pluck('role_id')->unique()->all();

        // 4. Ambil permissions dari role_permissions
        $permissions = [];
        if (!empty($roleIds)) {
            $permissions = DB::table('role_permissions')
                ->join('permissions', 'role_permissions.permission_id', '=', 'permissions.id')
                ->whereIn('role_permissions.role_id', $roleIds)
                ->pluck('permissions.name')
                ->unique()
                ->all();
        }

        return new AccessContext(
            userId: $userId,
            tenantId: $tenantId,
            permissions: $permissions,
            roles: $roles,
            accessibleBranchIds: $accessibleBranchIds,
            isOwner: $isOwner
        );
    }

    /**
     * Periksa apakah pengguna saat ini berhak mengeksekusi permission
     */
    public function can(string $permission, ?int $branchId = null): bool
    {
        $user = $this->tenantContext->user();
        if (!$user) {
            return false;
        }

        $access = $this->resolveAccessContext((int)$user->id, null, $branchId);

        if (!$access->hasPermission($permission)) {
            return false;
        }

        if ($branchId !== null && !$access->canAccessBranch($branchId)) {
            return false;
        }

        return true;
    }

    /**
     * Resolve daftar peran efektif pengguna untuk tenant & cabang aktif pada request.
     * Menyatukan logika owner tenant, user_role_assignments per-tenant/cabang, serta akses demo.
     */
    public static function resolveEffectiveRolesForRequest(Request $request, ?int $tenantId = null): array
    {
        $user = $request->user();
        if (!$user) {
            return [];
        }

        $baseRole = strtolower((string) ($user->role ?? ''));
        if ($baseRole === 'super_admin') {
            return ['super_admin'];
        }

        $tenantContext = app(TenantContext::class);
        $resolvedTenantId = $tenantId
            ?? ($tenantContext->hasTenant() ? $tenantContext->id() : (int) ($user->resolveActiveTenantId() ?? 0));

        if ($resolvedTenantId <= 0) {
            return $baseRole !== '' ? [$baseRole] : [];
        }

        $branchId = $request->header('X-Branch-ID')
            ? (int) $request->header('X-Branch-ID')
            : ($tenantContext->branchId() ?? (method_exists($user, 'resolveActiveBranchId') ? $user->resolveActiveBranchId() : null));

        $effectiveRoles = [];

        $isTenantOwner = DB::table('tenants')
            ->where('id', $resolvedTenantId)
            ->where('owner_user_id', $user->id)
            ->exists();
        if ($isTenantOwner) {
            $effectiveRoles[] = 'owner';
        }

        $hasAnyTenantAssignment = DB::table('user_role_assignments')
            ->where('tenant_id', $resolvedTenantId)
            ->where('user_id', $user->id)
            ->exists();

        if ($hasAnyTenantAssignment) {
            $assignedRoles = DB::table('user_role_assignments as ura')
                ->join('roles as r', 'r.id', '=', 'ura.role_id')
                ->where('ura.tenant_id', $resolvedTenantId)
                ->where('ura.user_id', $user->id)
                ->when($branchId && $branchId > 0, function ($q) use ($branchId) {
                    $q->where(function ($sub) use ($branchId) {
                        $sub->whereNull('ura.branch_id')
                            ->orWhere('ura.branch_id', $branchId);
                    });
                })
                ->pluck('r.name')
                ->map(static fn ($name) => strtolower((string) $name))
                ->all();

            $effectiveRoles = array_merge($effectiveRoles, $assignedRoles);
        } elseif ($baseRole !== '') {
            $effectiveRoles[] = $baseRole;
        }

        if ($user instanceof \App\Models\User) {
            $demoLevel = app(\App\Modules\Platform\Application\Services\PlatformDemoAccessService::class)
                ->resolveDemoAccessLevel($user, $resolvedTenantId);

            if ($demoLevel === \App\Modules\Platform\Models\PlatformDemoAccess::LEVEL_FULL) {
                $effectiveRoles = array_merge($effectiveRoles, ['owner', 'admin', 'supervisor', 'cashier']);
            } elseif (in_array($demoLevel, [
                \App\Modules\Platform\Models\PlatformDemoAccess::LEVEL_OPERATIONAL,
                \App\Modules\Platform\Models\PlatformDemoAccess::LEVEL_VIEW,
            ], true)) {
                $effectiveRoles = array_merge($effectiveRoles, ['supervisor', 'cashier']);
            }
        }

        return array_values(array_unique(array_filter($effectiveRoles)));
    }

    /**
     * Periksa apakah pengguna memiliki salah satu peran efektif pada tenant & cabang aktif.
     */
    public static function hasAnyRoleForRequest(Request $request, array $allowedRoles, ?int $tenantId = null): bool
    {
        $effectiveRoles = self::resolveEffectiveRolesForRequest($request, $tenantId);
        if (in_array('super_admin', $effectiveRoles, true)) {
            return true;
        }

        $allowed = array_map(static fn ($r) => strtolower((string) $r), $allowedRoles);
        return count(array_intersect($allowed, $effectiveRoles)) > 0;
    }
}
