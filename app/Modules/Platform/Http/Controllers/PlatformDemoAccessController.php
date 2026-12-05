<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Application\Services\PlatformDemoAccessService;
use App\Modules\Platform\Models\PlatformDemoAccess;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PlatformDemoAccessController extends Controller
{
    public function __construct(
        protected PlatformDemoAccessService $demoAccessService
    ) {}

    /**
     * Daftar tenant demo yang boleh diakses oleh pengguna platform saat ini.
     * GET /api/v2/platform/demo-tenants
     */
    public function accessibleTenants(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$this->demoAccessService->isPlatformUser($user)) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Endpoint ini hanya untuk pengguna tim platform.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_PLATFORM_ROLE_FORBIDDEN'
            );
        }

        return ApiResponse::success([
            'tenants' => $this->demoAccessService->listAccessibleDemoTenants($user),
        ], 'Daftar tenant demo platform berhasil diambil.');
    }

    /**
     * Masuk ke konteks tenant demo tanpa login ulang atau mengubah kepemilikan tenant.
     * POST /api/v2/platform/demo-tenants/{tenantId}/enter
     */
    public function enter(Request $request, int $tenantId): JsonResponse
    {
        $user = $request->user();
        if (!$this->demoAccessService->isPlatformUser($user)) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya anggota platform yang dapat memasuki Platform Demo Environment.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_PLATFORM_ROLE_FORBIDDEN'
            );
        }

        try {
            $result = $this->demoAccessService->enterDemoTenant($user, $tenantId, $request);
        } catch (NotFoundHttpException $e) {
            return ApiResponse::error(
                title: 'Tenant Tidak Ditemukan',
                message: $e->getMessage(),
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_TENANT_NOT_FOUND'
            );
        } catch (AccessDeniedHttpException $e) {
            return ApiResponse::error(
                title: 'Akses Demo Ditolak',
                message: $e->getMessage(),
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_DEMO_ACCESS_DENIED'
            );
        }

        return ApiResponse::success($result, 'Konteks tenant demo berhasil diaktifkan.');
    }

    /**
     * Keluar dari konteks tenant demo dan kembali ke Platform Console.
     * POST /api/v2/platform/demo-tenants/exit
     */
    public function exit(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$this->demoAccessService->isPlatformUser($user)) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya anggota platform yang dapat mengelola sesi demo.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_PLATFORM_ROLE_FORBIDDEN'
            );
        }

        $validated = $request->validate([
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->demoAccessService->exitDemoTenant(
                $user,
                isset($validated['tenant_id']) ? (int) $validated['tenant_id'] : null,
                $request
            );
        } catch (AccessDeniedHttpException $e) {
            return ApiResponse::error(
                title: 'Akses Tenant Ditolak',
                message: $e->getMessage(),
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_TENANT_CONTEXT_MISMATCH'
            );
        }

        return ApiResponse::success($result, 'Kembali ke konteks Platform Console.');
    }

    /**
     * Daftar izin akses anggota platform pada satu tenant demo (khusus Super Admin).
     * GET /api/v2/platform/demo-access/tenants/{tenantId}
     */
    public function index(Request $request, int $tenantId): JsonResponse
    {
        try {
            $grants = $this->demoAccessService->listGrantsForTenant($request->user(), $tenantId);
        } catch (AccessDeniedHttpException $e) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: $e->getMessage(),
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_SUPER_ADMIN_ONLY'
            );
        }

        return ApiResponse::success(['grants' => $grants], 'Daftar akses demo berhasil diambil.');
    }

    /**
     * Berikan atau ubah akses anggota platform ke tenant demo (khusus Super Admin).
     * POST /api/v2/platform/demo-access
     */
    public function grant(Request $request): JsonResponse
    {
        if (!$this->demoAccessService->isSuperAdmin($request->user())) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya Super Admin Platform yang dapat mengelola akses demo.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_SUPER_ADMIN_ONLY'
            );
        }

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'tenant_id' => ['required', 'integer', 'min:1'],
            'access_level' => ['required', 'string', Rule::in(PlatformDemoAccess::LEVELS)],
            'expires_at' => ['nullable', 'date'],
        ]);

        try {
            $record = $this->demoAccessService->grantOrUpdateAccess(
                actor: $request->user(),
                targetUserId: (int) $validated['user_id'],
                tenantId: (int) $validated['tenant_id'],
                accessLevel: (string) $validated['access_level'],
                expiresAt: !empty($validated['expires_at']) ? Carbon::parse($validated['expires_at']) : null,
                request: $request
            );
        } catch (NotFoundHttpException $e) {
            return ApiResponse::error(
                title: 'Tenant Tidak Ditemukan',
                message: $e->getMessage(),
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_TENANT_NOT_FOUND'
            );
        } catch (AccessDeniedHttpException $e) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: $e->getMessage(),
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_SUPER_ADMIN_ONLY'
            );
        }

        return ApiResponse::success($record, 'Izin akses demo berhasil disimpan.');
    }

    /**
     * Cabut akses anggota platform dari tenant demo (khusus Super Admin).
     * DELETE /api/v2/platform/demo-access/tenants/{tenantId}/users/{userId}
     */
    public function revoke(Request $request, int $tenantId, int $userId): JsonResponse
    {
        try {
            $this->demoAccessService->revokeAccess($request->user(), $userId, $tenantId, $request);
        } catch (NotFoundHttpException $e) {
            return ApiResponse::error(
                title: 'Data Tidak Ditemukan',
                message: $e->getMessage(),
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_NOT_FOUND'
            );
        } catch (AccessDeniedHttpException $e) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: $e->getMessage(),
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_SUPER_ADMIN_ONLY'
            );
        }

        return ApiResponse::success(['revoked' => true], 'Izin akses demo berhasil dicabut.');
    }
}
