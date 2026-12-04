<?php

namespace App\Modules\SaaS\Application\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ExperienceConfigurationService
{
    public const VALID_MODES = ['simple', 'business', 'professional'];

    public function __construct(
        protected TenantEntitlementService $entitlementService
    ) {
    }

    /**
     * Ambil mode pengalaman aktif tenant dari tenant_settings.
     * Tenant lama tanpa konfigurasi mendapatkan fallback default ('business').
     */
    public function getTenantMode(int $tenantId): string
    {
        $settingKey = (string) config('experience.setting_key', 'experience_settings');
        $defaultMode = (string) config('experience.default_mode', 'business');

        $row = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', $settingKey)
            ->first();

        if (!$row || empty($row->setting_value)) {
            return in_array($defaultMode, self::VALID_MODES, true) ? $defaultMode : 'business';
        }

        $decoded = json_decode((string) $row->setting_value, true);
        $mode = is_array($decoded) ? strtolower(trim((string) ($decoded['experience_mode'] ?? ''))) : '';

        if (!in_array($mode, self::VALID_MODES, true)) {
            return in_array($defaultMode, self::VALID_MODES, true) ? $defaultMode : 'business';
        }

        return $mode;
    }

    /**
     * Ambil metadata mentah pengaturan experience tenant (untuk audit & tampilan).
     */
    public function getTenantSettingMeta(int $tenantId): array
    {
        $settingKey = (string) config('experience.setting_key', 'experience_settings');
        $defaultMode = (string) config('experience.default_mode', 'business');

        $row = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', $settingKey)
            ->first();

        $decoded = $row && !empty($row->setting_value)
            ? json_decode((string) $row->setting_value, true)
            : null;

        $mode = is_array($decoded) ? strtolower(trim((string) ($decoded['experience_mode'] ?? ''))) : '';
        $isDefault = !in_array($mode, self::VALID_MODES, true);

        return [
            'experience_mode' => $isDefault ? $defaultMode : $mode,
            'is_default' => $isDefault,
            'version' => is_array($decoded) ? (int) ($decoded['version'] ?? config('experience.version', 1)) : (int) config('experience.version', 1),
            'updated_by' => is_array($decoded) ? ($decoded['updated_by'] ?? null) : null,
            'updated_at' => $row?->updated_at,
        ];
    }

    /**
     * Simpan perubahan mode pengalaman tenant ke tenant_settings.
     * Tidak mengubah subscription, entitlement, maupun data bisnis.
     */
    public function updateTenantMode(int $tenantId, string $mode, ?int $updatedBy = null): array
    {
        $normalized = strtolower(trim($mode));
        if (!in_array($normalized, self::VALID_MODES, true)) {
            throw new InvalidArgumentException("Experience mode tidak valid: {$mode}");
        }

        $previousMode = $this->getTenantMode($tenantId);
        $settingKey = (string) config('experience.setting_key', 'experience_settings');
        $now = now();

        $payload = [
            'experience_mode' => $normalized,
            'version' => (int) config('experience.version', 1),
            'updated_by' => $updatedBy,
            'updated_at' => $now->toIso8601String(),
        ];

        $existing = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', $settingKey)
            ->first();

        if ($existing) {
            DB::table('tenant_settings')
                ->where('id', $existing->id)
                ->update([
                    'setting_value' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'setting_type' => 'json',
                    'is_encrypted' => false,
                    'updated_at' => $now,
                ]);
        } else {
            DB::table('tenant_settings')->insert([
                'tenant_id' => $tenantId,
                'setting_key' => $settingKey,
                'setting_value' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'setting_type' => 'json',
                'is_encrypted' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return [
            'previous_mode' => $previousMode,
            'experience_mode' => $normalized,
            'changed' => $previousMode !== $normalized,
        ];
    }

    /**
     * Resolusi role efektif pengguna pada tenant/cabang aktif (selaras dengan AUTH-02 & AUTH-03).
     * Bila branchId tidak diberikan, hanya penugasan tingkat tenant (branch_id IS NULL) yang dihitung
     * agar role admin cabang tertentu tidak melebar ke seluruh tenant.
     */
    public function resolveEffectiveRole(User $user, int $tenantId, ?int $branchId = null): string
    {
        $globalRole = $this->normalizeRole((string) ($user->role ?? 'cashier'));
        if ($globalRole === 'super_admin') {
            return 'super_admin';
        }

        $isTenantOwner = DB::table('tenants')
            ->where('id', $tenantId)
            ->where('owner_user_id', $user->id)
            ->exists();

        if ($isTenantOwner) {
            return 'owner';
        }

        $hasTenantAssignments = DB::table('user_role_assignments')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->exists();

        if ($hasTenantAssignments) {
            $query = DB::table('user_role_assignments as ura')
                ->join('roles as r', 'r.id', '=', 'ura.role_id')
                ->where('ura.tenant_id', $tenantId)
                ->where('ura.user_id', $user->id);

            if ($branchId !== null && $branchId > 0) {
                $query->where(function ($sub) use ($branchId) {
                    $sub->whereNull('ura.branch_id')
                        ->orWhere('ura.branch_id', $branchId);
                });
            } else {
                $query->whereNull('ura.branch_id');
            }

            $roleNames = $query
                ->pluck('r.name')
                ->map(fn ($name) => $this->normalizeRole((string) $name))
                ->all();

            foreach (['owner', 'admin', 'supervisor', 'cashier'] as $priority) {
                if (in_array($priority, $roleNames, true)) {
                    return $priority;
                }
            }

            return 'cashier';
        }

        return $globalRole;
    }

    /**
     * Apakah user berhak mengubah Experience Mode tingkat tenant?
     * Wajib memiliki hak tingkat tenant (super_admin, owner resmi tenant, atau admin tingkat tenant
     * dengan branch_id IS NULL). Admin khusus 1 cabang (branch_id NOT NULL) TIDAK diizinkan.
     */
    public function canManageExperienceSettings(User $user, int $tenantId): bool
    {
        if (!$user->canAccessTenant($tenantId)) {
            return false;
        }

        $globalRole = $this->normalizeRole((string) ($user->role ?? 'cashier'));
        if ($globalRole === 'super_admin') {
            return true;
        }

        $isTenantOwner = DB::table('tenants')
            ->where('id', $tenantId)
            ->where('owner_user_id', $user->id)
            ->exists();

        if ($isTenantOwner) {
            return true;
        }

        $hasTenantAssignments = DB::table('user_role_assignments')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->exists();

        if ($hasTenantAssignments) {
            $tenantWideRoles = DB::table('user_role_assignments as ura')
                ->join('roles as r', 'r.id', '=', 'ura.role_id')
                ->where('ura.tenant_id', $tenantId)
                ->where('ura.user_id', $user->id)
                ->whereNull('ura.branch_id')
                ->pluck('r.name')
                ->map(fn ($name) => $this->normalizeRole((string) $name))
                ->all();

            return count(array_intersect($tenantWideRoles, ['owner', 'admin'])) > 0;
        }

        return in_array($globalRole, ['owner', 'admin'], true);
    }

    /**
     * Bangun konfigurasi Experience final untuk frontend berdasarkan:
     * 1. Tenant active mode
     * 2. Effective entitlements dari TenantEntitlementService
     * 3. Effective role pengguna pada tenant/cabang
     */
    public function buildConfiguration(int $tenantId, User $user, ?int $branchId = null): array
    {
        $meta = $this->getTenantSettingMeta($tenantId);
        $modeCode = $meta['experience_mode'];
        $modesConfig = (array) config('experience.modes', []);
        $profile = $modesConfig[$modeCode] ?? $modesConfig['business'];

        $entitlements = $this->entitlementService->getEffectiveEntitlements($tenantId);
        $modulesMap = (array) ($entitlements['modules'] ?? []);

        $effectiveRole = $this->resolveEffectiveRole($user, $tenantId, $branchId);
        $roleTabsMap = (array) config('experience.role_tabs', []);
        $allowedTabs = (array) ($roleTabsMap[$effectiveRole] ?? $roleTabsMap['cashier'] ?? []);

        $rawNav = (array) ($profile['navigation'] ?? []);
        usort($rawNav, static fn (array $a, array $b) => ($a['sort_order'] ?? 0) <=> ($b['sort_order'] ?? 0));

        $visibleNavigation = [];
        $hiddenByMode = [];

        foreach ($rawNav as $item) {
            $tabId = (string) ($item['id'] ?? '');
            if ($tabId === '') {
                continue;
            }

            // 1. Cek role permission (navigasi UI)
            $roleAllowed = in_array($tabId, $allowedTabs, true);
            if (!$roleAllowed) {
                continue;
            }

            // 2. Cek entitlement modul dari TenantEntitlementService
            $requiredEntitlement = $item['required_entitlement'] ?? null;
            $entitlementAllowed = $requiredEntitlement === null
                ? true
                : (bool) ($modulesMap[$requiredEntitlement] ?? false);

            if (!$entitlementAllowed) {
                continue;
            }

            // 3. Cek visibilitas mode pengalaman
            $modeVisible = (bool) ($item['visible'] ?? true);
            if (!$modeVisible) {
                $hiddenByMode[] = $tabId;
                continue;
            }

            $visibleNavigation[] = [
                'id' => $tabId,
                'code' => $tabId,
                'group' => (string) ($item['group'] ?? 'operasional'),
                'group_label' => (string) ($item['group_label'] ?? 'Operasional'),
                'label' => (string) ($item['label'] ?? $tabId),
                'short_label' => (string) ($item['short_label'] ?? $item['label'] ?? $tabId),
                'description' => (string) ($item['description'] ?? ''),
                'route' => (string) ($item['route'] ?? '#/' . str_replace('_', '-', $tabId)),
                'icon' => (string) ($item['icon'] ?? 'circle'),
                'sort_order' => (int) ($item['sort_order'] ?? 0),
                'visible' => true,
                'required_entitlement' => $requiredEntitlement,
            ];
        }

        // Bangun daftar 3 slot pendukung Mobile Bottom Nav (di luar tombol Kasir & Lainnya)
        $visibleIds = array_column($visibleNavigation, 'id');
        $preferredMap = (array) ($profile['mobile_preferred_tabs'] ?? []);
        $preferred = (array) ($preferredMap[$effectiveRole] ?? $preferredMap['default'] ?? ['dashboard', 'catalog', 'reports']);

        $mobilePrimaryTabs = [];
        foreach ($preferred as $candidateId) {
            if ($candidateId !== 'pos' && in_array($candidateId, $visibleIds, true) && !in_array($candidateId, $mobilePrimaryTabs, true)) {
                $mobilePrimaryTabs[] = $candidateId;
            }
            if (count($mobilePrimaryTabs) >= 3) {
                break;
            }
        }
        // Lengkapi jika kurang dari 3 slot dari menu lain yang terlihat (kecuali pos)
        if (count($mobilePrimaryTabs) < 3) {
            foreach ($visibleIds as $fallbackId) {
                if ($fallbackId !== 'pos' && !in_array($fallbackId, $mobilePrimaryTabs, true)) {
                    $mobilePrimaryTabs[] = $fallbackId;
                }
                if (count($mobilePrimaryTabs) >= 3) {
                    break;
                }
            }
        }

        // Filter widget dashboard sesuai entitlement modul terkait
        $dashboardConfig = (array) ($profile['dashboard'] ?? []);
        $rawWidgets = (array) ($dashboardConfig['widgets'] ?? []);
        $filteredWidgets = array_values(array_filter($rawWidgets, static function (string $widget) use ($modulesMap): bool {
            if ($widget === 'ar_ap_summary') {
                return (bool) ($modulesMap['finance_sak'] ?? false);
            }
            if ($widget === 'export_report' || $widget === 'daily_summary') {
                return (bool) ($modulesMap['reporting'] ?? true);
            }
            return true;
        }));

        $availableModes = [];
        foreach (self::VALID_MODES as $code) {
            if (!isset($modesConfig[$code])) {
                continue;
            }
            $m = $modesConfig[$code];
            $availableModes[] = [
                'code' => $m['code'],
                'name' => $m['name'],
                'tagline' => $m['tagline'] ?? '',
                'description' => $m['description'] ?? '',
                'highlights' => $m['highlights'] ?? [],
            ];
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->select('id', 'name', 'slug')->first();

        return [
            'tenant' => [
                'id' => $tenantId,
                'name' => $tenant?->name ?? 'SalamPOS Store',
                'slug' => $tenant?->slug ?? null,
            ],
            'experience' => [
                'mode' => $profile['code'],
                'name' => $profile['name'],
                'tagline' => $profile['tagline'] ?? '',
                'description' => $profile['description'] ?? '',
                'is_default' => $meta['is_default'],
                'version' => $meta['version'],
                'ui' => $profile['ui'] ?? [],
            ],
            'available_modes' => $availableModes,
            'navigation' => $visibleNavigation,
            'hidden_by_mode' => $hiddenByMode,
            'mobile_primary_tabs' => $mobilePrimaryTabs,
            'dashboard' => [
                'layout' => (string) ($dashboardConfig['layout'] ?? $profile['code']),
                'title' => (string) ($dashboardConfig['title'] ?? 'Beranda'),
                'subtitle' => (string) ($dashboardConfig['subtitle'] ?? ''),
                'widgets' => $filteredWidgets,
            ],
            'workflows' => (array) ($profile['workflows'] ?? []),
            'entitlements' => [
                'lifecycle_state' => $entitlements['lifecycle_state'] ?? 'active',
                'modules' => $modulesMap,
                'plan' => $entitlements['plan'] ?? null,
            ],
            'permissions' => [
                'effective_role' => $effectiveRole,
                'can_manage_experience' => $this->canManageExperienceSettings($user, $tenantId),
            ],
        ];
    }

    protected function normalizeRole(string $rawRole): string
    {
        $role = strtolower(trim($rawRole));

        return match ($role) {
            'super_admin', 'superadmin', 'platform_admin' => 'super_admin',
            'owner', 'pemilik' => 'owner',
            'admin', 'admin_toko', 'store_admin', 'manager' => 'admin',
            'supervisor', 'spv' => 'supervisor',
            default => 'cashier',
        };
    }
}
