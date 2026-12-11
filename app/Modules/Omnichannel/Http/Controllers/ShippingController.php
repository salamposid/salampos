<?php

namespace App\Modules\Omnichannel\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Omnichannel\Domain\Models\ShippingProvider;
use App\Modules\Omnichannel\Domain\Models\ShippingRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ShippingController extends Controller
{
    public function indexProviders(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $search = trim((string) $request->query('q', ''));
        $onlyActive = $request->boolean('only_active', false);

        // Pastikan kurir bawaan permanen "Kurir Toko" selalu tersedia untuk resi otomatis KT-XXXXXXXX
        $hasKurirToko = ShippingProvider::withoutGlobalScopes()
            ->withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('code', 'KURIR_TOKO')
            ->first();

        if (!$hasKurirToko) {
            ShippingProvider::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'code' => 'KURIR_TOKO',
                'name' => 'Kurir Toko',
                'service_type' => 'standard',
                'is_active' => true,
            ]);
        } elseif ($hasKurirToko->trashed()) {
            $hasKurirToko->restore();
            $hasKurirToko->is_active = true;
            $hasKurirToko->save();
        }

        $query = ShippingProvider::withoutGlobalScopes()
            ->withCount('rates')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_active')
            ->orderBy('name');

        if ($onlyActive) {
            $query->where('is_active', true);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        return ApiResponse::success($query->get(), 'Daftar kurir pengiriman berhasil dimuat.');
    }

    public function storeProvider(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('shipping_providers', 'code')
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at'),
            ],
            'name' => ['required', 'string', 'max:100'],
            'service_type' => ['sometimes', 'in:standard,express,same_day,instant'],
            'tracking_url_template' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $provider = ShippingProvider::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'code' => strtoupper(trim($validated['code'])),
            'name' => trim($validated['name']),
            'service_type' => $validated['service_type'] ?? 'standard',
            'tracking_url_template' => isset($validated['tracking_url_template']) ? trim((string) $validated['tracking_url_template']) : null,
            'is_integrated_api' => false,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return ApiResponse::success($provider, 'Kurir pengiriman berhasil ditambahkan.', Response::HTTP_CREATED);
    }

    public function updateProvider(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $provider = ShippingProvider::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$provider) {
            return ApiResponse::error('Tidak Ditemukan', 'Kurir pengiriman tidak ditemukan.', 404, 'ERR_SHIPPING_PROVIDER_NOT_FOUND');
        }

        if (strtoupper((string) $provider->code) === 'KURIR_TOKO') {
            return ApiResponse::error(
                'Kurir Bawaan Permanen',
                'Kurir Toko adalah kurir bawaan permanen untuk resi otomatis dan tidak dapat dihapus.',
                409,
                'ERR_PERMANENT_COURIER'
            );
        }

        $validated = $request->validate([
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:50',
                Rule::unique('shipping_providers', 'code')
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at')
                    ->ignore($provider->id),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'service_type' => ['sometimes', 'in:standard,express,same_day,instant'],
            'tracking_url_template' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $provider->update([
            'code' => isset($validated['code']) ? strtoupper(trim($validated['code'])) : $provider->code,
            'name' => isset($validated['name']) ? trim($validated['name']) : $provider->name,
            'service_type' => $validated['service_type'] ?? $provider->service_type,
            'tracking_url_template' => array_key_exists('tracking_url_template', $validated)
                ? ($validated['tracking_url_template'] !== null ? trim((string) $validated['tracking_url_template']) : null)
                : $provider->tracking_url_template,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $provider->is_active,
        ]);

        if (!$provider->is_active) {
            ShippingRate::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('shipping_provider_id', $provider->id)
                ->update(['is_active' => false]);
        }

        return ApiResponse::success($provider->fresh(), 'Kurir pengiriman berhasil diperbarui.');
    }

    public function destroyProvider(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $provider = ShippingProvider::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$provider) {
            return ApiResponse::error('Tidak Ditemukan', 'Kurir pengiriman tidak ditemukan.', 404, 'ERR_SHIPPING_PROVIDER_NOT_FOUND');
        }

        if (strtoupper((string) $provider->code) === 'KURIR_TOKO') {
            return ApiResponse::error(
                'Kurir Bawaan Permanen',
                'Kurir Toko adalah kurir bawaan permanen untuk resi otomatis dan tidak dapat dihapus.',
                409,
                'ERR_PERMANENT_COURIER'
            );
        }

        $hasShipments = DB::table('shipments')
            ->where('tenant_id', $tenantId)
            ->where('shipping_provider_id', $provider->id)
            ->exists();

        if ($hasShipments) {
            return ApiResponse::error(
                'Kurir Tidak Dapat Dihapus',
                'Kurir sudah memiliki riwayat pengiriman. Nonaktifkan kurir sebagai gantinya.',
                409,
                'ERR_SHIPPING_PROVIDER_IN_USE'
            );
        }

        DB::transaction(function () use ($tenantId, $provider) {
            ShippingRate::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('shipping_provider_id', $provider->id)
                ->update(['is_active' => false]);
            $provider->is_active = false;
            $provider->save();
            $provider->delete();
        });

        return ApiResponse::success(['deleted_id' => $id], 'Kurir pengiriman berhasil dihapus.');
    }

    public function indexRates(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $providerId = $request->query('shipping_provider_id') ? (int) $request->query('shipping_provider_id') : null;
        $onlyActive = $request->boolean('only_active', false);

        $query = ShippingRate::withoutGlobalScopes()
            ->with('provider')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_active')
            ->orderBy('id');

        if ($providerId) {
            $query->where('shipping_provider_id', $providerId);
        }
        if ($onlyActive) {
            $query->where('is_active', true);
        }

        return ApiResponse::success($query->get(), 'Daftar tarif pengiriman berhasil dimuat.');
    }

    public function storeRate(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $validated = $request->validate([
            'shipping_provider_id' => ['required', 'integer'],
            'origin_city' => ['nullable', 'string', 'max:100'],
            'destination_city' => ['nullable', 'string', 'max:100'],
            'rate_type' => ['required', 'in:flat,per_kg,per_km'],
            'base_rate' => ['required', 'numeric', 'min:0'],
            'per_kg_rate' => ['nullable', 'numeric', 'min:0'],
            'estimated_delivery_days' => ['nullable', 'string', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $provider = ShippingProvider::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', (int) $validated['shipping_provider_id'])
            ->first();

        if (!$provider) {
            return ApiResponse::error('Kurir Tidak Valid', 'Kurir pengiriman tidak ditemukan pada tenant ini.', 422, 'ERR_INVALID_SHIPPING_PROVIDER');
        }

        $rate = ShippingRate::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'shipping_provider_id' => $provider->id,
            'origin_city' => isset($validated['origin_city']) ? trim((string) $validated['origin_city']) : null,
            'destination_city' => isset($validated['destination_city']) ? trim((string) $validated['destination_city']) : null,
            'rate_type' => $validated['rate_type'],
            'base_rate' => (float) $validated['base_rate'],
            'per_kg_rate' => (float) ($validated['per_kg_rate'] ?? 0),
            'estimated_delivery_days' => isset($validated['estimated_delivery_days']) ? trim((string) $validated['estimated_delivery_days']) : null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return ApiResponse::success($rate->load('provider'), 'Tarif pengiriman berhasil ditambahkan.', Response::HTTP_CREATED);
    }

    public function updateRate(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $rate = ShippingRate::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$rate) {
            return ApiResponse::error('Tidak Ditemukan', 'Tarif pengiriman tidak ditemukan.', 404, 'ERR_SHIPPING_RATE_NOT_FOUND');
        }

        $validated = $request->validate([
            'shipping_provider_id' => ['sometimes', 'integer'],
            'origin_city' => ['nullable', 'string', 'max:100'],
            'destination_city' => ['nullable', 'string', 'max:100'],
            'rate_type' => ['sometimes', 'in:flat,per_kg,per_km'],
            'base_rate' => ['sometimes', 'numeric', 'min:0'],
            'per_kg_rate' => ['nullable', 'numeric', 'min:0'],
            'estimated_delivery_days' => ['nullable', 'string', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['shipping_provider_id'])) {
            $providerExists = ShippingProvider::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', (int) $validated['shipping_provider_id'])
                ->exists();
            if (!$providerExists) {
                return ApiResponse::error('Kurir Tidak Valid', 'Kurir pengiriman tidak ditemukan pada tenant ini.', 422, 'ERR_INVALID_SHIPPING_PROVIDER');
            }
        }

        $rate->update([
            'shipping_provider_id' => isset($validated['shipping_provider_id']) ? (int) $validated['shipping_provider_id'] : $rate->shipping_provider_id,
            'origin_city' => array_key_exists('origin_city', $validated) ? ($validated['origin_city'] !== null ? trim((string) $validated['origin_city']) : null) : $rate->origin_city,
            'destination_city' => array_key_exists('destination_city', $validated) ? ($validated['destination_city'] !== null ? trim((string) $validated['destination_city']) : null) : $rate->destination_city,
            'rate_type' => $validated['rate_type'] ?? $rate->rate_type,
            'base_rate' => array_key_exists('base_rate', $validated) ? (float) $validated['base_rate'] : $rate->base_rate,
            'per_kg_rate' => array_key_exists('per_kg_rate', $validated) ? (float) ($validated['per_kg_rate'] ?? 0) : $rate->per_kg_rate,
            'estimated_delivery_days' => array_key_exists('estimated_delivery_days', $validated) ? ($validated['estimated_delivery_days'] !== null ? trim((string) $validated['estimated_delivery_days']) : null) : $rate->estimated_delivery_days,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $rate->is_active,
        ]);

        return ApiResponse::success($rate->fresh('provider'), 'Tarif pengiriman berhasil diperbarui.');
    }

    public function destroyRate(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $rate = ShippingRate::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$rate) {
            return ApiResponse::error('Tidak Ditemukan', 'Tarif pengiriman tidak ditemukan.', 404, 'ERR_SHIPPING_RATE_NOT_FOUND');
        }

        $inUseByOrder = DB::table('sales_orders')
            ->where('tenant_id', $tenantId)
            ->where('shipping_rate_id', $rate->id)
            ->exists();

        if ($inUseByOrder) {
            $rate->update(['is_active' => false]);
            return ApiResponse::success(['deactivated_id' => $id], 'Tarif sudah digunakan pada pesanan sehingga dinonaktifkan.');
        }

        $rate->delete();

        return ApiResponse::success(['deleted_id' => $id], 'Tarif pengiriman berhasil dihapus.');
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
