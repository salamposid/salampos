<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Application\Services\LandingPageDefaults;
use App\Modules\Platform\Application\Services\LandingPageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class PlatformLandingPageController extends Controller
{
    public function __construct(
        protected LandingPageService $service
    ) {
    }

    private function ensureSuperAdmin(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (!$user || $user->role !== 'super_admin') {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya Super Admin Platform yang berhak mengelola konten landing page.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_LANDING_CMS'
            );
        }

        return null;
    }

    /**
     * Endpoint publik: hanya mengembalikan versi yang sudah dipublikasikan.
     */
    public function publicShow(): JsonResponse
    {
        return ApiResponse::success(
            $this->service->getPublicPayload(),
            'Konfigurasi landing page publik berhasil diambil.'
        );
    }

    /**
     * Endpoint preview publik berbasis token sementara (dibuat oleh Platform Admin).
     */
    public function previewByToken(Request $request): JsonResponse
    {
        $token = (string) $request->query('token', '');
        $payload = $this->service->getPreviewByToken($token);

        if (!$payload) {
            return ApiResponse::error(
                title: 'Token Preview Tidak Valid',
                message: 'Token preview tidak ditemukan atau telah kedaluwarsa.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_INVALID_PREVIEW_TOKEN'
            );
        }

        return ApiResponse::success($payload, 'Preview draft landing page berhasil diambil.');
    }

    /**
     * Admin: ambil state lengkap (summary, draft, seo, versions, media, pricing_context).
     */
    public function show(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        return ApiResponse::success(
            $this->service->getAdminState(),
            'Data pengelolaan landing page berhasil diambil.'
        );
    }

    /**
     * Admin: simpan perubahan section dan SEO ke draft tanpa mengubah halaman publik.
     */
    public function saveDraft(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:120'],
            'sections' => ['required', 'array', 'min:1'],
            'sections.*.section_key' => ['required', 'string', Rule::in(LandingPageDefaults::SECTION_KEYS)],
            'sections.*.enabled' => ['required', 'boolean'],
            'sections.*.order' => ['required', 'integer', 'min:1', 'max:50'],
            'sections.*.content' => ['required', 'array'],
            'seo' => ['nullable', 'array'],
            'seo.id' => ['nullable', 'array'],
            'seo.en' => ['nullable', 'array'],
        ]);

        $state = $this->service->saveDraft(
            sections: $validated['sections'],
            seo: $validated['seo'] ?? null,
            label: $validated['label'] ?? null,
            userId: (int) $request->user()->id,
            request: $request
        );

        return ApiResponse::success($state, 'Draft landing page berhasil disimpan.');
    }

    /**
     * Admin: buat token preview sementara untuk meninjau draft.
     */
    public function createPreviewToken(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $tokenData = $this->service->createPreviewToken((int) $request->user()->id);

        return ApiResponse::success($tokenData, 'Token preview berhasil dibuat.');
    }

    /**
     * Admin: publikasikan draft secara atomik ke landing page publik.
     */
    public function publish(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'version_id' => ['nullable', 'integer', 'exists:landing_page_versions,id'],
            'label' => ['nullable', 'string', 'max:120'],
        ]);

        $state = $this->service->publish(
            versionId: isset($validated['version_id']) ? (int) $validated['version_id'] : null,
            label: $validated['label'] ?? null,
            userId: (int) $request->user()->id,
            request: $request
        );

        return ApiResponse::success($state, 'Landing page berhasil dipublikasikan.');
    }

    /**
     * Admin: rollback ke versi publikasi sebelumnya secara atomik.
     */
    public function rollback(Request $request, int $versionId): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $state = $this->service->rollback(
            targetVersionId: $versionId,
            userId: (int) $request->user()->id,
            request: $request
        );

        return ApiResponse::success($state, 'Rollback landing page berhasil dijalankan.');
    }

    /**
     * Admin: unggah gambar landing page dengan validasi tipe & ukuran.
     */
    public function uploadMedia(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
        ]);

        $media = $this->service->uploadMedia(
            file: $request->file('image'),
            userId: (int) $request->user()->id,
            request: $request
        );

        return ApiResponse::success($media, 'Gambar landing page berhasil diunggah.', Response::HTTP_CREATED);
    }

    /**
     * Admin: hapus gambar landing page (diblokir jika dipakai versi publikasi aktif).
     */
    public function deleteMedia(Request $request, int $mediaId): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $this->service->deleteMedia(
            mediaId: $mediaId,
            userId: (int) $request->user()->id,
            request: $request
        );

        return ApiResponse::success(null, 'Gambar berhasil dihapus.');
    }
}
