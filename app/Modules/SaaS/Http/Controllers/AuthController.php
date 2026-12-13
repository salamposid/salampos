<?php

namespace App\Modules\SaaS\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Models\User;
use App\Modules\SaaS\Application\Services\ExperienceConfigurationService;
use App\Modules\SaaS\Application\Services\TenantAuditLogger;
use App\Modules\SaaS\Application\Services\TenantOnboardingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class AuthController
{
    /**
     * Pendaftaran Toko / Organisasi Baru (Tenant Self-Onboarding)
     * POST /api/v2/auth/register-tenant
     */
    public function registerTenant(Request $request, TenantOnboardingService $onboardingService): JsonResponse
    {
        $validated = $request->validate([
            'owner_name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => ['required', 'string', 'min:8'],
            'store_name' => ['required', 'string', 'max:150'],
            'business_type' => ['nullable', 'in:retail,fnb,pharmacy,wholesale'],
            'city' => ['nullable', 'string', 'max:100'],
            'experience_mode' => ['nullable', 'string', Rule::in(ExperienceConfigurationService::VALID_MODES)],
            'plan_code' => ['nullable', 'string', 'max:50'],
            'device_identifier' => ['nullable', 'string', 'max:100'],
        ]);

        $provisioned = $onboardingService->registerTenant($validated);
        /** @var User $owner */
        $owner = $provisioned['user'];
        $tenant = $provisioned['tenant'];
        $branch = $provisioned['branch'];
        $subscription = $provisioned['subscription'];

        $deviceIdentifier = $validated['device_identifier']
            ?? $request->header('X-Device-ID')
            ?? ('device_' . $owner->id . '_' . $branch->id);

        $tokenAbilities = [
            "tenant:{$tenant->id}",
            "branch:{$branch->id}",
            'role:owner',
        ];

        $tokenResult = $owner->createToken($deviceIdentifier, $tokenAbilities);

        return ApiResponse::success([
            'token' => $tokenResult->plainTextToken,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
                'phone' => $owner->phone,
                'role' => 'owner',
            ],
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'business_code' => $tenant->business_code,
                'currency' => $tenant->currency,
            ],
            'branch' => [
                'id' => $branch->id,
                'name' => $branch->name,
                'branch_code' => $branch->branch_code,
            ],
            'subscription' => [
                'status' => $subscription->status,
                'end_date' => $subscription->end_date,
            ],
            'business_type' => $provisioned['business_type'],
            'experience_mode' => $provisioned['experience_mode'],
            'role' => 'owner',
            'roles' => ['owner'],
            'abilities' => $tokenAbilities,
            'device_identifier' => $deviceIdentifier,
        ], 'Pendaftaran toko berhasil. Selamat datang di SalamPOS!', Response::HTTP_CREATED);
    }

    /**
     * Otentikasi Multi-Tenant dengan Laravel Sanctum
     * POST /api/v2/auth/login
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'branch_id' => ['nullable', 'integer'],
            'tenant_id' => ['nullable'],
            'device_identifier' => ['nullable', 'string', 'max:100'],
        ]);

        // 1. Validasi kredensial pengguna global (tabel users)
        $user = User::where('email', $validated['email'])->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            return ApiResponse::error(
                title: 'Kredensial Tidak Valid',
                message: 'Email atau kata sandi yang Anda masukkan tidak sesuai.',
                statusCode: Response::HTTP_UNAUTHORIZED,
                errorCode: 'ERR_INVALID_CREDENTIALS'
            );
        }

        if ($user->status !== 'active') {
            return ApiResponse::error(
                title: 'Akun Pengguna Tidak Aktif',
                message: 'Akun Anda sedang dinonaktifkan atau ditangguhkan.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_USER_INACTIVE'
            );
        }

        // 1b. Jalur khusus Tim Internal Platform (tidak terikat pada satu tenant/cabang)
        if (in_array($user->role, ['super_admin', 'platform_finance', 'platform_support'], true)) {
            $platformRole = (string) $user->role;
            $deviceIdentifier = $validated['device_identifier']
                ?? $request->header('X-Device-ID')
                ?? ('platform_' . $platformRole . '_' . $user->id);

            $tokenAbilities = $platformRole === 'super_admin'
                ? ['platform:admin', 'role:super_admin']
                : ["platform:{$platformRole}", "role:{$platformRole}"];
            $user->tokens()->where('name', $deviceIdentifier)->delete();
            $tokenResult = $user->createToken($deviceIdentifier, $tokenAbilities);

            $user->update(['last_login_at' => now()]);

            return ApiResponse::success([
                'token' => $tokenResult->plainTextToken,
                'token_type' => 'Bearer',
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'role' => $platformRole,
                ],
                'tenant' => null,
                'branch' => null,
                'role' => $platformRole,
                'roles' => [$platformRole],
                'abilities' => $tokenAbilities,
                'device_identifier' => $deviceIdentifier,
            ], 'Login Tim Platform berhasil.');
        }

        // 2. Resolusi Tenant aktif
        $tenantIdentifier = $validated['tenant_id'] ?? $request->header('X-Tenant-ID');

        $tenantQuery = DB::table('tenants')
            ->join('tenant_users', 'tenants.id', '=', 'tenant_users.tenant_id')
            ->where('tenant_users.user_id', $user->id)
            ->where('tenant_users.membership_status', 'active')
            ->where('tenants.status', 'active');

        if ($tenantIdentifier) {
            $tenantQuery->where(function ($q) use ($tenantIdentifier) {
                if (is_numeric($tenantIdentifier)) {
                    $q->where('tenants.id', (int) $tenantIdentifier);
                }
                $q->orWhere('tenants.slug', $tenantIdentifier);
            });
            $tenant = $tenantQuery->select('tenants.*')->first();
        } else {
            // AUTH-05: Bila user memiliki >1 tenant aktif tanpa tenant_id eksplisit, minta pemilihan tenant (jangan asal ambil baris pertama)
            $availableTenants = $tenantQuery->orderBy('tenants.id')->select('tenants.*')->get();
            if ($availableTenants->count() > 1) {
                return ApiResponse::error(
                    title: 'Pilih Toko Tujuan',
                    message: 'Akun Anda terdaftar di beberapa toko. Sertakan tenant_id untuk memilih toko yang ingin dimasuki.',
                    statusCode: Response::HTTP_CONFLICT,
                    errorCode: 'ERR_TENANT_SELECTION_REQUIRED',
                    errors: [
                        'tenants' => $availableTenants->map(fn ($t) => [
                            'id' => (int) $t->id,
                            'name' => $t->name,
                            'slug' => $t->slug,
                        ])->values()->all(),
                    ]
                );
            }
            $tenant = $availableTenants->first();
        }

        if (!$tenant) {
            return ApiResponse::error(
                title: 'Akses Tenant Ditolak',
                message: 'Pengguna tidak terdaftar atau tidak memiliki akses aktif pada tenant ini.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_TENANT_ACCESS_DENIED'
            );
        }

        // 3. Resolusi Cabang (Branch)
        $branchId = $validated['branch_id'] ?? $request->header('X-Branch-ID');

        $branchQuery = DB::table('branches')
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active');

        // Jika bukan owner/super_admin pada tenant aktif, wajib memiliki penugasan cabang di user_branch_access (default-deny).
        $isOwner = strtolower((string) $user->role) === 'super_admin'
            || ((int) $tenant->owner_user_id === (int) $user->id)
            || DB::table('user_role_assignments as ura')
                ->join('roles as r', 'r.id', '=', 'ura.role_id')
                ->where('ura.tenant_id', $tenant->id)
                ->where('ura.user_id', $user->id)
                ->whereRaw("LOWER(r.name) = 'owner'")
                ->exists();

        if (!$isOwner) {
            $branchQuery->whereExists(function ($query) use ($user, $tenant) {
                $query->select(DB::raw(1))
                    ->from('user_branch_access')
                    ->whereColumn('user_branch_access.branch_id', 'branches.id')
                    ->where('user_branch_access.user_id', $user->id)
                    ->where('user_branch_access.tenant_id', $tenant->id);
            });
        }

        if ($branchId) {
            $branchQuery->where('branches.id', (int) $branchId);
        } else {
            $branchQuery->orderByDesc('is_main_branch')->orderBy('id');
        }

        $branch = $branchQuery->first();

        if (!$branch) {
            return ApiResponse::error(
                title: 'Akses Cabang Ditolak',
                message: 'Anda tidak memiliki hak akses aktif pada cabang yang dipilih.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_BRANCH_ACCESS_DENIED'
            );
        }

        // 4. Resolusi Peran (Role) & Permissions
        $roles = DB::table('user_role_assignments')
            ->join('roles', 'user_role_assignments.role_id', '=', 'roles.id')
            ->where('user_role_assignments.tenant_id', $tenant->id)
            ->where('user_role_assignments.user_id', $user->id)
            ->where(function ($q) use ($branch) {
                $q->whereNull('user_role_assignments.branch_id')
                    ->orWhere('user_role_assignments.branch_id', $branch->id);
            })
            ->pluck('roles.name')
            ->toArray();

        $fallbackRole = in_array($user->role, ['owner', 'admin', 'supervisor', 'cashier'], true)
            ? (string) $user->role
            : 'cashier';
        $primaryRole = !empty($roles) ? $roles[0] : ($isOwner ? 'owner' : $fallbackRole);

        // 5. Terbitkan Token Sanctum dengan scoped abilities
        $deviceIdentifier = $validated['device_identifier']
            ?? $request->header('X-Device-ID')
            ?? ('device_' . $user->id . '_' . $branch->id);

        $tokenAbilities = [
            "tenant:{$tenant->id}",
            "branch:{$branch->id}",
            "role:{$primaryRole}",
        ];

        // Hapus token lama untuk perangkat yang sama jika ada
        $user->tokens()->where('name', $deviceIdentifier)->delete();

        $tokenResult = $user->createToken($deviceIdentifier, $tokenAbilities);

        // Update waktu login terakhir
        $user->update(['last_login_at' => now()]);

        TenantAuditLogger::logInternal(
            $request,
            (int) $tenant->id,
            'auth',
            'USER_LOGIN',
            "Pengguna \"{$user->name}\" ({$primaryRole}) berhasil login pada cabang \"{$branch->name}\".",
            'normal',
            'User',
            (int) $user->id,
            [],
            [],
            (int) $branch->id
        );

        return ApiResponse::success([
            'token' => $tokenResult->plainTextToken,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar_url' => $user->resolveAvatarUrl($request->getBaseUrl()),
                'role' => $primaryRole,
            ],
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'business_code' => $tenant->business_code,
                'currency' => $tenant->currency,
            ],
            'branch' => [
                'id' => $branch->id,
                'name' => $branch->name,
                'branch_code' => $branch->branch_code ?? null,
            ],
            'role' => $primaryRole,
            'roles' => $roles,
            'abilities' => $tokenAbilities,
            'device_identifier' => $deviceIdentifier,
        ], 'Login berhasil.');
    }

    /**
     * Info profil pengguna aktif
     * GET /api/v2/auth/me
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $token = $user->currentAccessToken();

        return ApiResponse::success([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar_url' => $user->resolveAvatarUrl($request->getBaseUrl()),
                'role' => $user->role,
                'status' => $user->status,
                'last_login_at' => $user->last_login_at,
            ],
            'token_abilities' => $token ? $token->abilities : [],
        ], 'Profil pengguna aktif.');
    }

    /**
     * Perbarui profil pengguna aktif (nama, nomor HP, dan opsional kata sandi)
     * PUT /api/v2/auth/me
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'current_password' => ['nullable', 'string'],
            'new_password' => ['nullable', 'string', 'min:8', 'max:64', 'confirmed'],
        ]);

        $wantsPasswordChange = !empty($validated['new_password']);
        if ($wantsPasswordChange) {
            if (empty($validated['current_password']) || !Hash::check((string) $validated['current_password'], (string) $user->password)) {
                return ApiResponse::error(
                    title: 'Kata Sandi Lama Tidak Sesuai',
                    message: 'Kata sandi saat ini tidak sesuai.',
                    statusCode: 422,
                    errorCode: 'ERR_INVALID_CURRENT_PASSWORD'
                );
            }
            $user->password = Hash::make((string) $validated['new_password']);
        }

        $user->name = trim($validated['name']);
        $user->phone = isset($validated['phone']) && trim((string) $validated['phone']) !== ''
            ? trim((string) $validated['phone'])
            : null;
        $user->save();

        if ($wantsPasswordChange) {
            $currentTokenId = $user->currentAccessToken()?->id;
            $tokensQuery = $user->tokens();
            if ($currentTokenId) {
                $tokensQuery->where('id', '!=', $currentTokenId);
            }
            $tokensQuery->delete();
        }

        return ApiResponse::success([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar_url' => $user->resolveAvatarUrl($request->getBaseUrl()),
                'role' => $user->role,
                'status' => $user->status,
                'last_login_at' => $user->last_login_at,
            ],
        ], 'Profil akun berhasil diperbarui.');
    }

    /**
     * Unggah / perbarui foto profil pengguna aktif
     * POST /api/v2/auth/me/avatar
     */
    public function uploadAvatar(Request $request): JsonResponse
    {
        $user = $request->user();

        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpeg,png,webp', 'max:2048'],
        ]);

        $oldPath = $user->avatar_path;
        $newPath = $request->file('avatar')->store("users/{$user->id}/avatar", 'public');

        $user->avatar_path = $newPath;
        $user->save();

        if ($oldPath && $oldPath !== $newPath && !str_starts_with((string) $oldPath, 'http')) {
            Storage::disk('public')->delete((string) $oldPath);
        }

        return ApiResponse::success([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar_url' => $user->resolveAvatarUrl($request->getBaseUrl()),
                'role' => $user->role,
                'status' => $user->status,
                'last_login_at' => $user->last_login_at,
            ],
            'avatar_url' => $user->resolveAvatarUrl($request->getBaseUrl()),
        ], 'Foto profil berhasil diperbarui.');
    }

    /**
     * Sajikan foto profil pengguna
     * GET /api/v2/auth/avatar/{id}
     */
    public function showAvatar(Request $request, int $id)
    {
        $hasValidSignature = $request->hasValidSignature(false);
        $authUser = auth('sanctum')->user();

        if (!$hasValidSignature) {
            if (!$authUser instanceof User) {
                abort(403, 'Akses avatar memerlukan otentikasi atau tautan bertanda tangan.');
            }
            $isSelfOrSuper = (int) $authUser->id === $id || strtolower((string) $authUser->role) === 'super_admin';
            $sharesTenant = $isSelfOrSuper || DB::table('tenant_users as a')
                ->join('tenant_users as b', 'a.tenant_id', '=', 'b.tenant_id')
                ->where('a.user_id', $authUser->id)
                ->where('b.user_id', $id)
                ->where('a.membership_status', 'active')
                ->where('b.membership_status', 'active')
                ->exists();
            if (!$sharesTenant) {
                abort(403, 'Anda tidak memiliki akses ke avatar pengguna ini.');
            }
        }

        $user = User::find($id);
        if (!$user || !$user->avatar_path || !Storage::disk('public')->exists((string) $user->avatar_path)) {
            abort(404);
        }

        return Storage::disk('public')->response((string) $user->avatar_path, null, [
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /**
     * Logout / cabut token perangkat saat ini
     * POST /api/v2/auth/logout
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return ApiResponse::success(null, 'Berhasil keluar (logout).');
    }

    /**
     * Terbitkan tiket satu kali pakai untuk perpindahan aman dari console.* ke app.* (Impersonate / Buka Toko)
     * POST /api/v2/auth/impersonate-ticket
     */
    public function createImpersonateTicket(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || strtolower((string) $user->role) !== 'super_admin') {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya Super Admin yang dapat membuat tiket masuk ke aplikasi toko.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN'
            );
        }

        $validated = $request->validate([
            'tenant' => ['nullable', 'array'],
            'tenant.id' => ['nullable', 'integer'],
            'tenant.slug' => ['nullable', 'string', 'max:100'],
            'tenant.name' => ['nullable', 'string', 'max:150'],
            'tenant.business_code' => ['nullable', 'string', 'max:50'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $reasonText = trim((string) ($validated['reason'] ?? ''));

        $ticket = Str::random(48);
        Cache::put("salampos:impersonate_ticket:{$ticket}", [
            'user_id' => $user->id,
            'tenant' => $validated['tenant'] ?? null,
        ], now()->addSeconds(90));

        if (!empty($validated['tenant']['id'])) {
            TenantAuditLogger::logPlatform(
                $request,
                (int) $validated['tenant']['id'],
                'SUPPORT_IMPERSONATION_STARTED',
                "Sesi Bantuan Teknis SalamPOS dibuka oleh {$user->name} melalui tiket akses aman."
                    . ($reasonText !== '' ? " Keperluan: {$reasonText}." : ''),
                'normal',
                'Tenant',
                (int) $validated['tenant']['id'],
                ['support_mode' => true, 'reason' => $reasonText !== '' ? $reasonText : null]
            );
        }

        return ApiResponse::success([
            'ticket' => $ticket,
            'expires_in' => 90,
        ], 'Tiket akses aplikasi toko berhasil dibuat.');
    }

    /**
     * Tukar tiket impersonasi satu kali pakai menjadi token sesi pada origin app.*
     * POST /api/v2/auth/exchange-impersonate-ticket
     */
    public function exchangeImpersonateTicket(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ticket' => ['required', 'string', 'min:16', 'max:100'],
        ]);

        $payload = Cache::pull("salampos:impersonate_ticket:{$validated['ticket']}");
        if (!is_array($payload) || empty($payload['user_id'])) {
            return ApiResponse::error(
                title: 'Tiket Tidak Valid atau Kedaluwarsa',
                message: 'Tiket akses aplikasi toko tidak ditemukan atau sudah digunakan.',
                statusCode: Response::HTTP_UNAUTHORIZED,
                errorCode: 'ERR_INVALID_IMPERSONATE_TICKET'
            );
        }

        $user = User::find((int) $payload['user_id']);
        if (!$user || $user->status !== 'active' || strtolower((string) $user->role) !== 'super_admin') {
            return ApiResponse::error(
                title: 'Otorisasi Gagal',
                message: 'Akun Super Admin tidak aktif atau tidak berwenang.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN'
            );
        }

        $deviceIdentifier = 'impersonate_app_' . $user->id;
        $tokenAbilities = ['platform:admin', 'role:super_admin'];
        $user->tokens()->where('name', $deviceIdentifier)->delete();
        $tokenResult = $user->createToken($deviceIdentifier, $tokenAbilities);

        return ApiResponse::success([
            'token' => $tokenResult->plainTextToken,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => 'super_admin',
            ],
            'role' => 'super_admin',
            'roles' => ['super_admin'],
            'impersonated_tenant' => $payload['tenant'] ?? null,
        ], 'Sesi support aplikasi toko berhasil diaktifkan.');
    }
}
