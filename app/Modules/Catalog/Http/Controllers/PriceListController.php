<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Catalog\Domain\Models\PriceList;
use App\Modules\Catalog\Domain\Models\PriceListAssignment;
use App\Modules\Catalog\Domain\Models\PriceListItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class PriceListController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $search = trim((string) $request->query('q', ''));
        $onlyActive = $request->boolean('only_active', false);

        $query = PriceList::withoutGlobalScopes()
            ->withCount(['items', 'assignments'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_active')
            ->orderBy('name');

        if ($onlyActive) {
            $query->where('is_active', true);
        }
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        return ApiResponse::success($query->get(), 'Daftar price list berhasil dimuat.');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $priceList = PriceList::withoutGlobalScopes()
            ->with(['items.variant.product', 'items.unit', 'assignments'])
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$priceList) {
            return ApiResponse::error('Tidak Ditemukan', 'Daftar harga tidak ditemukan.', 404, 'ERR_PRICE_LIST_NOT_FOUND');
        }

        // Enrich assignments with customer/group/branch labels
        $customerIds = $priceList->assignments->pluck('customer_id')->filter()->unique()->all();
        $groupIds = $priceList->assignments->pluck('customer_group_id')->filter()->unique()->all();
        $branchIds = $priceList->assignments->pluck('branch_id')->filter()->unique()->all();

        $customerNames = !empty($customerIds) ? DB::table('customers')->where('tenant_id', $tenantId)->whereIn('id', $customerIds)->pluck('name', 'id')->toArray() : [];
        $groupNames = !empty($groupIds) ? DB::table('customer_groups')->where('tenant_id', $tenantId)->whereIn('id', $groupIds)->pluck('name', 'id')->toArray() : [];
        $branchNames = !empty($branchIds) ? DB::table('branches')->where('tenant_id', $tenantId)->whereIn('id', $branchIds)->pluck('name', 'id')->toArray() : [];

        $priceList->assignments->each(function ($a) use ($customerNames, $groupNames, $branchNames) {
            $a->customer_name = $a->customer_id ? ($customerNames[$a->customer_id] ?? null) : null;
            $a->customer_group_name = $a->customer_group_id ? ($groupNames[$a->customer_group_id] ?? null) : null;
            $a->branch_name = $a->branch_id ? ($branchNames[$a->branch_id] ?? null) : null;
        });

        return ApiResponse::success($priceList, 'Detail daftar harga berhasil dimuat.');
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('price_lists', 'code')->where('tenant_id', $tenantId),
            ],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $priceList = PriceList::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'name' => trim($validated['name']),
            'code' => strtoupper(trim($validated['code'])),
            'currency' => 'IDR',
            'description' => isset($validated['description']) ? trim((string) $validated['description']) : null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return ApiResponse::success($priceList, 'Daftar harga berhasil dibuat.', Response::HTTP_CREATED);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $priceList = PriceList::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$priceList) {
            return ApiResponse::error('Tidak Ditemukan', 'Daftar harga tidak ditemukan.', 404, 'ERR_PRICE_LIST_NOT_FOUND');
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:50',
                Rule::unique('price_lists', 'code')->where('tenant_id', $tenantId)->ignore($priceList->id),
            ],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $priceList->update([
            'name' => isset($validated['name']) ? trim($validated['name']) : $priceList->name,
            'code' => isset($validated['code']) ? strtoupper(trim($validated['code'])) : $priceList->code,
            'description' => array_key_exists('description', $validated)
                ? ($validated['description'] !== null ? trim((string) $validated['description']) : null)
                : $priceList->description,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $priceList->is_active,
        ]);

        return ApiResponse::success($priceList->fresh(), 'Daftar harga berhasil diperbarui.');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $priceList = PriceList::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$priceList) {
            return ApiResponse::error('Tidak Ditemukan', 'Daftar harga tidak ditemukan.', 404, 'ERR_PRICE_LIST_NOT_FOUND');
        }

        DB::transaction(function () use ($tenantId, $priceList) {
            PriceListAssignment::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('price_list_id', $priceList->id)->delete();
            PriceListItem::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('price_list_id', $priceList->id)->delete();
            $priceList->delete();
        });

        return ApiResponse::success(['deleted_id' => $id], 'Daftar harga berhasil dihapus.');
    }

    public function upsertItem(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $priceList = PriceList::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$priceList) {
            return ApiResponse::error('Tidak Ditemukan', 'Daftar harga tidak ditemukan.', 404, 'ERR_PRICE_LIST_NOT_FOUND');
        }

        $validated = $request->validate([
            'product_variant_id' => ['required', 'integer'],
            'unit_id' => ['nullable', 'integer'],
            'min_quantity' => ['sometimes', 'numeric', 'min:0.0001'],
            'max_quantity' => ['nullable', 'numeric', 'gte:min_quantity'],
            'unit_price' => ['required', 'numeric', 'gt:0'],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:valid_from'],
        ]);

        $variant = DB::table('product_variants')
            ->where('tenant_id', $tenantId)
            ->where('id', (int) $validated['product_variant_id'])
            ->first();

        if (!$variant) {
            return ApiResponse::error('Varian Tidak Valid', 'Varian produk tidak ditemukan pada tenant ini.', 422, 'ERR_INVALID_VARIANT');
        }

        $unitId = !empty($validated['unit_id']) ? (int) $validated['unit_id'] : (int) $variant->base_unit_id;
        $minQty = (float) ($validated['min_quantity'] ?? 1.0);

        $item = PriceListItem::withoutGlobalScopes()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'price_list_id' => $priceList->id,
                'product_variant_id' => (int) $variant->id,
                'unit_id' => $unitId,
                'min_quantity' => $minQty,
            ],
            [
                'max_quantity' => isset($validated['max_quantity']) ? (float) $validated['max_quantity'] : null,
                'unit_price' => (float) $validated['unit_price'],
                'valid_from' => $validated['valid_from'] ?? null,
                'valid_until' => $validated['valid_until'] ?? null,
            ]
        );

        return ApiResponse::success($item->load(['variant.product', 'unit']), 'Item harga berhasil disimpan.');
    }

    public function removeItem(Request $request, int $id, int $itemId): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $deleted = PriceListItem::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('price_list_id', $id)
            ->where('id', $itemId)
            ->delete();

        if (!$deleted) {
            return ApiResponse::error('Tidak Ditemukan', 'Item daftar harga tidak ditemukan.', 404, 'ERR_PRICE_LIST_ITEM_NOT_FOUND');
        }

        return ApiResponse::success(['deleted_id' => $itemId], 'Item harga berhasil dihapus.');
    }

    public function assign(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $priceList = PriceList::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$priceList) {
            return ApiResponse::error('Tidak Ditemukan', 'Daftar harga tidak ditemukan.', 404, 'ERR_PRICE_LIST_NOT_FOUND');
        }

        $validated = $request->validate([
            'customer_id' => ['nullable', 'integer'],
            'customer_group_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'sales_channel_id' => ['nullable', 'integer'],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:999'],
        ]);

        if (!empty($validated['customer_id'])) {
            $exists = DB::table('customers')->where('tenant_id', $tenantId)->where('id', (int) $validated['customer_id'])->exists();
            if (!$exists) {
                return ApiResponse::error('Pelanggan Tidak Valid', 'Pelanggan tidak ditemukan pada tenant ini.', 422, 'ERR_INVALID_CUSTOMER');
            }
        }
        if (!empty($validated['customer_group_id'])) {
            $exists = DB::table('customer_groups')->where('tenant_id', $tenantId)->where('id', (int) $validated['customer_group_id'])->exists();
            if (!$exists) {
                return ApiResponse::error('Grup Pelanggan Tidak Valid', 'Grup pelanggan tidak ditemukan pada tenant ini.', 422, 'ERR_INVALID_CUSTOMER_GROUP');
            }
        }
        if (!empty($validated['branch_id'])) {
            $exists = DB::table('branches')->where('tenant_id', $tenantId)->where('id', (int) $validated['branch_id'])->exists();
            if (!$exists) {
                return ApiResponse::error('Cabang Tidak Valid', 'Cabang tidak ditemukan pada tenant ini.', 422, 'ERR_INVALID_BRANCH');
            }
        }

        $assignment = PriceListAssignment::withoutGlobalScopes()->firstOrCreate(
            [
                'tenant_id' => $tenantId,
                'price_list_id' => $priceList->id,
                'customer_id' => $validated['customer_id'] ?? null,
                'customer_group_id' => $validated['customer_group_id'] ?? null,
                'branch_id' => $validated['branch_id'] ?? null,
                'sales_channel_id' => $validated['sales_channel_id'] ?? null,
            ],
            [
                'priority' => (int) ($validated['priority'] ?? 10),
            ]
        );

        return ApiResponse::success($assignment, 'Penetapan daftar harga berhasil disimpan.', Response::HTTP_CREATED);
    }

    public function unassign(Request $request, int $id, int $assignmentId): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $deleted = PriceListAssignment::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('price_list_id', $id)
            ->where('id', $assignmentId)
            ->delete();

        if (!$deleted) {
            return ApiResponse::error('Tidak Ditemukan', 'Penetapan daftar harga tidak ditemukan.', 404, 'ERR_ASSIGNMENT_NOT_FOUND');
        }

        return ApiResponse::success(['deleted_id' => $assignmentId], 'Penetapan daftar harga berhasil dihapus.');
    }

    private function resolveTenantId(Request $request): int
    {
        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(403, 'Tenant aktif tidak teridentifikasi.');
        }
        return $tenantId;
    }
}
