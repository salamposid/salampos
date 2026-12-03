<?php

namespace App\Core\Tenancy;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnforceBranchScope
{
    public function __construct(
        protected TenantContext $context
    ) {}

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $branchId = $request->header('X-Branch-ID');

        if ($branchId) {
            $tenantId = $this->context->id();
            $branch = DB::table('branches')
                ->where('id', (int) $branchId)
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->first();

            if (!$branch) {
                return response()->json([
                    'type' => 'https://salampos.id/errors/invalid-branch',
                    'title' => 'Invalid Branch Scope',
                    'status' => Response::HTTP_FORBIDDEN,
                    'detail' => 'Cabang yang diminta tidak valid atau tidak aktif pada tenant ini.',
                    'instance' => $request->path(),
                ], Response::HTTP_FORBIDDEN);
            }

            $this->context->setBranch($branch);
        }

        return $next($request);
    }
}
