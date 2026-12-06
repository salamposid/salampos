<?php

namespace App\Modules\CRM\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Core\Support\PhoneNumber;
use App\Modules\CRM\Application\Exceptions\CustomerDeletionException;
use App\Modules\CRM\Application\Services\CreditCheckService;
use App\Modules\CRM\Application\Services\CrmSettingsService;
use App\Modules\CRM\Application\Services\CustomerDeletionService;
use App\Modules\CRM\Application\Services\CustomerMergeService;
use App\Modules\CRM\Application\Services\CustomerSearchService;
use App\Modules\CRM\Application\Services\LoyaltyPointService;
use App\Modules\CRM\Domain\Models\Customer;
use App\Modules\CRM\Domain\Models\CustomerCreditProfile;
use App\Modules\CRM\Domain\Models\CustomerGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class CustomerController
{
    public function __construct(
        protected CustomerSearchService $searchService,
        protected CreditCheckService $creditCheckService,
        protected LoyaltyPointService $loyaltyService,
        protected CustomerMergeService $mergeService,
        protected CrmSettingsService $settingsService,
        protected CustomerDeletionService $deletionService
    ) {}

    /**
     * Pencarian cepat kasir multi-identifier
     * GET /api/v2/crm/customers/search?q=1234
     */
    public function search(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $query = $request->query('q', '');

        $results = $this->searchService->search($tenantId, $query, (int) $request->query('limit', 10));

        return ApiResponse::success($results, 'Hasil pencarian pelanggan.');
    }

    /**
     * Pengecekan kelayakan kredit / tempo
     * POST /api/v2/crm/customers/credit/check
     */
    public function checkCredit(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'min:0'],
        ]);

        $tenantId = $this->resolveTenantId($request);

        $evaluation = $this->creditCheckService->evaluateCredit(
            tenantId: $tenantId,
            customerId: (int) $validated['customer_id'],
            transactionAmount: (float) $validated['amount']
        );

        return ApiResponse::success($evaluation, 'Evaluasi batas kredit pelanggan.');
    }

    /**
     * Daftar pelanggan
     * GET /api/v2/crm/customers
     */
    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $search = $request->query('q');
        $verificationStatus = $request->query('verification_status');
        $trashed = $request->query('trashed');

        $query = Customer::withoutGlobalScopes()
            ->with([
                'groups:id,group_code,group_name',
                'creditProfile',
                'loyaltyAccount',
                'addresses',
                'recipients:id,customer_id,name,phone,notes',
            ])
            ->where('tenant_id', $tenantId);

        if ($trashed === 'only') {
            $query->onlyTrashed();
        } elseif ($verificationStatus && in_array($verificationStatus, ['pending', 'rejected', 'approved'], true)) {
            $query->where('verification_status', $verificationStatus);
            if ($verificationStatus === 'approved') {
                $query->where('is_active', true);
            }
        } else {
            $query->where('is_active', true)
                ->where(function ($q) {
                    $q->whereNull('verification_status')
                        ->orWhere('verification_status', 'approved');
                });
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('business_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('customer_code', 'like', "%{$search}%");
            });
        }

        $customers = $query->orderByDesc('id')->paginate(50);
        $this->deletionService->attachEligibilityToPaginator($tenantId, $customers);

        return ApiResponse::success($customers, 'Daftar pelanggan berhasil diambil.');
    }

    /**
     * Registrasi pelanggan baru
     * POST /api/v2/crm/customers
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'display_name' => ['nullable', 'string', 'max:150'],
            'customer_type' => ['nullable', 'in:individual,business'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:100'],
            'tax_number' => ['nullable', 'string', 'max:50'],
            'identity_number' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string'],
            'tier' => ['nullable', 'string', 'max:50'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'payment_term_days' => ['nullable', 'integer', 'min:0'],
        ]);

        $tenantId = $this->resolveTenantId($request);
        $settings = $this->settingsService->getSettings($tenantId);
        $normalizedPhone = PhoneNumber::normalizeE164($validated['phone'] ?? null);
        $phoneLast4 = PhoneNumber::last4($normalizedPhone);

        if (!empty($settings['requirePhoneForMember']) && empty($normalizedPhone)) {
            return ApiResponse::error(
                title: 'Nomor HP Wajib Diisi',
                message: 'Nomor HP/WhatsApp wajib diisi saat mendaftarkan member baru.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_PHONE_REQUIRED'
            );
        }

        if (!empty($settings['restrictResellerAndCreditToAdmin']) && !$this->isAdminRole($request)) {
            $reqType = $validated['customer_type'] ?? 'individual';
            $reqTier = strtolower((string) ($validated['tier'] ?? 'reguler'));
            $reqCredit = (float) ($validated['credit_limit'] ?? 0);

            if ($reqType === 'business' || $reqCredit > 0 || ($reqTier !== '' && $reqTier !== 'reguler')) {
                return ApiResponse::error(
                    title: 'Akses Dibatasi',
                    message: 'Pendaftaran Reseller, penetapan tier khusus, dan plafon kredit hanya boleh dilakukan oleh Admin / Owner.',
                    statusCode: Response::HTTP_FORBIDDEN,
                    errorCode: 'ERR_ADMIN_ONLY_RESELLER_CREDIT'
                );
            }
        }

        if ($normalizedPhone) {
            $duplicate = Customer::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->where('phone', $normalizedPhone)
                ->first();

            if ($duplicate) {
                return ApiResponse::error(
                    title: 'Nomor Telepon Sudah Terdaftar',
                    message: "Nomor telepon {$normalizedPhone} sudah digunakan oleh pelanggan '{$duplicate->name}'.",
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_DUPLICATE_PHONE'
                );
            }
        }

        $customerCode = 'CUST-' . strtoupper(Str::random(6));

        DB::beginTransaction();
        try {
            $customer = Customer::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'customer_code' => $customerCode,
                'customer_type' => $validated['customer_type'] ?? 'individual',
                'name' => $validated['name'],
                'display_name' => $validated['display_name'] ?? null,
                'phone' => $normalizedPhone,
                'phone_last4' => $phoneLast4,
                'email' => $validated['email'] ?? null,
                'tax_number' => $validated['tax_number'] ?? null,
                'identity_number' => $validated['identity_number'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'is_general_guest' => false,
                'is_active' => true,
            ]);

            if (isset($validated['credit_limit']) && (float) $validated['credit_limit'] > 0) {
                CustomerCreditProfile::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $customer->id,
                    'credit_limit' => $validated['credit_limit'],
                    'payment_term_days' => $validated['payment_term_days'] ?? 30,
                    'allow_overdue_sales' => false,
                    'status' => 'active',
                    'approved_by' => $request->user()?->id,
                    'approved_at' => now(),
                ]);
            }

            if (!empty($validated['tier']) || ($customer->customer_type === 'business')) {
                $tierName = !empty($validated['tier'])
                    ? $validated['tier']
                    : 'Reseller';
                $this->syncCustomerTier($tenantId, $customer, $tierName);
            }

            DB::commit();

            return ApiResponse::success(
                $customer->load(['groups:id,group_code,group_name', 'creditProfile', 'loyaltyAccount']),
                'Pelanggan berhasil didaftarkan.',
                Response::HTTP_CREATED
            );
        } catch (\Throwable $e) {
            DB::rollBack();
            return ApiResponse::error(
                title: 'Gagal Mendaftarkan Pelanggan',
                message: $e->getMessage(),
                statusCode: Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * Perbarui data pelanggan & plafon kredit
     * PUT /api/v2/crm/customers/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $customer = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$customer) {
            return ApiResponse::error(
                title: 'Pelanggan Tidak Ditemukan',
                message: 'Data pelanggan tidak ditemukan pada tenant ini.',
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_CUSTOMER_NOT_FOUND'
            );
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'display_name' => ['nullable', 'string', 'max:150'],
            'customer_type' => ['nullable', 'in:individual,business'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:100'],
            'notes' => ['nullable', 'string'],
            'tier' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'payment_term_days' => ['nullable', 'integer', 'min:0'],
        ]);

        DB::beginTransaction();
        try {
            $normalizedPhone = PhoneNumber::normalizeE164($validated['phone'] ?? null);
            $phoneLast4 = PhoneNumber::last4($normalizedPhone);

            if ($normalizedPhone) {
                $duplicate = Customer::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->where('phone', $normalizedPhone)
                    ->where('id', '!=', $customer->id)
                    ->first();

                if ($duplicate) {
                    DB::rollBack();
                    return ApiResponse::error(
                        title: 'Nomor Telepon Sudah Terdaftar',
                        message: "Nomor telepon {$normalizedPhone} sudah digunakan oleh pelanggan '{$duplicate->name}'.",
                        statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                        errorCode: 'ERR_DUPLICATE_PHONE'
                    );
                }
            }

            $customer->update([
                'name' => $validated['name'],
                'display_name' => $validated['display_name'] ?? $validated['name'],
                'customer_type' => $validated['customer_type'] ?? $customer->customer_type,
                'phone' => $normalizedPhone,
                'phone_last4' => $phoneLast4,
                'email' => $validated['email'] ?? null,
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $customer->notes,
                'is_active' => array_key_exists('is_active', $validated)
                    ? (bool) $validated['is_active']
                    : $customer->is_active,
            ]);

            if (array_key_exists('credit_limit', $validated)) {
                $limit = (float) ($validated['credit_limit'] ?? 0);
                if ($limit > 0) {
                    CustomerCreditProfile::withoutGlobalScopes()->updateOrCreate(
                        ['tenant_id' => $tenantId, 'customer_id' => $customer->id],
                        [
                            'credit_limit' => $limit,
                            'payment_term_days' => $validated['payment_term_days'] ?? 30,
                            'allow_overdue_sales' => false,
                            'status' => 'active',
                            'approved_by' => $request->user()?->id,
                            'approved_at' => now(),
                        ]
                    );
                } else {
                    CustomerCreditProfile::withoutGlobalScopes()
                        ->where('tenant_id', $tenantId)
                        ->where('customer_id', $customer->id)
                        ->update([
                            'credit_limit' => 0,
                            'status' => 'suspended',
                        ]);
                }
            }

            if (array_key_exists('tier', $validated) && !empty($validated['tier'])) {
                $this->syncCustomerTier($tenantId, $customer, $validated['tier']);
            } elseif ($customer->customer_type === 'business' && $customer->groups()->count() === 0) {
                $this->syncCustomerTier($tenantId, $customer, 'Reseller');
            }

            DB::commit();

            return ApiResponse::success(
                $customer->fresh(['groups:id,group_code,group_name', 'creditProfile', 'loyaltyAccount']),
                'Data pelanggan berhasil diperbarui.'
            );
        } catch (\Throwable $e) {
            DB::rollBack();
            return ApiResponse::error(
                title: 'Gagal Memperbarui Pelanggan',
                message: $e->getMessage(),
                statusCode: Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * Sinkronkan tier member pelanggan ke tabel customer_groups & customer_group_assignments
     */
    private function syncCustomerTier(int $tenantId, Customer $customer, string $tierName): void
    {
        $cleanName = trim($tierName);
        if ($cleanName === '') {
            return;
        }

        $groupCode = 'TIER-' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $cleanName));
        $group = CustomerGroup::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenantId, 'group_code' => $groupCode],
            ['group_name' => $cleanName, 'is_active' => true]
        );

        DB::table('customer_group_assignments')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customer->id)
            ->delete();

        DB::table('customer_group_assignments')->insert([
            'tenant_id' => $tenantId,
            'customer_id' => $customer->id,
            'customer_group_id' => $group->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Dapatkan rincian saldo poin loyalty dan riwayat perolehan/penukaran
     * GET /api/v2/crm/customers/{id}/loyalty
     */
    public function loyaltyInfo(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $customer = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->firstOrFail();

        $info = $this->loyaltyService->getCustomerLoyaltyInfo($tenantId, $customer->id);

        return ApiResponse::success($info, 'Informasi saldo poin loyalty pelanggan.');
    }

    /**
     * Penggabungan Pelanggan Duplikat (Customer Merge)
     * POST /api/v2/crm/customers/merge
     */
    public function merge(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        $validated = $request->validate([
            'source_customer_id' => ['required', 'integer'],
            'target_customer_id' => ['required', 'integer', 'different:source_customer_id'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $mergeLog = $this->mergeService->merge(
                tenantId: $tenantId,
                sourceCustomerId: (int) $validated['source_customer_id'],
                targetCustomerId: (int) $validated['target_customer_id'],
                reason: $validated['reason'],
                userId: $user?->id
            );

            return ApiResponse::success(
                $mergeLog,
                'Penggabungan pelanggan duplikat berhasil dilakukan. Seluruh riwayat penjualan dan poin telah dialihkan.',
                Response::HTTP_OK
            );
        } catch (\DomainException | \InvalidArgumentException | \RuntimeException $e) {
            return ApiResponse::error(
                title: 'Penggabungan Pelanggan Gagal',
                message: $e->getMessage(),
                statusCode: Response::HTTP_BAD_REQUEST
            );
        } catch (\Throwable $e) {
            return ApiResponse::error(
                title: 'Kesalahan Sistem Penggabungan',
                message: $e->getMessage(),
                statusCode: Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * Riwayat Penggabungan Pelanggan
     * GET /api/v2/crm/customers/{id}/merge-history
     * GET /api/v2/crm/customers/merge-history
     */
    public function mergeHistory(Request $request, ?int $id = null): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        $history = $this->mergeService->getMergeHistory($tenantId, $id);

        return ApiResponse::success($history, 'Daftar riwayat penggabungan pelanggan.');
    }

    /**
     * Ambil pengaturan pelanggan, member, dan poin loyalitas
     * GET /api/v2/crm/settings
     */
    public function getSettings(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $settings = $this->settingsService->getSettings($tenantId);

        return ApiResponse::success($settings, 'Pengaturan pelanggan dan loyalitas berhasil diambil.');
    }

    /**
     * Simpan pengaturan pelanggan, member, dan poin loyalitas
     * PUT /api/v2/crm/settings
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'earnPerAmount' => ['required', 'integer', 'min:1000'],
            'pointValue' => ['required', 'integer', 'min:1'],
            'minRedeemPoints' => ['required', 'integer', 'min:0'],
            'showPointsOnReceipt' => ['required', 'boolean'],
            'tiers' => ['required', 'array', 'min:1'],
            'tiers.*.name' => ['required', 'string', 'max:50'],
            'tiers.*.discountPercent' => ['required', 'numeric', 'min:0', 'max:100'],
            'tiers.*.pointMultiplier' => ['required', 'numeric', 'min:0.1'],
            'tiers.*.minPoints' => ['nullable', 'integer', 'min:0'],
            'defaultPaymentTerms' => ['required', 'integer', 'min:0'],
            'defaultCreditLimit' => ['nullable', 'integer', 'min:0'],
            'minTempoTransaction' => ['nullable', 'integer', 'min:0'],
            'maxUnpaidInvoices' => ['nullable', 'integer', 'min:0'],
            'overdueGraceDays' => ['nullable', 'integer', 'min:0'],
            'blockOverdueCredit' => ['required', 'boolean'],
            'resellerOnlyTempo' => ['nullable', 'boolean'],
            'requirePhoneForMember' => ['nullable', 'boolean'],
            'restrictResellerAndCreditToAdmin' => ['nullable', 'boolean'],
            'maxMemberTransactionsPerDay' => ['nullable', 'integer', 'min:0'],
            'recipientMode' => ['nullable', 'in:off,optional,required'],
        ]);

        $tenantId = $this->resolveTenantId($request);
        $saved = $this->settingsService->saveSettings($tenantId, $validated);

        return ApiResponse::success($saved, 'Pengaturan pelanggan, member, dan poin loyalitas berhasil disimpan.');
    }

    protected function isAdminRole(Request $request): bool
    {
        $user = $request->user();
        $role = strtolower((string) ($user?->role ?? 'cashier'));
        if (in_array($role, ['owner', 'admin', 'super_admin', 'manager', 'supervisor'], true)) {
            return true;
        }

        if ($user instanceof \App\Models\User) {
            $tenantId = (int) ($user->resolveActiveTenantId() ?? 0);
            if ($tenantId > 0) {
                $demoLevel = app(\App\Modules\Platform\Application\Services\PlatformDemoAccessService::class)
                    ->resolveDemoAccessLevel($user, $tenantId);
                return $demoLevel === \App\Modules\Platform\Models\PlatformDemoAccess::LEVEL_FULL;
            }
        }

        return false;
    }

    /**
     * Ambil tautan pendaftaran mandiri reseller untuk tenant aktif
     * GET /api/v2/crm/reseller-registration-link
     */
    public function resellerRegistrationLink(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $tenant = DB::table('tenants')
            ->where('id', $tenantId)
            ->first(['id', 'name', 'slug', 'business_code', 'phone', 'email', 'address', 'logo']);

        if (!$tenant) {
            return ApiResponse::error(
                title: 'Toko Tidak Ditemukan',
                message: 'Data tenant tidak ditemukan.',
                statusCode: Response::HTTP_NOT_FOUND
            );
        }

        $baseDomain = config('app.base_domain', 'salampos.my.id');
        $configuredMode = strtolower((string) config('app.ecosystem_mode', 'auto'));
        $host = strtolower($request->getHost());
        if ($host === 'salampos.test' || str_ends_with($host, '.salampos.test')) {
            $baseDomain = 'salampos.test';
        }
        $isSubdomainMode = $configuredMode === 'subdomain'
            || ($configuredMode === 'auto' && ($host === 'salampos.my.id' || str_ends_with($host, '.salampos.my.id')));

        $scheme = $request->getScheme();
        $port = $request->getPort();
        $portSuffix = (($scheme === 'http' && $port !== 80) || ($scheme === 'https' && $port !== 443))
            ? ':' . $port
            : '';
        $origin = $request->getSchemeAndHttpHost() . rtrim($request->getBaseUrl(), '/');

        $opRaw = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'store_operational_settings')
            ->value('setting_value');
        $opDecoded = $opRaw ? json_decode((string) $opRaw, true) : null;
        $slogan = is_array($opDecoded) && !empty($opDecoded['slogan'])
            ? (string) $opDecoded['slogan']
            : 'Mitra Reseller Resmi & Terpercaya';

        $crmSettings = $this->settingsService->getSettings($tenantId);
        $hasStoreLogo = app(\App\Modules\SaaS\Application\Services\TenantEntitlementService::class)
            ->hasFeature($tenantId, 'store.logo');
        $logoUrl = ($hasStoreLogo && !empty($tenant->logo))
            ? (str_starts_with($tenant->logo, 'http')
                ? $tenant->logo
                : "{$origin}/api/v2/saas/store-logo/{$tenant->id}?v=" . substr(md5((string) $tenant->logo), 0, 8))
            : null;

        return ApiResponse::success([
            'tenant_id' => $tenant->id,
            'store_name' => $tenant->name,
            'slug' => $tenant->slug,
            'business_code' => $tenant->business_code,
            'phone' => $tenant->phone,
            'email' => $tenant->email,
            'address' => $tenant->address,
            'slogan' => $slogan,
            'logo_url' => $logoUrl,
            'default_credit_limit' => (float) ($crmSettings['defaultCreditLimit'] ?? 0),
            'default_payment_terms' => (int) ($crmSettings['defaultPaymentTerms'] ?? 14),
            'path' => "/daftar-reseller/{$tenant->slug}",
            'url' => $isSubdomainMode
                ? "{$scheme}://{$tenant->slug}.{$baseDomain}{$portSuffix}/daftar-reseller"
                : "{$origin}/daftar-reseller/{$tenant->slug}",
        ], 'Tautan pendaftaran reseller berhasil diambil.');
    }

    /**
     * Setujui pengajuan Reseller (Admin / Owner)
     * POST /api/v2/crm/customers/{id}/approve-reseller
     */
    public function approveReseller(Request $request, int $id): JsonResponse
    {
        if (!$this->isAdminRole($request)) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya Admin / Owner yang berhak menyetujui pengajuan Reseller.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_ADMIN_ONLY_APPROVAL'
            );
        }

        $validated = $request->validate([
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'payment_term_days' => ['nullable', 'integer', 'min:0'],
        ]);

        $tenantId = $this->resolveTenantId($request);
        $customer = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$customer) {
            return ApiResponse::error(
                title: 'Pengajuan Tidak Ditemukan',
                message: 'Data pengajuan reseller tidak ditemukan.',
                statusCode: Response::HTTP_NOT_FOUND
            );
        }

        $settings = $this->settingsService->getSettings($tenantId);
        $creditLimit = array_key_exists('credit_limit', $validated)
            ? (float) $validated['credit_limit']
            : (float) ($settings['defaultCreditLimit'] ?? 5000000);
        $termDays = array_key_exists('payment_term_days', $validated)
            ? (int) $validated['payment_term_days']
            : (int) ($settings['defaultPaymentTerms'] ?? 14);

        DB::transaction(function () use ($tenantId, $customer, $creditLimit, $termDays, $request) {
            $customer->update([
                'customer_type' => 'business',
                'is_active' => true,
                'verification_status' => 'approved',
                'verified_by' => $request->user()?->id,
                'verified_at' => now(),
                'rejection_reason' => null,
            ]);

            if ($creditLimit > 0) {
                CustomerCreditProfile::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenantId, 'customer_id' => $customer->id],
                    [
                        'credit_limit' => $creditLimit,
                        'payment_term_days' => $termDays,
                        'allow_overdue_sales' => false,
                        'status' => 'active',
                        'approved_by' => $request->user()?->id,
                        'approved_at' => now(),
                    ]
                );
            }

            $this->syncCustomerTier($tenantId, $customer, 'Reseller');
        });

        return ApiResponse::success(
            $customer->fresh(['groups:id,group_code,group_name', 'creditProfile', 'loyaltyAccount', 'addresses']),
            'Pengajuan Reseller berhasil disetujui dan diaktifkan.'
        );
    }

    /**
     * Tolak pengajuan Reseller (Admin / Owner)
     * POST /api/v2/crm/customers/{id}/reject-reseller
     */
    public function rejectReseller(Request $request, int $id): JsonResponse
    {
        if (!$this->isAdminRole($request)) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya Admin / Owner yang berhak menolak pengajuan Reseller.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_ADMIN_ONLY_APPROVAL'
            );
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $tenantId = $this->resolveTenantId($request);
        $customer = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$customer) {
            return ApiResponse::error(
                title: 'Pengajuan Tidak Ditemukan',
                message: 'Data pengajuan reseller tidak ditemukan.',
                statusCode: Response::HTTP_NOT_FOUND
            );
        }

        $customer->update([
            'is_active' => false,
            'verification_status' => 'rejected',
            'verified_by' => $request->user()?->id,
            'verified_at' => now(),
            'rejection_reason' => trim($validated['reason']),
        ]);

        return ApiResponse::success($customer->fresh(), 'Pengajuan Reseller telah ditolak.');
    }

    /**
     * Akses aman foto KYC Reseller (hanya Admin/User tenant pemilik data)
     * GET /api/v2/crm/customers/{id}/kyc-photo/{type}
     */
    public function kycPhoto(Request $request, int $id, string $type)
    {
        $userRole = strtolower((string) ($request->user()?->role ?? ''));
        if (!in_array($userRole, ['owner', 'admin', 'supervisor', 'super_admin'], true)) {
            abort(403, 'Akses foto KYC hanya diizinkan untuk Owner, Admin, atau Supervisor.');
        }

        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            abort(400, 'Tenant tidak teridentifikasi.');
        }
        $customer = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        if (!$customer) {
            abort(404, 'Pelanggan tidak ditemukan.');
        }

        $column = match ($type) {
            'id_card' => 'id_card_photo_path',
            'selfie' => 'selfie_photo_path',
            'store' => 'store_photo_path',
            default => null,
        };

        $path = $column ? $customer->{$column} : null;
        if (!$path || !\Illuminate\Support\Facades\Storage::disk('local')->exists($path)) {
            abort(404, 'Foto KYC tidak ditemukan.');
        }

        return response()->file(\Illuminate\Support\Facades\Storage::disk('local')->path($path));
    }

    /**
     * Hapus pelanggan (Hard Delete jika bersih dari transaksi/hutang/deposito; Soft Delete jika tanpa hutang aktif)
     * DELETE /api/v2/crm/customers/{id}?mode=soft|hard|auto
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['nullable', 'in:soft,hard,auto'],
        ]);

        $tenantId = $this->resolveTenantId($request);
        $mode = $validated['mode'] ?? (string) $request->query('mode', 'auto');

        try {
            $result = $this->deletionService->delete($tenantId, $id, $mode);
            $msg = $result['deletion_type'] === 'hard'
                ? "Pelanggan '{$result['customer_name']}' berhasil dihapus permanen (hard delete)."
                : "Pelanggan '{$result['customer_name']}' berhasil dihapus sementara (soft delete).";

            return ApiResponse::success($result, $msg);
        } catch (CustomerDeletionException $e) {
            return ApiResponse::error(
                title: $e->title,
                message: $e->getMessage(),
                statusCode: $e->statusCode,
                errorCode: $e->errorCode
            );
        }
    }

    /**
     * Pulihkan pelanggan yang telah di-soft-delete
     * POST /api/v2/crm/customers/{id}/restore
     */
    public function restore(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);

        try {
            $customer = $this->deletionService->restore($tenantId, $id);
            return ApiResponse::success($customer, "Pelanggan '{$customer->name}' berhasil dipulihkan.");
        } catch (CustomerDeletionException $e) {
            return ApiResponse::error(
                title: $e->title,
                message: $e->getMessage(),
                statusCode: $e->statusCode,
                errorCode: $e->errorCode
            );
        }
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
