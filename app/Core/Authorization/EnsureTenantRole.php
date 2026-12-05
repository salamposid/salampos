<?php

namespace App\Core\Authorization;

use App\Core\Api\ApiResponse;
use App\Core\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware pembatasan peran (RBAC) pada tenant aktif.
 */
class EnsureTenantRole
{
    public function handle(Request $request, Closure $next, string ...$allowedRoles): Response
    {
        $user = $request->user();
        if (!$user) {
            return ApiResponse::error(
                title: 'Otentikasi Diperlukan',
                message: 'Sesi login tidak valid.',
                statusCode: Response::HTTP_UNAUTHORIZED,
                errorCode: 'ERR_UNAUTHENTICATED'
            );
        }

        $baseRole = strtolower((string) ($user->role ?? ''));
        if ($baseRole === 'super_admin') {
            return $next($request);
        }

        $normalizedAllowed = array_map(static fn (string $r) => strtolower(trim($r)), $allowedRoles);
        if (empty($normalizedAllowed)) {
            return $next($request);
        }

        $tenantContext = app(TenantContext::class);
        $tenantId = $tenantContext->hasTenant()
            ? $tenantContext->id()
            : (int) ($user->resolveActiveTenantId() ?? 0);

        $branchId = $request->header('X-Branch-ID')
            ? (int) $request->header('X-Branch-ID')
            : ($tenantContext->branchId() ?? $user->resolveActiveBranchId());

        $effectiveRoles = [];
        if ($tenantId > 0) {
            $isTenantOwner = DB::table('tenants')
                ->where('id', $tenantId)
                ->where('owner_user_id', $user->id)
                ->exists();
            if ($isTenantOwner) {
                $effectiveRoles[] = 'owner';
            }

            $hasAnyTenantAssignment = DB::table('user_role_assignments')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $user->id)
                ->exists();

            if ($hasAnyTenantAssignment) {
                // AUTH-03: Filter assignment berdasarkan cabang aktif (branch_id = null berlaku di semua cabang)
                $assignedRoles = DB::table('user_role_assignments as ura')
                    ->join('roles as r', 'r.id', '=', 'ura.role_id')
                    ->where('ura.tenant_id', $tenantId)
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
            } else {
                $effectiveRoles[] = $baseRole;
            }

            // Platform Demo Environment: petakan access_level (view/operational/full) ke peran efektif pada tenant demo
            if ($user instanceof \App\Models\User) {
                $demoLevel = app(\App\Modules\Platform\Application\Services\PlatformDemoAccessService::class)
                    ->resolveDemoAccessLevel($user, $tenantId);

                if ($demoLevel === \App\Modules\Platform\Models\PlatformDemoAccess::LEVEL_FULL) {
                    $effectiveRoles = array_merge($effectiveRoles, ['owner', 'admin', 'supervisor', 'cashier']);
                } elseif ($demoLevel === \App\Modules\Platform\Models\PlatformDemoAccess::LEVEL_OPERATIONAL) {
                    // Operational hanya mendapat peran operasional (bukan owner/admin)
                    $effectiveRoles = array_merge($effectiveRoles, ['supervisor', 'cashier']);
                } elseif ($demoLevel === \App\Modules\Platform\Models\PlatformDemoAccess::LEVEL_VIEW) {
                    // Level view hanya untuk membaca (GET/HEAD); operasi tulis & GET berefek samping diblokir EnforceDemoAccessLevel
                    $effectiveRoles = array_merge($effectiveRoles, ['supervisor', 'cashier']);
                }
            }
        } else {
            $effectiveRoles[] = $baseRole;
        }

        $effectiveRoles = array_unique(array_filter($effectiveRoles));
        if (count(array_intersect($effectiveRoles, $normalizedAllowed)) === 0) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Peran akun Anda tidak memiliki izin untuk mengakses fitur ini.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_ROLE'
            );
        }

        return $next($request);
    }
}
