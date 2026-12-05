<?php

namespace App\Core\Tenancy;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IdentifyTenant
{
    public function __construct(
        protected TenantResolver $resolver,
        protected TenantContext $context
    ) {}

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $this->resolver->resolve($request);

        if (!$tenant) {
            return response()->json([
                'type' => 'https://salampos.id/errors/tenant-unresolved',
                'title' => 'Tenant Not Identified',
                'status' => Response::HTTP_BAD_REQUEST,
                'detail' => 'Request wajib menyertakan identitas tenant yang valid melalui parameter route {tenant}, Header X-Tenant-ID, atau subdomain aktif.',
                'instance' => $request->path(),
            ], Response::HTTP_BAD_REQUEST);
        }

        // Jika user sudah terautentikasi, periksa keanggotaan aktif / akses demo tenant
        $user = $request->user();
        if ($user) {
            $demoService = app(\App\Modules\Platform\Application\Services\PlatformDemoAccessService::class);
            $pinnedDemoTenantId = $user instanceof \App\Models\User
                ? $demoService->extractTokenDemoTenantId($user)
                : null;

            $isPinnedMismatch = $pinnedDemoTenantId !== null && (int) $tenant->id !== $pinnedDemoTenantId;
            $isMember = !$isPinnedMismatch && (
                method_exists($user, 'canAccessTenant')
                    ? $user->canAccessTenant((int) $tenant->id)
                    : (strtolower((string) ($user->role ?? '')) === 'super_admin')
            );

            if (!$isMember) {
                return response()->json([
                    'type' => 'https://salampos.id/errors/forbidden-tenant-access',
                    'title' => 'Forbidden Tenant Access',
                    'status' => Response::HTTP_FORBIDDEN,
                    'detail' => 'Akun Anda tidak memiliki keanggotaan aktif pada tenant ini.',
                    'instance' => $request->path(),
                ], Response::HTTP_FORBIDDEN);
            }

            $this->context->setUser($user);

            // Set active branch ke TenantContext bila tersedia
            $branchId = (int) ($request->header('X-Branch-ID') ?? (method_exists($user, 'resolveActiveBranchId') ? ($user->resolveActiveBranchId() ?? 0) : 0));
            if ($branchId > 0) {
                $branch = \Illuminate\Support\Facades\DB::table('branches')
                    ->where('id', $branchId)
                    ->where('tenant_id', $tenant->id)
                    ->first();
                if ($branch) {
                    $this->context->setBranch($branch);
                }
            }
        }

        return $next($request);
    }
}
