<?php

namespace App\Modules\SaaS\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Modules\SaaS\Application\Services\ExperienceConfigurationService;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class TenantExperienceController
{
    public function __construct(
        protected ExperienceConfigurationService $experienceService
    ) {
    }

    protected function resolveTenantId(Request $request): int
    {
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);

        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }

        if ($user && !$user->canAccessTenant($tenantId)) {
            abort(403, 'Akun Anda tidak memiliki akses ke tenant ini.');
        }

        return $tenantId;
    }

    protected function resolveBranchId(Request $request): ?int
    {
        $header = $request->header('X-Branch-ID');
        if ($header === null || $header === '') {
            return null;
        }

        $branchId = (int) $header;

        return $branchId > 0 ? $branchId : null;
    }

    /**
     * GET /api/v1/experience/configuration (dan /api/v2/experience/configuration)
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return ApiResponse::error(
                title: 'Tidak Terautentikasi',
                message: 'Silakan login terlebih dahulu.',
                statusCode: Response::HTTP_UNAUTHORIZED
            );
        }

        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveBranchId($request);

        $config = $this->experienceService->buildConfiguration($tenantId, $user, $branchId);

        return ApiResponse::success($config, 'Konfigurasi pengalaman aplikasi berhasil dimuat.');
    }

    /**
     * PUT /api/v1/experience/settings (dan /api/v2/experience/settings)
     */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return ApiResponse::error(
                title: 'Tidak Terautentikasi',
                message: 'Silakan login terlebih dahulu.',
                statusCode: Response::HTTP_UNAUTHORIZED
            );
        }

        $tenantId = $this->resolveTenantId($request);
        $branchId = $this->resolveBranchId($request);

        if (!$this->experienceService->canManageExperienceSettings($user, $tenantId, $branchId)) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya Pemilik Toko (Owner) atau Admin Toko yang berhak mengubah Mode Pengalaman Aplikasi.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_EXPERIENCE_ADMIN_ONLY'
            );
        }

        $validated = $request->validate([
            'experience_mode' => ['required', 'string', Rule::in(ExperienceConfigurationService::VALID_MODES)],
        ]);

        $result = $this->experienceService->updateTenantMode(
            tenantId: $tenantId,
            mode: $validated['experience_mode'],
            updatedBy: $user->id
        );

        TenantAuditLogger::logInternal(
            request: $request,
            tenantId: $tenantId,
            module: 'saas',
            action: 'EXPERIENCE_MODE_UPDATED',
            description: sprintf(
                'Mode pengalaman aplikasi diubah dari %s menjadi %s',
                strtoupper($result['previous_mode']),
                strtoupper($result['experience_mode'])
            ),
            severity: 'important',
            subjectType: 'tenant_settings',
            subjectId: $tenantId,
            oldValues: ['experience_mode' => $result['previous_mode']],
            newValues: ['experience_mode' => $result['experience_mode']],
            branchId: $branchId
        );

        $config = $this->experienceService->buildConfiguration($tenantId, $user, $branchId);

        return ApiResponse::success($config, 'Mode pengalaman aplikasi berhasil diperbarui.');
    }
}
