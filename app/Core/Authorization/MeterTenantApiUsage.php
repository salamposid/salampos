<?php

namespace App\Core\Authorization;

use App\Core\Api\ApiResponse;
use App\Modules\SaaS\Application\Services\CapacityMeteringService;
use App\Modules\SaaS\Application\Services\TenantEntitlementService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware fondasi metering CAP-API ber-overhead rendah untuk endpoint tenant.
 * Mengabaikan request internal platform/auth/health dan menegakkan kuota bila max_api_requests > 0.
 */
class MeterTenantApiUsage
{
    public function __construct(
        protected CapacityMeteringService $meteringService,
        protected TenantEntitlementService $entitlementService
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user || in_array($user->role, ['super_admin', 'platform_finance', 'platform_support'], true)) {
            return $next($request);
        }

        if ($request->is('api/*/auth/*', 'api/*/platform/*', 'up')) {
            return $next($request);
        }

        $tenantId = (int) ($request->attributes->get('tenant_id') ?? $user->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            return $next($request);
        }

        $maxApi = (float) $this->entitlementService->getQuota($tenantId, 'max_api_requests');
        if (!$this->meteringService->recordApiRequest($tenantId, $maxApi)) {
            return ApiResponse::error(
                title: 'Kuota API Bulanan Tercapai',
                message: 'Jumlah permintaan API bulanan toko Anda telah mencapai batas paket.',
                statusCode: Response::HTTP_TOO_MANY_REQUESTS,
                errorCode: 'ERR_QUOTA_API_EXCEEDED'
            );
        }

        return $next($request);
    }
}
