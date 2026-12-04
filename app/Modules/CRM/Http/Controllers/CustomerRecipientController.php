<?php

namespace App\Modules\CRM\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\CRM\Domain\Models\Customer;
use App\Modules\CRM\Domain\Models\CustomerRecipient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerRecipientController extends Controller
{
    /**
     * Daftar penerima barang (difilter ketat per customer_id)
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);

        $query = CustomerRecipient::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->orderBy('name');

        if ($request->filled('customer_id')) {
            $customerId = (int) $request->query('customer_id');
            $query->where('customer_id', $customerId);
        } elseif ($request->route('id')) {
            $customerId = (int) $request->route('id');
            $query->where('customer_id', $customerId);
        } else {
            // Jika belum ada pelanggan terdaftar yang dipilih (mis. Pelanggan Umum), jangan bocorkan penerima pelanggan lain
            $query->whereNull('customer_id');
        }

        return ApiResponse::success($query->get(), 'Daftar penerima barang.');
    }

    /**
     * Tambah penerima barang baru
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);

        $validated = $request->validate([
            'customer_id' => 'sometimes|nullable|integer|exists:customers,id',
            'name' => 'required|string|max:150',
            'phone' => 'sometimes|nullable|string|max:30',
            'notes' => 'sometimes|nullable|string|max:255',
        ]);

        $customerId = isset($validated['customer_id']) ? (int) $validated['customer_id'] : null;
        if ($customerId !== null) {
            $belongsToTenant = Customer::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('id', $customerId)
                ->exists();

            if (!$belongsToTenant) {
                return ApiResponse::error(
                    title: 'Pelanggan Tidak Ditemukan',
                    message: 'Pelanggan tujuan tidak ditemukan pada tenant ini.',
                    statusCode: 404
                );
            }
        }

        $recipient = CustomerRecipient::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'customer_id' => $customerId,
            'name' => trim($validated['name']),
            'phone' => isset($validated['phone']) && trim((string) $validated['phone']) !== ''
                ? trim((string) $validated['phone'])
                : null,
            'notes' => isset($validated['notes']) && trim((string) $validated['notes']) !== ''
                ? trim((string) $validated['notes'])
                : null,
        ]);

        return ApiResponse::success($recipient, 'Penerima barang berhasil ditambahkan.', 201);
    }

    /**
     * Hapus penerima barang
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tenantId = $this->resolveTenantId($request);

        $recipient = CustomerRecipient::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->findOrFail($id);

        $recipient->delete();

        return ApiResponse::success(null, 'Penerima barang berhasil dihapus.');
    }

    private function resolveTenantId(Request $request): int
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
}
