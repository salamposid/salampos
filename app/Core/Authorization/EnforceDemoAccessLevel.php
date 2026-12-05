<?php

namespace App\Core\Authorization;

use App\Core\Api\ApiResponse;
use App\Models\User;
use App\Modules\Platform\Application\Services\PlatformDemoAccessService;
use App\Modules\Platform\Models\PlatformDemoAccess;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menegakkan level akses Platform Demo Environment (view / operational / full)
 * serta mencegah manipulasi tenant_id oleh sesi demo yang sedang aktif.
 */
class EnforceDemoAccessLevel
{
    public function __construct(
        protected PlatformDemoAccessService $demoAccessService
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? auth('sanctum')->user();
        if (!$user instanceof User) {
            return $next($request);
        }

        // Endpoint manajemen keluar/masuk demo & auth dasar tidak diblokir di sini
        if (
            $request->is('api/*/platform/demo-tenants')
            || $request->is('api/*/platform/demo-tenants/*/enter')
            || $request->is('api/*/platform/demo-tenants/exit')
            || $request->is('api/*/auth/logout')
            || $request->is('api/*/auth/me')
        ) {
            return $next($request);
        }

        $pinnedDemoTenantId = $this->demoAccessService->extractTokenDemoTenantId($user);
        $headerTenantId = (int) ($request->header('X-Tenant-ID') ?? 0);
        $routeTenant = $request->route('tenant');
        $routeTenantId = is_numeric($routeTenant) ? (int) $routeTenant : 0;

        $resolvedTenantId = $headerTenantId > 0
            ? $headerTenantId
            : ($routeTenantId > 0 ? $routeTenantId : ($pinnedDemoTenantId ?? 0));

        // Cegah manipulasi parameter/body tenant_id saat berada di dalam konteks demo atau tenant aktif
        if (!$request->is('api/*/platform/*') && $request->has('tenant_id')) {
            $bodyTenantId = (int) $request->input('tenant_id');
            if ($bodyTenantId > 0 && $resolvedTenantId > 0 && $bodyTenantId !== $resolvedTenantId) {
                if ($this->demoAccessService->isPlatformUser($user)) {
                    TenantAuditLogger::logPlatform(
                        $request,
                        $bodyTenantId,
                        'DEMO_ACCESS_DENIED',
                        "Manipulasi tenant_id ({$bodyTenantId}) oleh {$user->name} ditolak.",
                        'important',
                        'Tenant',
                        $bodyTenantId,
                        ['expected_tenant_id' => $resolvedTenantId, 'requested_tenant_id' => $bodyTenantId]
                    );
                }

                return ApiResponse::error(
                    title: 'Akses Tenant Ditolak',
                    message: 'Parameter tenant_id tidak sesuai dengan konteks tenant aktif Anda.',
                    statusCode: Response::HTTP_FORBIDDEN,
                    errorCode: 'ERR_TENANT_CONTEXT_MISMATCH'
                );
            }
        }

        if ($resolvedTenantId <= 0) {
            return $next($request);
        }

        // Jika token adalah token demo, pastikan masih berlaku dan tidak diarahkan ke tenant lain
        if ($pinnedDemoTenantId !== null) {
            if ($resolvedTenantId !== $pinnedDemoTenantId) {
                return ApiResponse::error(
                    title: 'Akses Tenant Ditolak',
                    message: 'Sesi demo Anda hanya berlaku untuk tenant demo yang sedang aktif.',
                    statusCode: Response::HTTP_FORBIDDEN,
                    errorCode: 'ERR_DEMO_TENANT_MISMATCH'
                );
            }

            if (!$this->demoAccessService->canAccessDemoTenant($user, $pinnedDemoTenantId)) {
                TenantAuditLogger::logPlatform(
                    $request,
                    $pinnedDemoTenantId,
                    'DEMO_ACCESS_DENIED',
                    "Sesi demo {$user->name} pada tenant #{$pinnedDemoTenantId} sudah kedaluwarsa atau dicabut.",
                    'important',
                    'Tenant',
                    $pinnedDemoTenantId
                );

                return ApiResponse::error(
                    title: 'Akses Demo Tidak Berlaku',
                    message: 'Izin akses demo Anda telah dicabut atau kedaluwarsa.',
                    statusCode: Response::HTTP_FORBIDDEN,
                    errorCode: 'ERR_DEMO_ACCESS_EXPIRED_OR_REVOKED'
                );
            }
        }

        // Lewati jika bukan tenant demo (tenant pelanggan mengikuti aturan reguler)
        if (!$this->demoAccessService->isPlatformDemoTenant($resolvedTenantId)) {
            return $next($request);
        }

        // Jika user anggota tenant biasa (bukan platform user) tidak terpengaruh,
        // kecuali platform user yang mengakses tenant demo.
        if (!$this->demoAccessService->isPlatformUser($user)) {
            return $next($request);
        }

        $demoLevel = $this->demoAccessService->resolveDemoAccessLevel($user, $resolvedTenantId);
        if ($demoLevel === null) {
            TenantAuditLogger::logPlatform(
                $request,
                $resolvedTenantId,
                'DEMO_ACCESS_DENIED',
                "Percobaan akses tenant demo #{$resolvedTenantId} oleh {$user->name} tanpa izin aktif ditolak.",
                'important',
                'Tenant',
                $resolvedTenantId
            );

            return ApiResponse::error(
                title: 'Akses Demo Ditolak',
                message: 'Anda tidak memiliki izin akses aktif untuk tenant demo ini.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_DEMO_ACCESS_DENIED'
            );
        }

        $hasSideEffectOnGet = $request->isMethod('GET') && (
            $request->is('api/*/reporting/export/stream')
        );

        if ($demoLevel === PlatformDemoAccess::LEVEL_VIEW && (!$request->isMethodSafe() || $hasSideEffectOnGet)) {
            TenantAuditLogger::logPlatform(
                $request,
                $resolvedTenantId,
                'DEMO_WRITE_DENIED',
                "Operasi tulis/efek samping ({$request->method()} {$request->path()}) oleh {$user->name} ditolak karena level akses adalah view.",
                'normal',
                'Tenant',
                $resolvedTenantId,
                ['access_level' => $demoLevel]
            );

            return ApiResponse::error(
                title: 'Mode Lihat Saja (View Only)',
                message: 'Tingkat akses demo Anda adalah view sehingga operasi tulis atau perubahan data tidak diizinkan.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_DEMO_VIEW_ONLY'
            );
        }

        if ($demoLevel === PlatformDemoAccess::LEVEL_OPERATIONAL && !$request->isMethodSafe()) {
            $isRestrictedConfigEndpoint =
                // Pengaturan toko, cabang, karyawan, shift, POS, pajak, metode pembayaran, experience, langganan
                $request->is('api/*/saas/store-settings*')
                || $request->is('api/*/saas/experience/settings*')
                || $request->is('api/*/saas/subscription-requests*')
                || $request->is('api/*/saas/invoices*')
                // Pengaturan gudang & pemetaan keamanan cabang-gudang
                || $request->is('api/*/inventory/warehouses*')
                || $request->is('api/*/inventory/branch-warehouses*')
                // Pengaturan CRM & persetujuan administratif reseller/merge
                || $request->is('api/*/crm/settings*')
                || $request->is('api/*/crm/customers/*/approve-reseller')
                || $request->is('api/*/crm/customers/*/reject-reseller')
                || $request->is('api/*/crm/customers/merge')
                // Setup COA standar
                || $request->is('api/*/finance/coa/setup-standard')
                // Konfigurasi integrasi eksternal Omnichannel
                || $request->is('api/*/omnichannel/channels*')
                || $request->is('api/*/omnichannel/accounts*')
                || $request->is('api/*/omnichannel/store*')
                || $request->is('api/*/omnichannel/webstore-catalog*')
                || $request->is('api/*/omnichannel/settings*')
                // Manajemen akses platform
                || $request->is('api/*/platform/demo-access*');

            if ($isRestrictedConfigEndpoint) {
                TenantAuditLogger::logPlatform(
                    $request,
                    $resolvedTenantId,
                    'DEMO_ACCESS_DENIED',
                    "Operasi administratif/konfigurasi ({$request->method()} {$request->path()}) oleh {$user->name} ditolak pada level operational.",
                    'important',
                    'Tenant',
                    $resolvedTenantId,
                    ['access_level' => $demoLevel]
                );

                return ApiResponse::error(
                    title: 'Akses Dibatasi',
                    message: 'Tingkat akses operational tidak diizinkan mengubah konfigurasi tenant, pembayaran, pajak, keamanan, atau akses platform.',
                    statusCode: Response::HTTP_FORBIDDEN,
                    errorCode: 'ERR_DEMO_OPERATIONAL_RESTRICTED'
                );
            }
        }

        return $next($request);
    }
}
