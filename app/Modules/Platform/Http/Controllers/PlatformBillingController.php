<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class PlatformBillingController extends Controller
{
    private function ensureSuperAdmin(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (!$user || !in_array($user->role, ['super_admin', 'platform_finance'], true)) {
            return ApiResponse::error(
                title: 'Akses Billing Platform Ditolak',
                message: 'Hanya Super Admin atau Tim Finance Platform yang dapat mengakses endpoint ini.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_SUPER_ADMIN_ONLY'
            );
        }

        return null;
    }

    public static function getBillingBanksFromAccounts(): array
    {
        if (
            !Schema::hasTable('platform_finance_accounts')
            || !Schema::hasColumn('platform_finance_accounts', 'is_billing_channel')
        ) {
            return [];
        }

        PlatformFinanceController::ensureDefaultAccounts();

        $rows = DB::table('platform_finance_accounts')
            ->where('account_type', 'bank')
            ->where('is_active', true)
            ->where('is_billing_channel', true)
            ->orderBy('id')
            ->get();

        return $rows->map(function ($acc) {
            $bankName = trim((string) ($acc->bank_name ?? ''));
            if ($bankName === '') {
                $bankName = preg_replace('/^Bank\s+/i', '', (string) $acc->name) ?: (string) $acc->name;
            }
            return [
                'account_id' => (int) $acc->id,
                'code' => (string) $acc->code,
                'bank_name' => $bankName,
                'account_number' => (string) ($acc->account_number ?? ''),
                'account_holder' => (string) ($acc->account_holder ?? ''),
                'name' => (string) $acc->name,
            ];
        })->values()->all();
    }

    public static function syncPaymentConfigBanksSnapshot(): void
    {
        $raw = DB::table('tenant_settings')
            ->where('tenant_id', 1)
            ->where('setting_key', 'platform_payment_config')
            ->value('setting_value');

        $decoded = $raw ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return;
        }

        $decoded['manual_banks'] = self::getBillingBanksFromAccounts();
        DB::table('tenant_settings')
            ->where('tenant_id', 1)
            ->where('setting_key', 'platform_payment_config')
            ->update(['setting_value' => json_encode($decoded), 'updated_at' => now()]);
    }

    public function getPaymentConfig(): array
    {
        $raw = DB::table('tenant_settings')
            ->where('tenant_id', 1)
            ->where('setting_key', 'platform_payment_config')
            ->value('setting_value');

        $decoded = $raw ? json_decode($raw, true) : null;
        $cfg = is_array($decoded) ? $decoded : [];

        $defaultBanks = [
            ['bank_name' => 'BCA', 'account_number' => '1234567890', 'account_holder' => 'PT SalamPOS Teknologi Indonesia'],
            ['bank_name' => 'Mandiri', 'account_number' => '1400098765432', 'account_holder' => 'PT SalamPOS Teknologi Indonesia'],
        ];

        $hasFinanceAccounts = Schema::hasTable('platform_finance_accounts')
            && Schema::hasColumn('platform_finance_accounts', 'is_billing_channel');

        $manualBanks = $hasFinanceAccounts
            ? self::getBillingBanksFromAccounts()
            : (is_array($cfg['manual_banks'] ?? null) ? $cfg['manual_banks'] : $defaultBanks);

        $availableBankAccounts = [];
        if ($hasFinanceAccounts) {
            $availableBankAccounts = DB::table('platform_finance_accounts')
                ->where('account_type', 'bank')
                ->where('is_active', true)
                ->orderBy('id')
                ->get()
                ->map(function ($acc) {
                    $bName = trim((string) ($acc->bank_name ?? ''));
                    if ($bName === '') {
                        $bName = preg_replace('/^Bank\s+/i', '', (string) $acc->name) ?: (string) $acc->name;
                    }
                    return [
                        'id' => (int) $acc->id,
                        'code' => (string) $acc->code,
                        'name' => (string) $acc->name,
                        'bank_name' => $bName,
                        'account_number' => (string) ($acc->account_number ?? ''),
                        'account_holder' => (string) ($acc->account_holder ?? ''),
                        'is_billing_channel' => (bool) ($acc->is_billing_channel ?? false),
                    ];
                })
                ->values()
                ->all();
        }

        $qrisPath = !empty($cfg['qris_image_path']) ? (string) $cfg['qris_image_path'] : null;
        $qrisTs = (int) ($cfg['qris_updated_ts'] ?? 0);
        $hasQrisImage = !empty($qrisPath) && Storage::disk('public')->exists($qrisPath);

        return [
            'manual_transfer_enabled' => array_key_exists('manual_transfer_enabled', $cfg) ? (bool) $cfg['manual_transfer_enabled'] : true,
            'manual_banks' => $manualBanks,
            'available_bank_accounts' => $availableBankAccounts,
            'qris_enabled' => (bool) ($cfg['qris_enabled'] ?? false),
            'qris_merchant_name' => (string) ($cfg['qris_merchant_name'] ?? 'PT SalamPOS Teknologi Indonesia'),
            'qris_nmid' => (string) ($cfg['qris_nmid'] ?? ''),
            'qris_notes' => (string) ($cfg['qris_notes'] ?? 'Scan kode QRIS melalui M-Banking atau E-Wallet (GoPay, OVO, DANA, ShopeePay, LinkAja), pastikan nominal sesuai hingga 3 digit terakhir, lalu unggah bukti bayar.'),
            'qris_image_path' => $qrisPath,
            'qris_updated_ts' => $qrisTs,
            'has_qris_image' => $hasQrisImage,
            'qris_image_url' => $hasQrisImage ? url('/api/v2/saas/qris-image') . '?v=' . ($qrisTs ?: 1) : null,
            'gateway_enabled' => (bool) ($cfg['gateway_enabled'] ?? false),
            'gateway_provider' => (string) ($cfg['gateway_provider'] ?? 'midtrans'),
            'gateway_mode' => (string) ($cfg['gateway_mode'] ?? 'sandbox'),
            'gateway_client_key' => (string) ($cfg['gateway_client_key'] ?? ''),
            'gateway_server_key' => (string) ($cfg['gateway_server_key'] ?? ''),
        ];
    }

    private function savePaymentConfigRecord(array $payload): void
    {
        $encoded = json_encode($payload);
        $exists = DB::table('tenant_settings')
            ->where('tenant_id', 1)
            ->where('setting_key', 'platform_payment_config')
            ->exists();

        if ($exists) {
            DB::table('tenant_settings')
                ->where('tenant_id', 1)
                ->where('setting_key', 'platform_payment_config')
                ->update(['setting_value' => $encoded, 'updated_at' => now()]);
        } else {
            DB::table('tenant_settings')->insert([
                'tenant_id' => 1,
                'setting_key' => 'platform_payment_config',
                'setting_value' => $encoded,
                'setting_type' => 'json',
                'is_encrypted' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function getAddonPricing(): array
    {
        $raw = DB::table('tenant_settings')
            ->where('tenant_id', 1)
            ->where('setting_key', 'platform_addon_pricing')
            ->value('setting_value');

        $decoded = $raw ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return [
                'branch_monthly' => 50000,
                'cashier_monthly' => 25000,
                'product_500_monthly' => 20000,
                'is_active' => true,
            ];
        }

        return [
            'branch_monthly' => max(0, (float) ($decoded['branch_monthly'] ?? 50000)),
            'cashier_monthly' => max(0, (float) ($decoded['cashier_monthly'] ?? 25000)),
            'product_500_monthly' => max(0, (float) ($decoded['product_500_monthly'] ?? 20000)),
            'is_active' => array_key_exists('is_active', $decoded) ? (bool) $decoded['is_active'] : true,
        ];
    }

    public function addonPricing(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        return ApiResponse::success($this->getAddonPricing(), 'Konfigurasi harga Add-On kuota.');
    }

    public function updateAddonPricing(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'branch_monthly' => ['required', 'numeric', 'min:0'],
            'cashier_monthly' => ['required', 'numeric', 'min:0'],
            'product_500_monthly' => ['required', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $payload = [
            'branch_monthly' => (float) $validated['branch_monthly'],
            'cashier_monthly' => (float) $validated['cashier_monthly'],
            'product_500_monthly' => (float) $validated['product_500_monthly'],
            'is_active' => $validated['is_active'] ?? true,
        ];

        $encoded = json_encode($payload);
        $exists = DB::table('tenant_settings')
            ->where('tenant_id', 1)
            ->where('setting_key', 'platform_addon_pricing')
            ->exists();

        if ($exists) {
            DB::table('tenant_settings')
                ->where('tenant_id', 1)
                ->where('setting_key', 'platform_addon_pricing')
                ->update(['setting_value' => $encoded, 'updated_at' => now()]);
        } else {
            DB::table('tenant_settings')->insert([
                'tenant_id' => 1,
                'setting_key' => 'platform_addon_pricing',
                'setting_value' => $encoded,
                'setting_type' => 'json',
                'is_encrypted' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return ApiResponse::success($payload, 'Harga Add-On kuota berhasil diperbarui.');
    }

    public function overview(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $statusFilter = trim((string) $request->query('status', 'all'));

        $invoicesQuery = DB::table('saas_invoices as inv')
            ->join('tenants as t', 't.id', '=', 'inv.tenant_id')
            ->join('subscription_plans as sp', 'sp.id', '=', 'inv.subscription_plan_id')
            ->leftJoin('users as vf', 'vf.id', '=', 'inv.verified_by_user_id')
            ->select(
                'inv.*',
                't.name as tenant_name',
                't.business_code',
                'sp.name as plan_name',
                'vf.name as verified_by_name'
            )
            ->orderByDesc('inv.id');

        if ($statusFilter !== '' && $statusFilter !== 'all') {
            $invoicesQuery->where('inv.status', $statusFilter);
        }

        $invoices = $invoicesQuery->limit(100)->get();

        $paidThisMonth = (float) DB::table('saas_invoices')
            ->where('status', 'paid')
            ->whereMonth('paid_at', now()->month)
            ->whereYear('paid_at', now()->year)
            ->sum('total_payable');

        $pendingVerificationCount = DB::table('saas_invoices')->where('status', 'pending_verification')->count();
        $unpaidCount = DB::table('saas_invoices')->where('status', 'unpaid')->count();
        $overdueCount = DB::table('saas_invoices')
            ->whereIn('status', ['unpaid', 'overdue'])
            ->where('due_date', '<', now())
            ->count();

        $subscriptions = DB::table('tenant_subscriptions as ts')
            ->join('tenants as t', 't.id', '=', 'ts.tenant_id')
            ->join('subscription_plans as sp', 'sp.id', '=', 'ts.subscription_plan_id')
            ->select(
                'ts.id',
                'ts.tenant_id',
                't.name as tenant_name',
                't.business_code',
                'sp.id as plan_id',
                'sp.name as plan_name',
                'sp.price_monthly',
                'sp.price_yearly',
                'ts.billing_cycle',
                'ts.status',
                'ts.start_date',
                'ts.end_date'
            )
            ->orderByDesc('ts.id')
            ->get();

        return ApiResponse::success([
            'summary' => [
                'paid_this_month' => $paidThisMonth,
                'pending_verification_count' => $pendingVerificationCount,
                'unpaid_count' => $unpaidCount,
                'overdue_count' => $overdueCount,
            ],
            'invoices' => $invoices,
            'subscriptions' => $subscriptions,
            'payment_config' => $this->getPaymentConfig(),
        ], 'Ringkasan billing, invoice, dan metode pembayaran SaaS.');
    }

    public function updatePaymentConfig(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'manual_transfer_enabled' => ['required', 'boolean'],
            'selected_bank_account_ids' => ['nullable', 'array'],
            'selected_bank_account_ids.*' => ['integer', 'exists:platform_finance_accounts,id'],
            'manual_banks' => ['nullable', 'array'],
            'manual_banks.*.account_id' => ['nullable', 'integer'],
            'qris_enabled' => ['required', 'boolean'],
            'qris_merchant_name' => ['nullable', 'string', 'max:120'],
            'qris_nmid' => ['nullable', 'string', 'max:80'],
            'qris_notes' => ['nullable', 'string', 'max:500'],
            'gateway_enabled' => ['required', 'boolean'],
            'gateway_provider' => ['required', 'in:midtrans,xendit,tripay'],
            'gateway_mode' => ['required', 'in:sandbox,production'],
            'gateway_client_key' => ['nullable', 'string', 'max:255'],
            'gateway_server_key' => ['nullable', 'string', 'max:255'],
        ]);

        if (
            Schema::hasTable('platform_finance_accounts')
            && Schema::hasColumn('platform_finance_accounts', 'is_billing_channel')
        ) {
            PlatformFinanceController::ensureDefaultAccounts();
            $selectedIds = array_key_exists('selected_bank_account_ids', $validated)
                ? array_values(array_unique(array_map('intval', $validated['selected_bank_account_ids'] ?? [])))
                : collect($validated['manual_banks'] ?? [])
                    ->pluck('account_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

            $now = now();
            DB::table('platform_finance_accounts')
                ->where('account_type', 'bank')
                ->update(['is_billing_channel' => false, 'updated_at' => $now]);

            if (!empty($selectedIds)) {
                DB::table('platform_finance_accounts')
                    ->where('account_type', 'bank')
                    ->where('is_active', true)
                    ->whereIn('id', $selectedIds)
                    ->update(['is_billing_channel' => true, 'updated_at' => $now]);
            }

            $syncedBanks = self::getBillingBanksFromAccounts();
        } else {
            $syncedBanks = $validated['manual_banks'] ?? [];
        }

        $current = $this->getPaymentConfig();
        $payload = [
            'manual_transfer_enabled' => (bool) $validated['manual_transfer_enabled'],
            'manual_banks' => $syncedBanks,
            'qris_enabled' => (bool) $validated['qris_enabled'],
            'qris_merchant_name' => trim((string) ($validated['qris_merchant_name'] ?? '')) ?: 'PT SalamPOS Teknologi Indonesia',
            'qris_nmid' => trim((string) ($validated['qris_nmid'] ?? '')),
            'qris_notes' => trim((string) ($validated['qris_notes'] ?? '')) ?: $current['qris_notes'],
            'qris_image_path' => $current['qris_image_path'] ?? null,
            'qris_updated_ts' => $current['qris_updated_ts'] ?? 0,
            'gateway_enabled' => (bool) $validated['gateway_enabled'],
            'gateway_provider' => $validated['gateway_provider'],
            'gateway_mode' => $validated['gateway_mode'],
            'gateway_client_key' => (string) ($validated['gateway_client_key'] ?? ''),
            'gateway_server_key' => (string) ($validated['gateway_server_key'] ?? ''),
        ];

        $this->savePaymentConfigRecord($payload);

        return ApiResponse::success($this->getPaymentConfig(), 'Konfigurasi kanal pembayaran berhasil disimpan.');
    }

    public function uploadQrisImage(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $request->validate([
            'qris_image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        $current = $this->getPaymentConfig();
        if (!empty($current['qris_image_path']) && Storage::disk('public')->exists($current['qris_image_path'])) {
            Storage::disk('public')->delete($current['qris_image_path']);
        }

        $storedPath = $request->file('qris_image')->store('platform/qris', 'public');
        $payload = [
            'manual_transfer_enabled' => (bool) $current['manual_transfer_enabled'],
            'manual_banks' => $current['manual_banks'],
            'qris_enabled' => (bool) $current['qris_enabled'],
            'qris_merchant_name' => $current['qris_merchant_name'],
            'qris_nmid' => $current['qris_nmid'],
            'qris_notes' => $current['qris_notes'],
            'qris_image_path' => $storedPath,
            'qris_updated_ts' => time(),
            'gateway_enabled' => (bool) $current['gateway_enabled'],
            'gateway_provider' => $current['gateway_provider'],
            'gateway_mode' => $current['gateway_mode'],
            'gateway_client_key' => $current['gateway_client_key'],
            'gateway_server_key' => $current['gateway_server_key'],
        ];

        $this->savePaymentConfigRecord($payload);

        return ApiResponse::success($this->getPaymentConfig(), 'Gambar kode QRIS berhasil diunggah.');
    }

    public function showQrisImage()
    {
        $cfg = $this->getPaymentConfig();
        $path = $cfg['qris_image_path'] ?? null;
        if (empty($path) || !Storage::disk('public')->exists($path)) {
            abort(404, 'Gambar QRIS belum tersedia.');
        }

        return response()->file(Storage::disk('public')->path($path), [
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    public function createInvoiceForTenant(Request $request): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'tenant_id' => ['required', 'integer', 'exists:tenants,id'],
            'subscription_plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
            'duration_months' => ['required', 'integer', 'in:1,3,6,12,24,36'],
            'payment_mode' => ['nullable', 'in:manual_transfer,qris,payment_gateway'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $invoice = $this->generateInvoice(
            (int) $validated['tenant_id'],
            (int) $validated['subscription_plan_id'],
            (int) $validated['duration_months'],
            $validated['payment_mode'] ?? 'manual_transfer',
            null,
            $validated['notes'] ?? null
        );

        TenantAuditLogger::logPlatform(
            $request,
            (int) $validated['tenant_id'],
            'INVOICE_ISSUED',
            "Invoice langganan {$invoice->invoice_number} diterbitkan oleh Tim Platform (Durasi {$invoice->duration_months} bulan, Total Rp " . number_format((float) $invoice->total_payable, 0, ',', '.') . ").",
            'normal',
            'SaasInvoice',
            (int) $invoice->id
        );

        return ApiResponse::success($invoice, 'Invoice tagihan berhasil diterbitkan.', Response::HTTP_CREATED);
    }

    public function verifyInvoice(Request $request, int $id): JsonResponse
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $validated = $request->validate([
            'action' => ['required', 'in:approve,reject'],
            'rejection_reason' => ['nullable', 'string', 'max:500'],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'sender_bank' => ['nullable', 'string', 'max:80'],
            'payment_reference' => ['nullable', 'string', 'max:120'],
            'admin_notes' => ['nullable', 'string', 'max:500'],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:4096'],
        ]);

        $invoice = DB::table('saas_invoices')->where('id', $id)->first();
        if (!$invoice) {
            return ApiResponse::error(
                title: 'Invoice Tidak Ditemukan',
                message: "Invoice ID {$id} tidak ditemukan.",
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_INVOICE_NOT_FOUND'
            );
        }

        if ($validated['action'] === 'reject') {
            $reason = $validated['rejection_reason'] ?? 'Bukti pembayaran tidak valid / dana belum masuk.';
            DB::table('saas_invoices')->where('id', $id)->update([
                'status' => 'rejected',
                'rejection_reason' => $reason,
                'verified_by_user_id' => $request->user()->id,
                'updated_at' => now(),
            ]);

            TenantAuditLogger::logPlatform(
                $request,
                (int) $invoice->tenant_id,
                'INVOICE_PAYMENT_REJECTED',
                "Pembayaran invoice {$invoice->invoice_number} ditolak saat verifikasi: {$reason}",
                'important',
                'SaasInvoice',
                $id
            );

            return ApiResponse::success(['status' => 'rejected'], 'Pembayaran invoice ditolak.');
        }

        $finalSenderName = trim((string) ($validated['sender_name'] ?? $invoice->sender_name ?? ''));
        $finalSenderBank = trim((string) ($validated['sender_bank'] ?? $invoice->sender_bank ?? ''));

        if ($invoice->status !== 'pending_verification' && ($finalSenderName === '' || $finalSenderBank === '')) {
            return ApiResponse::error(
                title: 'Keterangan Pembayaran Wajib Diisi',
                message: 'Untuk melunasi invoice yang belum dikonfirmasi tenant, wajib mencantumkan Nama Pembayar dan Bank/Kanal Penerimaan sebagai bukti audit.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_VERIFICATION_DETAILS_REQUIRED'
            );
        }

        $proofPath = $invoice->proof_path;
        if ($request->hasFile('proof')) {
            $proofPath = $request->file('proof')->store("saas_proofs/tenant_{$invoice->tenant_id}", 'local');
        }

        $mergedNotes = trim((string) ($invoice->notes ?? ''));
        $adminNoteText = trim((string) ($validated['admin_notes'] ?? ''));
        if ($adminNoteText !== '') {
            $mergedNotes = ($mergedNotes !== '' ? $mergedNotes . "\n" : '') . "[Catatan Verifikasi]: {$adminNoteText}";
        }

        DB::table('saas_invoices')->where('id', $id)->update([
            'sender_name' => $finalSenderName !== '' ? $finalSenderName : $invoice->sender_name,
            'sender_bank' => $finalSenderBank !== '' ? $finalSenderBank : $invoice->sender_bank,
            'proof_path' => $proofPath,
            'notes' => $mergedNotes !== '' ? $mergedNotes : null,
            'rejection_reason' => null,
            'updated_at' => now(),
        ]);

        $invoice = DB::table('saas_invoices')->where('id', $id)->first();
        $gatewayRef = trim((string) ($validated['payment_reference'] ?? ''));

        $this->markInvoicePaidAndActivate($invoice, $request->user()->id, $gatewayRef !== '' ? $gatewayRef : null);

        return ApiResponse::success(['status' => 'paid'], 'Pembayaran diverifikasi & masa aktif tenant diperpanjang.');
    }

    public function showProof(Request $request, int $id)
    {
        if ($err = $this->ensureSuperAdmin($request)) {
            return $err;
        }

        $invoice = DB::table('saas_invoices')->where('id', $id)->first();
        if (!$invoice || !$invoice->proof_path || !Storage::disk('local')->exists($invoice->proof_path)) {
            abort(404, 'Bukti transfer tidak ditemukan.');
        }

        return Storage::disk('local')->response($invoice->proof_path);
    }

    // =========================================================================
    // TENANT-SIDE ENDPOINTS
    // =========================================================================

    public function tenantInvoices(Request $request): JsonResponse
    {
        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            return ApiResponse::error(
                title: 'Tenant Tidak Teridentifikasi',
                message: 'Akun Anda belum terhubung ke toko aktif.',
                statusCode: Response::HTTP_BAD_REQUEST,
                errorCode: 'ERR_TENANT_UNRESOLVED'
            );
        }

        $invoices = DB::table('saas_invoices as inv')
            ->join('subscription_plans as sp', 'sp.id', '=', 'inv.subscription_plan_id')
            ->where('inv.tenant_id', $tenantId)
            ->select('inv.*', 'sp.name as plan_name')
            ->orderByDesc('inv.id')
            ->limit(30)
            ->get();

        $cfg = $this->getPaymentConfig();
        $publicConfig = [
            'manual_transfer_enabled' => (bool) ($cfg['manual_transfer_enabled'] ?? true),
            'manual_banks' => $cfg['manual_banks'] ?? [],
            'qris_enabled' => (bool) ($cfg['qris_enabled'] ?? false),
            'qris_merchant_name' => $cfg['qris_merchant_name'] ?? 'PT SalamPOS Teknologi Indonesia',
            'qris_nmid' => $cfg['qris_nmid'] ?? '',
            'qris_notes' => $cfg['qris_notes'] ?? '',
            'has_qris_image' => (bool) ($cfg['has_qris_image'] ?? false),
            'qris_image_url' => $cfg['qris_image_url'] ?? null,
            'gateway_enabled' => (bool) ($cfg['gateway_enabled'] ?? false),
            'gateway_provider' => $cfg['gateway_provider'] ?? 'midtrans',
        ];

        return ApiResponse::success([
            'invoices' => $invoices,
            'payment_config' => $publicConfig,
            'addon_pricing' => $this->getAddonPricing(),
        ], 'Daftar tagihan langganan toko.');
    }

    public function tenantCreateInvoice(Request $request): JsonResponse
    {
        $userRole = strtolower((string) ($request->user()?->role ?? ''));
        if (!in_array($userRole, ['owner', 'admin', 'super_admin'], true)) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya Owner atau Admin Toko yang berhak menerbitkan invoice langganan.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_BILLING_ACTION'
            );
        }

        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            return ApiResponse::error(
                title: 'Tenant Tidak Teridentifikasi',
                message: 'Akun Anda belum terhubung ke toko aktif.',
                statusCode: Response::HTTP_BAD_REQUEST,
                errorCode: 'ERR_TENANT_UNRESOLVED'
            );
        }
        $validated = $request->validate([
            'subscription_plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
            'duration_months' => ['required', 'integer', 'in:1,3,6,12,24,36'],
            'payment_mode' => ['required', 'in:manual_transfer,qris,payment_gateway'],
            'payment_channel' => ['nullable', 'string', 'max:80'],
            'addon_branches' => ['nullable', 'integer', 'min:0', 'max:100'],
            'addon_cashiers' => ['nullable', 'integer', 'min:0', 'max:200'],
            'addon_product_packs' => ['nullable', 'integer', 'min:0', 'max:200'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $addons = [
            'addon_branches' => (int) ($validated['addon_branches'] ?? 0),
            'addon_cashiers' => (int) ($validated['addon_cashiers'] ?? 0),
            'addon_product_packs' => (int) ($validated['addon_product_packs'] ?? 0),
        ];

        $invoice = $this->generateInvoice(
            $tenantId,
            (int) $validated['subscription_plan_id'],
            (int) $validated['duration_months'],
            $validated['payment_mode'],
            $validated['payment_channel'] ?? null,
            $validated['notes'] ?? null,
            $addons
        );

        TenantAuditLogger::logPlatform(
            $request,
            $tenantId,
            'INVOICE_ISSUED',
            "Invoice langganan {$invoice->invoice_number} dibuat dari Pengaturan Toko (Durasi {$invoice->duration_months} bulan, Total Rp " . number_format((float) $invoice->total_payable, 0, ',', '.') . ").",
            'normal',
            'SaasInvoice',
            (int) $invoice->id
        );

        return ApiResponse::success($invoice, 'Invoice langganan berhasil diterbitkan.', Response::HTTP_CREATED);
    }

    public function tenantUploadProof(Request $request, int $id): JsonResponse
    {
        $userRole = strtolower((string) ($request->user()?->role ?? ''));
        if (!in_array($userRole, ['owner', 'admin', 'super_admin'], true)) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya Owner atau Admin Toko yang berhak mengunggah bukti pembayaran langganan.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_BILLING_ACTION'
            );
        }

        $tenantId = (int) ($request->user()?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0) {
            return ApiResponse::error(
                title: 'Tenant Tidak Teridentifikasi',
                message: 'Akun Anda belum terhubung ke toko aktif.',
                statusCode: Response::HTTP_BAD_REQUEST,
                errorCode: 'ERR_TENANT_UNRESOLVED'
            );
        }
        $invoice = DB::table('saas_invoices')->where('id', $id)->where('tenant_id', $tenantId)->first();

        if (!$invoice) {
            return ApiResponse::error(
                title: 'Invoice Tidak Ditemukan',
                message: 'Tagihan tidak ditemukan untuk toko Anda.',
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_INVOICE_NOT_FOUND'
            );
        }

        $validated = $request->validate([
            'sender_name' => ['required', 'string', 'max:120'],
            'sender_bank' => ['required', 'string', 'max:80'],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:4096'],
        ]);

        $proofPath = $invoice->proof_path;
        if ($request->hasFile('proof')) {
            $proofPath = $request->file('proof')->store("saas_proofs/tenant_{$tenantId}", 'local');
        }

        DB::table('saas_invoices')->where('id', $id)->update([
            'sender_name' => $validated['sender_name'],
            'sender_bank' => $validated['sender_bank'],
            'proof_path' => $proofPath,
            'status' => 'pending_verification',
            'rejection_reason' => null,
            'updated_at' => now(),
        ]);

        TenantAuditLogger::logPlatform(
            $request,
            $tenantId,
            'INVOICE_PROOF_SUBMITTED',
            "Konfirmasi pembayaran invoice {$invoice->invoice_number} dikirim oleh toko (Pengirim: {$validated['sender_name']} - {$validated['sender_bank']}).",
            'normal',
            'SaasInvoice',
            $id
        );

        return ApiResponse::success(['status' => 'pending_verification'], 'Konfirmasi transfer dikirim. Menunggu verifikasi Tim Finance.');
    }

    public function gatewayWebhook(Request $request, string $provider): JsonResponse
    {
        $cfg = $this->getPaymentConfig();
        $serverKey = trim((string) ($cfg['gateway_server_key'] ?: config('services.payment_gateway.webhook_secret', '')));
        if ($serverKey === '') {
            return ApiResponse::error(
                title: 'Signature Webhook Tidak Valid',
                message: 'Kunci verifikasi webhook payment gateway belum diatur.',
                statusCode: Response::HTTP_UNAUTHORIZED,
                errorCode: 'ERR_INVALID_WEBHOOK_SIGNATURE'
            );
        }

        $invoiceNumber = (string) ($request->input('order_id') ?? $request->input('external_id') ?? '');
        $txStatus = strtolower((string) ($request->input('transaction_status') ?? $request->input('status') ?? ''));
        $normalizedProvider = strtolower(trim($provider));

        // Verifikasi keaslian pengirim webhook sesuai provider
        $isValidSignature = false;
        if ($normalizedProvider === 'midtrans') {
            $signatureKey = (string) $request->input('signature_key', '');
            $statusCode = (string) $request->input('status_code', '');
            $grossAmount = (string) $request->input('gross_amount', '');
            if ($signatureKey !== '' && $statusCode !== '' && $grossAmount !== '') {
                $expected = hash('sha512', $invoiceNumber . $statusCode . $grossAmount . $serverKey);
                $isValidSignature = hash_equals($expected, $signatureKey);
            }
        }

        if (!$isValidSignature) {
            $callbackToken = (string) ($request->header('X-CALLBACK-TOKEN') ?? $request->header('X-Webhook-Secret') ?? '');
            if ($callbackToken !== '' && hash_equals($serverKey, $callbackToken)) {
                $isValidSignature = true;
            }
        }

        if (!$isValidSignature) {
            $hmacHeader = (string) ($request->header('X-Webhook-Signature') ?? '');
            if ($hmacHeader !== '') {
                $expectedHmac = hash_hmac('sha256', (string) $request->getContent(), $serverKey);
                $isValidSignature = hash_equals($expectedHmac, $hmacHeader);
            }
        }

        if (!$isValidSignature) {
            return ApiResponse::error(
                title: 'Signature Webhook Tidak Valid',
                message: 'Verifikasi keaslian pengirim webhook gagal.',
                statusCode: Response::HTTP_UNAUTHORIZED,
                errorCode: 'ERR_INVALID_WEBHOOK_SIGNATURE'
            );
        }

        if ($invoiceNumber === '') {
            return ApiResponse::error(
                title: 'Order ID Kosong',
                message: 'Payload webhook wajib menyertakan order_id atau external_id.',
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_INVALID_WEBHOOK_PAYLOAD'
            );
        }

        return DB::transaction(function () use ($request, $invoiceNumber, $txStatus, $provider) {
            $invoice = DB::table('saas_invoices')
                ->where('invoice_number', $invoiceNumber)
                ->lockForUpdate()
                ->first();

            if (!$invoice) {
                return ApiResponse::error(
                    title: 'Invoice Tidak Ditemukan',
                    message: 'Order ID tidak cocok dengan invoice mana pun.',
                    statusCode: Response::HTTP_NOT_FOUND,
                    errorCode: 'ERR_INVOICE_NOT_FOUND'
                );
            }

            if (in_array($invoice->status, ['cancelled', 'expired'], true)) {
                return ApiResponse::error(
                    title: 'Invoice Tidak Berlaku',
                    message: 'Invoice sudah kedaluwarsa atau dibatalkan.',
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_INVOICE_NOT_PAYABLE'
                );
            }

            // Idempotency: invoice yang sudah berstatus paid tidak boleh memperpanjang langganan ulang
            if ($invoice->status === 'paid') {
                return ApiResponse::success(
                    ['received' => true, 'already_paid' => true],
                    'Webhook idempotent: invoice sudah berstatus lunas.'
                );
            }

            $rawPaidAmount = $request->input('gross_amount') ?? $request->input('paid_amount') ?? $request->input('amount');
            if ($rawPaidAmount !== null && round((float) $rawPaidAmount) < round((float) $invoice->total_payable)) {
                return ApiResponse::error(
                    title: 'Nominal Pembayaran Kurang',
                    message: 'Nominal yang dibayarkan lebih kecil dari total tagihan invoice.',
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_AMOUNT_MISMATCH'
                );
            }

            if (in_array($txStatus, ['settlement', 'capture', 'paid', 'success'], true)) {
                $txRef = (string) ($request->input('transaction_id') ?? 'auto');
                $this->markInvoicePaidAndActivate($invoice, null, "{$provider}:{$txRef}");
            }

            return ApiResponse::success(['received' => true], 'Webhook diproses.');
        });
    }

    private function generateInvoice(
        int $tenantId,
        int $planId,
        int $months,
        string $paymentMode,
        ?string $paymentChannel,
        ?string $notes,
        array $addons = []
    ): object {
        $plan = DB::table('subscription_plans')->where('id', $planId)->firstOrFail();
        $ents = DB::table('plan_entitlements')
            ->where('subscription_plan_id', $planId)
            ->pluck('entitlement_value', 'entitlement_key');

        $planAmount = $this->calculateTierPrice((float) $plan->price_monthly, (float) $plan->price_yearly, $months, $ents['billing_tiers'] ?? null);
        $addonPricing = $this->getAddonPricing();
        $extraBranches = max(0, (int) ($addons['addon_branches'] ?? 0));
        $extraCashiers = max(0, (int) ($addons['addon_cashiers'] ?? 0));
        $extraProductPacks = max(0, (int) ($addons['addon_product_packs'] ?? 0));

        $addonMonthlyTotal = ($extraBranches * $addonPricing['branch_monthly'])
            + ($extraCashiers * $addonPricing['cashier_monthly'])
            + ($extraProductPacks * $addonPricing['product_500_monthly']);
        $addonAmount = round($addonMonthlyTotal * $months);

        $amount = $planAmount + $addonAmount;
        $uniqueCode = (in_array($paymentMode, ['manual_transfer', 'qris'], true) && $amount > 0) ? random_int(101, 499) : 0;
        $totalPayable = $amount + $uniqueCode;

        $addonPayload = ($extraBranches > 0 || $extraCashiers > 0 || $extraProductPacks > 0)
            ? json_encode([
                'addon_extra_branches' => $extraBranches,
                'addon_extra_cashiers' => $extraCashiers,
                'addon_extra_products' => $extraProductPacks * 500,
                'addon_amount' => $addonAmount,
            ])
            : null;

        $defaultChannel = match ($paymentMode) {
            'qris' => 'QRIS Statis',
            'payment_gateway' => 'Payment Gateway Otomatis',
            default => 'Transfer Bank Manual',
        };

        $invNumber = 'INV-SUB-' . now()->format('Ym') . '-' . strtoupper(substr(uniqid('', true), -5));
        $id = DB::table('saas_invoices')->insertGetId([
            'invoice_number' => $invNumber,
            'tenant_id' => $tenantId,
            'subscription_plan_id' => $planId,
            'duration_months' => $months,
            'amount' => $amount,
            'unique_code' => $uniqueCode,
            'total_payable' => $totalPayable,
            'payment_mode' => $paymentMode,
            'payment_channel' => $paymentChannel ?: $defaultChannel,
            'status' => 'unpaid',
            'due_date' => now()->addDays(3),
            'notes' => $notes,
            'addon_payload' => $addonPayload,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('saas_invoices')->where('id', $id)->first();
    }

    private function calculateTierPrice(float $priceMonthly, float $priceYearly, int $months, ?string $rawTiersJson): float
    {
        $normal = round($priceMonthly * $months);
        if ($months === 1) {
            return $normal;
        }

        $tiers = $rawTiersJson ? json_decode($rawTiersJson, true) : null;
        if (is_array($tiers)) {
            foreach ($tiers as $t) {
                $m = (int) ($t[0] ?? $t['months'] ?? 0);
                if ($m === $months) {
                    $type = isset($t[1]) ? ($t[1] === 'f' ? 'fixed_price' : 'percent') : ($t['discount_type'] ?? 'percent');
                    $val = (float) ($t[2] ?? $t['discount_value'] ?? 0);
                    if ($type === 'fixed_price') {
                        return $normal > 0 ? min($normal, round($val)) : round($val);
                    }
                    return round($normal * (1 - min(100, max(0, $val)) / 100));
                }
            }
        }

        $defaultPct = match ($months) {
            3 => 5,
            6 => 10,
            12 => ($priceMonthly > 0 && $priceYearly > 0 && $priceYearly < $priceMonthly * 12) ? null : 20,
            24 => 25,
            36 => 30,
            default => 0,
        };

        if ($months === 12 && $defaultPct === null) {
            return round($priceYearly);
        }

        return round($normal * (1 - ($defaultPct ?? 0) / 100));
    }

    private function markInvoicePaidAndActivate(object $invoice, ?int $verifiedByUserId, ?string $gatewayRef = null): void
    {
        DB::table('saas_invoices')->where('id', $invoice->id)->update([
            'status' => 'paid',
            'paid_at' => now(),
            'verified_by_user_id' => $verifiedByUserId,
            'gateway_reference' => $gatewayRef ?? $invoice->gateway_reference,
            'updated_at' => now(),
        ]);

        $sub = DB::table('tenant_subscriptions')->where('tenant_id', $invoice->tenant_id)->orderByDesc('id')->first();
        // Opsi A: Perpanjangan paket sama -> akumulasi dari end_date; Upgrade / ganti paket / trial -> mulai baru dari hari ini
        $isSameActivePlan = $sub
            && (int) $sub->subscription_plan_id === (int) $invoice->subscription_plan_id
            && $sub->status === 'active'
            && $sub->end_date
            && Carbon::parse($sub->end_date)->isFuture();

        $baseDate = $isSameActivePlan ? Carbon::parse($sub->end_date) : now();
        $newEndDate = $baseDate->copy()->addMonths((int) $invoice->duration_months);
        $cycle = (int) $invoice->duration_months >= 12 ? 'yearly' : 'monthly';

        if ($sub) {
            DB::table('tenant_subscriptions')->where('id', $sub->id)->update([
                'subscription_plan_id' => $invoice->subscription_plan_id,
                'billing_cycle' => $cycle,
                'status' => 'active',
                'end_date' => $newEndDate,
                'updated_at' => now(),
            ]);
        } else {
            DB::table('tenant_subscriptions')->insert([
                'tenant_id' => $invoice->tenant_id,
                'subscription_plan_id' => $invoice->subscription_plan_id,
                'start_date' => now(),
                'end_date' => $newEndDate,
                'billing_cycle' => $cycle,
                'status' => 'active',
                'auto_renew' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Terapkan Add-On kuota jika invoice menyertakan addon_payload
        if (!empty($invoice->addon_payload)) {
            $addons = json_decode((string) $invoice->addon_payload, true);
            if (is_array($addons)) {
                foreach (['addon_extra_branches', 'addon_extra_cashiers', 'addon_extra_products'] as $key) {
                    if (array_key_exists($key, $addons)) {
                        $val = max(0, (int) $addons[$key]);
                        $exists = DB::table('tenant_settings')
                            ->where('tenant_id', $invoice->tenant_id)
                            ->where('setting_key', $key)
                            ->exists();
                        if ($exists) {
                            DB::table('tenant_settings')
                                ->where('tenant_id', $invoice->tenant_id)
                                ->where('setting_key', $key)
                                ->update(['setting_value' => (string) $val, 'updated_at' => now()]);
                        } else {
                            DB::table('tenant_settings')->insert([
                                'tenant_id' => $invoice->tenant_id,
                                'setting_key' => $key,
                                'setting_value' => (string) $val,
                                'setting_type' => 'integer',
                                'is_encrypted' => false,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }
                }
            }
        }

        DB::table('tenants')->where('id', $invoice->tenant_id)->update([
            'status' => 'active',
            'updated_at' => now(),
        ]);

        $freshPaidInvoice = DB::table('saas_invoices')->where('id', $invoice->id)->first();
        if ($freshPaidInvoice) {
            PlatformFinanceController::recordInvoiceIncome($freshPaidInvoice, $verifiedByUserId);
        }

        try {
            DB::table('activity_logs')->insert([
                'tenant_id' => $invoice->tenant_id,
                'branch_id' => null,
                'user_id' => $verifiedByUserId,
                'module' => 'platform',
                'action' => 'INVOICE_PAID_VERIFIED',
                'description' => "Invoice {$invoice->invoice_number} lunas (Rp " . number_format((float) $invoice->total_payable, 0, ',', '.') . "), aktif s/d {$newEndDate->format('Y-m-d')}.",
                'subject_type' => 'SaasInvoice',
                'subject_id' => $invoice->id,
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // ignore logging failure
        }
    }
}
