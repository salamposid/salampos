<?php

namespace App\Core\Authorization;

use App\Core\Tenancy\TenantContext;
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
}
