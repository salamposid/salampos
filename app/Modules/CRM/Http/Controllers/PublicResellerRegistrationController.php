<?php

namespace App\Modules\CRM\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Core\Support\PhoneNumber;
use App\Modules\CRM\Domain\Models\Customer;
use App\Modules\CRM\Domain\Models\CustomerAddress;
use App\Modules\SaaS\Application\Services\TenantEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PublicResellerRegistrationController
{
    public function __construct(
        protected TenantEntitlementService $entitlementService
    ) {}

    private function ensureResellerPortalEntitled(int $tenantId): ?JsonResponse
    {
        if (!$this->entitlementService->hasFeature($tenantId, 'crm.reseller_management')) {
            return ApiResponse::error(
                title: 'Pendaftaran Reseller Tidak Tersedia',
                message: 'Tautan pendaftaran reseller saat ini tidak tersedia.',
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_RESELLER_REGISTRATION_UNAVAILABLE'
            );
        }

        return null;
    }
    /**
     * Ambil informasi publik toko berdasarkan slug agar calon reseller yakin mendaftar ke toko yang tepat
     * GET /api/v2/crm/public/reseller-register/{slug}
     */
    public function showStoreInfo(string $slug): JsonResponse
    {
        $tenant = DB::table('tenants')
            ->where('slug', $slug)
            ->where('status', 'active')
            ->first(['id', 'name', 'slug', 'business_code', 'logo', 'address', 'phone']);

        if (!$tenant) {
            return ApiResponse::error(
                title: 'Toko Tidak Ditemukan',
                message: 'Tautan pendaftaran reseller tidak valid atau toko sedang tidak aktif.',
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_TENANT_NOT_FOUND'
            );
        }

        if ($denied = $this->ensureResellerPortalEntitled((int) $tenant->id)) {
            return $denied;
        }

        return ApiResponse::success([
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'business_code' => $tenant->business_code,
            'logo' => $this->entitlementService->hasFeature((int) $tenant->id, 'store.logo') ? $tenant->logo : null,
            'address' => $tenant->address,
            'phone' => $tenant->phone,
        ], 'Informasi toko tujuan pendaftaran.');
    }

    /**
     * Simpan pengajuan pendaftaran mandiri Reseller beserta KYC & alamat lengkap
     * POST /api/v2/crm/public/reseller-register/{slug}
     */
    public function submit(Request $request, string $slug): JsonResponse
    {
        $tenant = DB::table('tenants')
            ->where('slug', $slug)
            ->where('status', 'active')
            ->first(['id', 'name', 'slug']);

        if (!$tenant) {
            return ApiResponse::error(
                title: 'Toko Tidak Ditemukan',
                message: 'Tautan pendaftaran reseller tidak valid atau toko sedang tidak aktif.',
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_TENANT_NOT_FOUND'
            );
        }

        if ($denied = $this->ensureResellerPortalEntitled((int) $tenant->id)) {
            return $denied;
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'business_name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:100'],
            'identity_number' => ['required', 'string', 'min:8', 'max:50'],
            'tax_number' => ['nullable', 'string', 'max:50'],
            'address' => ['required', 'string', 'max:500'],
            'province' => ['required', 'string', 'max:100'],
            'city' => ['required', 'string', 'max:100'],
            'district' => ['required', 'string', 'max:100'],
            'village' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string', 'max:500'],
            'id_card_photo' => ['required', 'image', 'max:5120'],
            'selfie_photo' => ['required', 'image', 'max:5120'],
            'store_photo' => ['nullable', 'image', 'max:5120'],
        ]);

        $tenantId = (int) $tenant->id;
        $normalizedPhone = PhoneNumber::normalizeE164($validated['phone']);
        $phoneLast4 = PhoneNumber::last4($normalizedPhone);
        $cleanNik = trim($validated['identity_number']);

        $duplicatePhone = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('phone', $normalizedPhone)
            ->whereIn('verification_status', ['approved', 'pending'])
            ->first();

        if ($duplicatePhone) {
            return ApiResponse::error(
                title: 'Nomor WhatsApp / HP Sudah Terdaftar',
                message: 'Nomor HP ini sudah terdaftar atau sedang dalam antrean verifikasi pada toko ini.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_DUPLICATE_PHONE'
            );
        }

        $duplicateNik = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('identity_number', $cleanNik)
            ->whereIn('verification_status', ['approved', 'pending'])
            ->first();

        if ($duplicateNik) {
            return ApiResponse::error(
                title: 'NIK / Identitas Sudah Terdaftar',
                message: 'Nomor identitas (KTP) ini sudah terdaftar atau sedang diproses pada toko ini.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_DUPLICATE_NIK'
            );
        }

        $folder = "tenants/{$tenantId}/reseller-kyc";
        $idCardPath = $request->file('id_card_photo')->store($folder, 'local');
        $selfiePath = $request->file('selfie_photo')->store($folder, 'local');
        $storePath = $request->hasFile('store_photo')
            ? $request->file('store_photo')->store($folder, 'local')
            : null;

        $customerCode = 'RES-' . strtoupper(Str::random(6));

        DB::beginTransaction();
        try {
            $customer = Customer::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'customer_code' => $customerCode,
                'customer_type' => 'business',
                'name' => trim($validated['name']),
                'display_name' => trim($validated['business_name']),
                'business_name' => trim($validated['business_name']),
                'phone' => $normalizedPhone,
                'phone_last4' => $phoneLast4,
                'email' => $validated['email'] ?? null,
                'tax_number' => $validated['tax_number'] ?? null,
                'identity_number' => $cleanNik,
                'contact_person' => trim($validated['name']),
                'notes' => $validated['notes'] ?? null,
                'id_card_photo_path' => $idCardPath,
                'selfie_photo_path' => $selfiePath,
                'store_photo_path' => $storePath,
                'is_general_guest' => false,
                'is_active' => false,
                'verification_status' => 'pending',
            ]);

            CustomerAddress::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'customer_id' => $customer->id,
                'label' => 'Alamat Usaha / Toko',
                'recipient_name' => trim($validated['name']),
                'phone' => $normalizedPhone,
                'address' => trim($validated['address']),
                'province' => trim($validated['province']),
                'city' => trim($validated['city']),
                'district' => trim($validated['district']),
                'village' => !empty($validated['village']) ? trim($validated['village']) : null,
                'postal_code' => !empty($validated['postal_code']) ? trim($validated['postal_code']) : null,
                'is_default' => true,
            ]);

            DB::commit();

            $totalKycBytes = (int) ($request->file('id_card_photo')->getSize() ?? 0)
                + (int) ($request->file('selfie_photo')->getSize() ?? 0)
                + ($request->hasFile('store_photo') ? (int) ($request->file('store_photo')->getSize() ?? 0) : 0);
            if ($totalKycBytes > 0) {
                app(\App\Modules\SaaS\Application\Services\CapacityMeteringService::class)
                    ->recordStorageDelta($tenantId, $totalKycBytes);
            }

            return ApiResponse::success([
                'customer_code' => $customer->customer_code,
                'business_name' => $customer->business_name,
                'store_name' => $tenant->name,
                'verification_status' => $customer->verification_status,
            ], 'Pengajuan reseller berhasil dikirim dan menunggu verifikasi Admin toko.', Response::HTTP_CREATED);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Illuminate\Support\Facades\Log::error('Public reseller registration failed', [
                'slug' => $slug,
                'error' => $e->getMessage(),
            ]);
            return ApiResponse::error(
                title: 'Gagal Mengirim Pengajuan Reseller',
                message: 'Terjadi kesalahan internal saat memproses pengajuan reseller. Silakan coba beberapa saat lagi.',
                statusCode: Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }
}
