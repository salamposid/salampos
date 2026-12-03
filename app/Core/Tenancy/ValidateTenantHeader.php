<?php

namespace App\Core\Tenancy;

use App\Core\Api\ApiResponse;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Memvalidasi header tenant & cabang dari klien terhadap keanggotaan user.
 *
 * Tanpa middleware ini, siapa pun yang sudah login dapat mengirim X-Tenant-ID / X-Branch-ID
 * milik toko lain dan controller yang membaca header langsung akan menyajikan data tersebut.
 * Satu-satunya titik validasi; accessor User hanya membaca header yang sudah lolos di sini.
 */
class ValidateTenantHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $headerTenantId = (int) ($request->header('X-Tenant-ID') ?? 0);
        $headerBranchId = (int) ($request->header('X-Branch-ID') ?? 0);

        if ($headerTenantId <= 0 && $headerBranchId <= 0) {
            return $next($request);
        }

        // Resolusi user lewat guard sanctum agar tetap bekerja pada middleware grup (sebelum auth:sanctum)
        $user = $request->user() ?? auth('sanctum')->user();

        if (!$user instanceof User) {
            return $next($request);
        }

        if ($headerTenantId > 0 && !$user->canAccessTenant($headerTenantId)) {
            return $this->deny(
                'Akses Tenant Ditolak',
                'Akun Anda tidak memiliki keanggotaan aktif pada tenant yang diminta.',
                'ERR_FORBIDDEN_TENANT_ACCESS'
            );
        }

        if ($headerBranchId > 0 && !$this->canAccessBranch($user, $headerTenantId, $headerBranchId)) {
            return $this->deny(
                'Akses Cabang Ditolak',
                'Cabang yang diminta bukan milik tenant akun Anda.',
                'ERR_FORBIDDEN_BRANCH_ACCESS'
            );
        }

        return $next($request);
    }

    /**
     * Cabang hanya boleh dipakai bila tenant pemiliknya adalah tenant yang boleh diakses user,
     * dan tetap harus cocok dengan X-Tenant-ID bila header tersebut dikirim.
     */
    protected function canAccessBranch(User $user, int $headerTenantId, int $branchId): bool
    {
        $branchTenantId = (int) (DB::table('branches')->where('id', $branchId)->value('tenant_id') ?? 0);

        if ($branchTenantId <= 0) {
            return false;
        }

        if (strtolower((string) $user->role) === 'super_admin') {
            return $headerTenantId <= 0 || $branchTenantId === $headerTenantId;
        }

        if (!$user->canAccessTenant($branchTenantId)) {
            return false;
        }

        return $headerTenantId <= 0 || $branchTenantId === $headerTenantId;
    }

    protected function deny(string $title, string $message, string $errorCode): JsonResponse
    {
        return ApiResponse::error(
            title: $title,
            message: $message,
            statusCode: Response::HTTP_FORBIDDEN,
            errorCode: $errorCode
        );
    }
}
