<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Application\Services\StoreTemplateCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class PlatformStoreTemplateController extends Controller
{
    public function __construct(
        protected StoreTemplateCatalogService $service
    ) {
    }

    private function ensureSuperAdmin(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (!$user || $user->role !== 'super_admin') {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya Super Admin Platform yang berhak mengelola katalog store template.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_STORE_TEMPLATE_CATALOG'
            );
        }

        return null;
    }

    public function index(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $data = $this->service->listCatalog([
            'search' => $request->query('search', ''),
            'category' => $request->query('category', ''),
            'status' => $request->query('status', ''),
            'sort_by' => $request->query('sort_by', 'sort_order'),
            'sort_dir' => $request->query('sort_dir', 'asc'),
        ]);

        return ApiResponse::success($data, 'Katalog store template berhasil diambil.');
    }

    public function sync(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $syncResult = $this->service->syncWithRegistry((int) $request->user()->id, $request);
        $catalog = $this->service->listCatalog();
        $catalog['sync_result'] = $syncResult;

        return ApiResponse::success($catalog, 'Sinkronisasi registry template selesai.');
    }

    public function update(Request $request, string $templateKey): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'catalog_category' => ['nullable', 'string', 'max:64'],
            'badge_label' => ['nullable', 'string', 'max:60'],
            'marketing_description' => ['nullable', 'string', 'max:1000'],
            'sort_order' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $data = $this->service->updateCatalog(
            templateKey: $templateKey,
            data: $validated,
            userId: (int) $request->user()->id,
            request: $request
        );

        return ApiResponse::success($data, 'Informasi katalog template berhasil diperbarui.');
    }

    public function toggleAvailability(Request $request, string $templateKey): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'is_available' => ['required', 'boolean'],
        ]);

        $data = $this->service->toggleAvailability(
            templateKey: $templateKey,
            isAvailable: (bool) $validated['is_available'],
            userId: (int) $request->user()->id,
            request: $request
        );

        return ApiResponse::success($data, 'Status ketersediaan template berhasil diperbarui.');
    }

    public function toggleFeatured(Request $request, string $templateKey): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'is_featured' => ['required', 'boolean'],
        ]);

        $data = $this->service->toggleFeatured(
            templateKey: $templateKey,
            isFeatured: (bool) $validated['is_featured'],
            userId: (int) $request->user()->id,
            request: $request
        );

        return ApiResponse::success($data, 'Status unggulan template berhasil diperbarui.');
    }

    public function reorder(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'ordered_keys' => ['required', 'array', 'min:1'],
            'ordered_keys.*' => ['required', 'string', 'max:64'],
        ]);

        $data = $this->service->reorder(
            orderedKeys: $validated['ordered_keys'],
            userId: (int) $request->user()->id,
            request: $request
        );

        return ApiResponse::success($data, 'Urutan katalog template berhasil diperbarui.');
    }

    public function uploadMedia(Request $request, string $templateKey): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in(['thumbnail', 'preview'])],
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
        ]);

        $data = $this->service->uploadImage(
            templateKey: $templateKey,
            file: $request->file('image'),
            type: $validated['type'],
            userId: (int) $request->user()->id,
            request: $request
        );

        return ApiResponse::success($data, 'Gambar katalog template berhasil diunggah.', Response::HTTP_CREATED);
    }

    public function removePreviewImage(Request $request, string $templateKey): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'image_url' => ['required', 'string', 'max:500'],
        ]);

        $data = $this->service->removePreviewImage(
            templateKey: $templateKey,
            imageUrl: $validated['image_url'],
            userId: (int) $request->user()->id,
            request: $request
        );

        return ApiResponse::success($data, 'Gambar preview berhasil dihapus.');
    }

    public function preview(Request $request, string $templateKey): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $previewBundle = $this->service->getPreviewData($templateKey);

        return ApiResponse::success($previewBundle, 'Data preview template berhasil dimuat.');
    }
}
