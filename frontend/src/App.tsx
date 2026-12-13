import React, { useState, useEffect, useCallback, useMemo, Suspense, lazy } from 'react';
import { catalogService } from './services/api/catalogService';
import { storeSettingsService } from './services/api/storeSettingsService';
import { PaymentModal } from './features/sales/PaymentModal';
import { ReceiptModal } from './features/sales/ReceiptModal';
import { ShiftModal } from './features/sales/ShiftModal';
import { LoginModal } from './features/auth/LoginModal';
import { ForgotPasswordModal } from './features/auth/ForgotPasswordModal';
import { NewTenantOnboardingModal } from './features/auth/NewTenantOnboardingModal';
import type { ReportCenterNavigationTarget } from './features/reporting/ReportCenterScreen';

const PosCashierScreen = lazy(() =>
  import('./features/sales/PosCashierScreen').then((m) => ({ default: m.PosCashierScreen }))
);
const SalesHistoryScreen = lazy(() =>
  import('./features/sales/SalesHistoryScreen').then((m) => ({ default: m.SalesHistoryScreen }))
);
const ExecutiveDashboardScreen = lazy(() =>
  import('./features/reporting/ExecutiveDashboardScreen').then((m) => ({ default: m.ExecutiveDashboardScreen }))
);
const CatalogManagementScreen = lazy(() =>
  import('./features/catalog/CatalogManagementScreen').then((m) => ({ default: m.CatalogManagementScreen }))
);
const InventoryScreen = lazy(() =>
  import('./features/inventory/InventoryScreen').then((m) => ({ default: m.InventoryScreen }))
);
const FinanceAccountingScreen = lazy(() =>
  import('./features/finance/FinanceAccountingScreen').then((m) => ({ default: m.FinanceAccountingScreen }))
);
const CustomerCrmScreen = lazy(() =>
  import('./features/crm/CustomerCrmScreen').then((m) => ({ default: m.CustomerCrmScreen }))
);
const PublicResellerRegisterPage = lazy(() =>
  import('./features/crm/PublicResellerRegisterPage').then((m) => ({ default: m.PublicResellerRegisterPage }))
);
const ProcurementScreen = lazy(() =>
  import('./features/procurement/ProcurementScreen').then((m) => ({ default: m.ProcurementScreen }))
);
const OmnichannelScreen = lazy(() =>
  import('./features/omnichannel/OmnichannelScreen').then((m) => ({ default: m.OmnichannelScreen }))
);
const PublicStorefrontPage = lazy(() =>
  import('./features/omnichannel/PublicStorefrontPage').then((m) => ({ default: m.PublicStorefrontPage }))
);
const DeviceSettingsScreen = lazy(() =>
  import('./features/settings/DeviceSettingsScreen').then((m) => ({ default: m.DeviceSettingsScreen }))
);
const MyPreferencesScreen = lazy(() =>
  import('./features/settings/MyPreferencesScreen').then((m) => ({ default: m.MyPreferencesScreen }))
);
const StoreSettingsScreen = lazy(() =>
  import('./features/settings/StoreSettingsScreen').then((m) => ({ default: m.StoreSettingsScreen }))
);
const TenantAuditScreen = lazy(() =>
  import('./features/settings/TenantAuditScreen').then((m) => ({ default: m.TenantAuditScreen }))
);
const TenantSupportTicketsScreen = lazy(() =>
  import('./features/saas/TenantSupportTicketsScreen').then((m) => ({ default: m.TenantSupportTicketsScreen }))
);
const ReportCenterScreen = lazy(() =>
  import('./features/reporting/ReportCenterScreen').then((m) => ({ default: m.ReportCenterScreen }))
);

// Navigation & Layout Components
import { BusinessSidebar } from './components/navigation/BusinessSidebar';
import { BusinessHeader } from './components/navigation/BusinessHeader';
import { MobileBottomNavigation } from './components/navigation/MobileBottomNavigation';
import { useDeviceMode } from './hooks/useDeviceMode';
import { initCapacitorBridge, setNativeStatusBarTheme } from './utils/capacitorBridge';

const IonicShell = lazy(() =>
  import('./components/ionic/IonicShell').then((mod) => ({ default: mod.IonicShell }))
);
const IonicPosCashier = lazy(() =>
  import('./features/sales/ionic/IonicPosCashier').then((mod) => ({ default: mod.IonicPosCashier }))
);
const IonicDashboardView = lazy(() =>
  import('./features/reporting/ionic/IonicDashboardView').then((mod) => ({
    default: mod.IonicDashboardView,
  }))
);
const IonicCatalogView = lazy(() =>
  import('./features/catalog/ionic/IonicCatalogView').then((mod) => ({
    default: mod.IonicCatalogView,
  }))
);
const IonicSalesHistoryView = lazy(() =>
  import('./features/sales/ionic/IonicSalesHistoryView').then((mod) => ({
    default: mod.IonicSalesHistoryView,
  }))
);
const IonicReportView = lazy(() =>
  import('./features/reporting/ionic/IonicReportView').then((mod) => ({
    default: mod.IonicReportView,
  }))
);
const IonicInventoryView = lazy(() =>
  import('./features/inventory/ionic/IonicInventoryView').then((mod) => ({
    default: mod.IonicInventoryView,
  }))
);
const IonicCustomerCrmView = lazy(() =>
  import('./features/crm/ionic/IonicCustomerCrmView').then((mod) => ({
    default: mod.IonicCustomerCrmView,
  }))
);
const IonicProcurementView = lazy(() =>
  import('./features/procurement/ionic/IonicProcurementView').then((mod) => ({
    default: mod.IonicProcurementView,
  }))
);
const IonicOmnichannelView = lazy(() =>
  import('./features/omnichannel/ionic/IonicOmnichannelView').then((mod) => ({
    default: mod.IonicOmnichannelView,
  }))
);
import { CommandPaletteModal } from './components/navigation/CommandPaletteModal';
import { SupportModeBanner } from './components/layout/SupportModeBanner';
import { SubscriptionBanner } from './components/layout/SubscriptionBanner';
import { OfflineBanner } from './components/feedback/OfflineBanner';
import { SwUpdateBanner } from './components/common/SwUpdateBanner';

// Platform Super Admin Console Components (Lazy-loaded so Tenant/POS bundles stay lean)
const PlatformAdminLayout = lazy(() =>
  import('./features/platform/PlatformAdminLayout').then((m) => ({ default: m.PlatformAdminLayout }))
);
const PlatformDashboardScreen = lazy(() =>
  import('./features/platform/PlatformDashboardScreen').then((m) => ({ default: m.PlatformDashboardScreen }))
);
const TenantDirectoryScreen = lazy(() =>
  import('./features/platform/TenantDirectoryScreen').then((m) => ({ default: m.TenantDirectoryScreen }))
);
const PlatformCatalogScreen = lazy(() =>
  import('./features/platform/PlatformCatalogScreen').then((m) => ({ default: m.PlatformCatalogScreen }))
);
const PlatformSubscriptionsScreen = lazy(() =>
  import('./features/platform/PlatformSubscriptionsScreen').then((m) => ({ default: m.PlatformSubscriptionsScreen }))
);
const PlatformEntitlementInspectorScreen = lazy(() =>
  import('./features/platform/PlatformEntitlementInspectorScreen').then((m) => ({
    default: m.PlatformEntitlementInspectorScreen,
  }))
);
const PlatformBillingScreen = lazy(() =>
  import('./features/platform/PlatformBillingScreen').then((m) => ({ default: m.PlatformBillingScreen }))
);
const PlatformFinanceScreen = lazy(() =>
  import('./features/platform/PlatformFinanceScreen').then((m) => ({ default: m.PlatformFinanceScreen }))
);
const PlatformAnnouncementsScreen = lazy(() =>
  import('./features/platform/PlatformAnnouncementsScreen').then((m) => ({ default: m.PlatformAnnouncementsScreen }))
);
const PlatformNotificationsScreen = lazy(() =>
  import('./features/platform/PlatformNotificationsScreen').then((m) => ({ default: m.PlatformNotificationsScreen }))
);
const PlatformAuditTrailScreen = lazy(() =>
  import('./features/platform/PlatformAuditTrailScreen').then((m) => ({ default: m.PlatformAuditTrailScreen }))
);
const PlatformLandingPageScreen = lazy(() =>
  import('./features/platform/PlatformLandingPageScreen').then((m) => ({ default: m.PlatformLandingPageScreen }))
);
const PlatformStoreTemplatesScreen = lazy(() =>
  import('./features/platform/PlatformStoreTemplatesScreen').then((m) => ({
    default: m.PlatformStoreTemplatesScreen,
  }))
);
const PlatformRetentionScreen = lazy(() =>
  import('./features/platform/PlatformRetentionScreen').then((m) => ({ default: m.PlatformRetentionScreen }))
);
const PlatformTicketsScreen = lazy(() =>
  import('./features/platform/PlatformTicketsScreen').then((m) => ({ default: m.PlatformTicketsScreen }))
);
const PlatformTeamScreen = lazy(() =>
  import('./features/platform/PlatformTeamScreen').then((m) => ({ default: m.PlatformTeamScreen }))
);
const PlatformUsersScreen = lazy(() =>
  import('./features/platform/PlatformUsersScreen').then((m) => ({ default: m.PlatformUsersScreen }))
);
const PlatformBackupScreen = lazy(() =>
  import('./features/platform/PlatformBackupScreen').then((m) => ({ default: m.PlatformBackupScreen }))
);
const PlatformHealthScreen = lazy(() =>
  import('./features/platform/PlatformHealthScreen').then((m) => ({ default: m.PlatformHealthScreen }))
);
const PlatformNotesScreen = lazy(() =>
  import('./features/platform/PlatformNotesScreen').then((m) => ({ default: m.PlatformNotesScreen }))
);
const PlatformDemoEnvironmentScreen = lazy(() =>
  import('./features/platform/PlatformDemoEnvironmentScreen').then((m) => ({
    default: m.PlatformDemoEnvironmentScreen,
  }))
);

import { usePosStore } from './stores/usePosStore';
import { resolveTenantIdFromUser } from './stores/posPersistence';
import { usePlatformStore, type PlatformTabType } from './stores/usePlatformStore';
import { useExperienceStore } from './stores/useExperienceStore';
import {
  getEntitledBusinessTabIds,
  getUnifiedNavigationItems,
  resolveUnifiedTabTitle,
} from './components/navigation/navigationConfig';
import { posService } from './services/api/posService';
import { apiClient } from './services/api/apiClient';
import { ToastProvider } from './components/ui';
import {
  getEcosystemInfo,
  getTokenStorageKey,
  getUserStorageKey,
} from './utils/ecosystem';
import {
  parseHashRoute,
  setHashRoute,
  canAccessBusinessTab,
  canAccessPlatformTab,
  isPlatformRole,
  normalizeUserRole,
} from './utils/navigation';

export type BusinessTab =
  | 'pos'
  | 'sales_history'
  | 'omnichannel'
  | 'dashboard'
  | 'reports'
  | 'catalog'
  | 'inventory'
  | 'procurement'
  | 'finance'
  | 'crm'
  | 'store_settings'
  | 'audit_logs'
  | 'support_tickets'
  | 'devices'
  | 'preferences';

export const App: React.FC = () => {
  const { appContext, activePlatformTab, impersonatedTenant, demoSession, setAppContext, setActivePlatformTab } =
    usePlatformStore();
  const [activeTab, setActiveTabState] = useState<BusinessTab>('pos');

  // Command Palette State (Ctrl + K)
  const [isCommandPaletteOpen, setIsCommandPaletteOpen] = useState(false);
  const [reportNavTarget, setReportNavTarget] = useState<ReportCenterNavigationTarget | null>(null);

  // Auth Modals State
  const [isLoginModalOpen, setIsLoginModalOpen] = useState(false);
  const [isForgotPasswordOpen, setIsForgotPasswordOpen] = useState(false);
  const [isOnboardingOpen, setIsOnboardingOpen] = useState(false);

  const [currentUser, setCurrentUser] = useState<any>(null);
  const [isAuthChecked, setIsAuthChecked] = useState(false);
  const { setActiveShift } = usePosStore();
  const { isDesktop } = useDeviceMode();

  useEffect(() => {
    setNativeStatusBarTheme(Boolean(currentUser));
  }, [currentUser]);

  useEffect(() => {
    const onUserUpdated = (e: Event) => {
      const detail = (e as CustomEvent)?.detail;
      if (detail) {
        setCurrentUser((prev: any) => (prev ? { ...prev, ...detail } : detail));
      }
    };
    window.addEventListener('salampos:user-updated', onUserUpdated);
    return () => window.removeEventListener('salampos:user-updated', onUserUpdated);
  }, []);

  useEffect(() => {
    return initCapacitorBridge({
      onDeepLinkRoute: (target) => {
        if (target.startsWith('#/')) {
          window.location.hash = target;
        }
      },
    });
  }, []);

  const tabTitles: Record<string, string> = {
    pos: 'Kasir (POS)',
    sales_history: 'Riwayat Transaksi',
    omnichannel: 'Omnichannel & Marketplace',
    dashboard: 'Executive BI',
    reports: 'Pusat Laporan Bisnis',
    catalog: 'Katalog Master Produk',
    inventory: 'Stok & Gudang',
    procurement: 'Pengadaan & Pembelian',
    finance: 'Keuangan & SAK EMKM',
    crm: 'Pelanggan',
    store_settings: 'Pengaturan Toko',
    audit_logs: 'Audit & Riwayat Aktivitas',
    support_tickets: 'Bantuan & Tiket Support',
    devices: 'Perangkat Kasir',
    preferences: 'Preferensi Saya',
  };

  const userRole = normalizeUserRole(currentUser?.role, currentUser?.email);
  const experienceConfig = useExperienceStore((s) => s.config);
  const fetchExperienceConfig = useExperienceStore((s) => s.fetchConfiguration);
  const hasAppliedDefaultTabRef = React.useRef(false);

  useEffect(() => {
    if (hasAppliedDefaultTabRef.current || !experienceConfig) return;
    const rawHash = typeof window !== 'undefined' ? window.location.hash : '';
    const hasExplicitDeepLink = rawHash && rawHash !== '#' && rawHash !== '#/';
    const preferredStart = experienceConfig.user_preferences?.effective_default_tab as BusinessTab | null | undefined;
    hasAppliedDefaultTabRef.current = true;
    if (!hasExplicitDeepLink && preferredStart && canAccessBusinessTab(userRole, preferredStart)) {
      setActiveTabState(preferredStart);
    }
  }, [experienceConfig, userRole]);

  const unifiedNavItems = useMemo(
    () => getUnifiedNavigationItems(experienceConfig, userRole),
    [experienceConfig, userRole]
  );

  const visibleBusinessTabIds = useMemo(
    () => new Set<BusinessTab>(unifiedNavItems.map((i) => i.id)),
    [unifiedNavItems]
  );

  // Mode pengalaman (Simple/Business/Professional) hanya menyederhanakan menu sidebar,
  // TIDAK boleh memblokir akses ke fitur yang berhak digunakan tenant (AUD3-HIGH-03).
  const entitledBusinessTabIds = useMemo(
    () => getEntitledBusinessTabIds(experienceConfig, userRole),
    [experienceConfig, userRole]
  );

  const activeTabTitle = useMemo(
    () => resolveUnifiedTabTitle(activeTab, unifiedNavItems, tabTitles),
    [activeTab, unifiedNavItems]
  );

  // Safe navigation with RBAC + Entitlement check (tanpa memblokir fitur hidden_by_mode)
  const navigateToBusinessTab = useCallback(
    (tab: BusinessTab) => {
      const roleAllowed = canAccessBusinessTab(userRole, tab);
      const entitlementAllowed = !experienceConfig || entitledBusinessTabIds.has(tab);

      if (!roleAllowed || !entitlementAllowed) {
        const fallbackTab: BusinessTab = visibleBusinessTabIds.has('pos')
          ? 'pos'
          : unifiedNavItems[0]?.id || 'pos';
        setActiveTabState(fallbackTab);
        setHashRoute('tenant', fallbackTab);
        return;
      }
      setActiveTabState(tab);
      setHashRoute('tenant', tab);
    },
    [userRole, experienceConfig, entitledBusinessTabIds, visibleBusinessTabIds, unifiedNavItems]
  );

  const navigateToPlatformTab = useCallback(
    (tab: PlatformTabType) => {
      if (!isPlatformRole(userRole)) {
        navigateToBusinessTab('pos');
        return;
      }
      const safeTab = canAccessPlatformTab(userRole, tab) ? tab : 'dashboard';
      setActivePlatformTab(safeTab);
      setHashRoute('platform', safeTab);
    },
    [userRole, navigateToBusinessTab, setActivePlatformTab]
  );

  const loadActiveShift = async () => {
    try {
      const shift = await posService.getCurrentShift();
      if (shift) {
        setActiveShift(shift);
      }
    } catch (err) {
      console.warn('Gagal memuat shift kasir aktif:', err);
    }
  };

  // 1. Initial auth, impersonation ticket & routing setup
  useEffect(() => {
    let active = true;
    const tokenKey = getTokenStorageKey();
    const userKey = getUserStorageKey();

    const extractTicket = (): string | null => {
      if (typeof window === 'undefined') return null;
      const searchParams = new URLSearchParams(window.location.search);
      const fromSearch = searchParams.get('impersonate_ticket');
      if (fromSearch) return fromSearch;
      const hashQueryIdx = window.location.hash.indexOf('?');
      if (hashQueryIdx !== -1) {
        const hashParams = new URLSearchParams(window.location.hash.slice(hashQueryIdx + 1));
        return hashParams.get('impersonate_ticket');
      }
      return null;
    };

    const init = async () => {
      if (typeof window !== 'undefined' && window.location.hash.startsWith('#/onboarding')) {
        setIsOnboardingOpen(true);
      }

      const ticket = extractTicket();
      if (ticket) {
        try {
          const res: any = await apiClient.post('/auth/exchange-impersonate-ticket', { ticket });
          if (!active) return;
          const payload = res.data;
          if (payload?.token && payload?.user) {
            localStorage.setItem(tokenKey, payload.token);
            localStorage.setItem(userKey, JSON.stringify(payload.user));
            setCurrentUser(payload.user);
            setIsLoginModalOpen(false);
            if (payload.impersonated_tenant) {
              usePlatformStore.getState().startImpersonation(payload.impersonated_tenant);
            } else {
              setAppContext('tenant');
            }
            window.history.replaceState(null, '', `${window.location.pathname}#/dashboard`);
            setActiveTabState('dashboard');
            setIsAuthChecked(true);
            return;
          }
        } catch {
          // Abaikan tiket kedaluwarsa dan lanjutkan pengecekan sesi normal
        }
      }

      const token = localStorage.getItem(tokenKey);
      const storedUser = localStorage.getItem(userKey);

      if (!token) {
        setCurrentUser(null);
        setIsLoginModalOpen(true);
      } else {
        if (storedUser) {
          try {
            const user = JSON.parse(storedUser);
            setCurrentUser(user);
          } catch {
            localStorage.removeItem(tokenKey);
            localStorage.removeItem(userKey);
            setCurrentUser(null);
            setIsLoginModalOpen(true);
          }
        }
        loadActiveShift();
      }
      if (active) {
        setIsAuthChecked(true);
      }
    };

    init();
    return () => {
      active = false;
    };
  }, [setActiveShift, setAppContext]);

  // 2. Hashchange listener for Browser History (Back / Forward / Direct URL)
  useEffect(() => {
    if (!isAuthChecked) return;

    const handleHashSync = () => {
      const parsed = parseHashRoute();
      if (parsed.context === 'platform') {
        const role = normalizeUserRole(currentUser?.role, currentUser?.email);
        if (isPlatformRole(role)) {
          setAppContext('platform');
          const requestedTab = parsed.platformTab || 'dashboard';
          const safeTab = canAccessPlatformTab(role, requestedTab) ? requestedTab : 'dashboard';
          setActivePlatformTab(safeTab);
          if (safeTab !== requestedTab) {
            setHashRoute('platform', safeTab);
          }
        } else if (currentUser) {
          // Deny non-platform user from platform routes
          setAppContext('tenant');
          navigateToBusinessTab('pos');
        }
      } else {
        setAppContext('tenant');
        const targetTab = parsed.businessTab || 'pos';
        if (!currentUser) {
          setActiveTabState(targetTab);
          return;
        }
        const role = normalizeUserRole(currentUser?.role, currentUser?.email);
        if (canAccessBusinessTab(role, targetTab)) {
          setActiveTabState(targetTab);
        } else {
          navigateToBusinessTab('pos');
        }
      }
    };

    // Initial check on load after auth state is resolved
    handleHashSync();

    window.addEventListener('hashchange', handleHashSync);
    return () => window.removeEventListener('hashchange', handleHashSync);
  }, [isAuthChecked, currentUser, setAppContext, setActivePlatformTab, navigateToBusinessTab]);

  // Sinkronkan aturan operasional kasir, konfigurasi EML, & partisi persistensi POS saat tenant/user aktif
  useEffect(() => {
    if (!isAuthChecked || !currentUser || appContext !== 'tenant') return;
    const effectiveTenantId =
      Number(demoSession?.tenant?.id || impersonatedTenant?.id || resolveTenantIdFromUser(currentUser) || 0);
    const effectiveUserId = Number(currentUser?.id || 0);
    if (effectiveTenantId > 0 && effectiveUserId > 0) {
      usePosStore.getState().syncPersistenceContext({
        tenantId: effectiveTenantId,
        userId: effectiveUserId,
      });
    }
    fetchExperienceConfig();
    storeSettingsService
      .getAll()
      .then((bundle) => {
        if (bundle?.pos_settings) {
          usePosStore.getState().syncStorePosSettings(bundle.pos_settings);
        }
      })
      .catch(() => {
        // Fallback menggunakan cache lokal bila offline
      });
  }, [isAuthChecked, currentUser, appContext, impersonatedTenant?.id, demoSession?.tenant?.id, fetchExperienceConfig]);

  // Alihkan hanya jika tab aktif memang tidak diizinkan oleh RBAC/entitlement (bukan karena mode Simple)
  useEffect(() => {
    if (!experienceConfig || appContext !== 'tenant') return;
    if (!entitledBusinessTabIds.has(activeTab)) {
      const fallbackTab: BusinessTab = visibleBusinessTabIds.has('dashboard')
        ? 'dashboard'
        : visibleBusinessTabIds.has('pos')
        ? 'pos'
        : unifiedNavItems[0]?.id || 'pos';
      setActiveTabState(fallbackTab);
      setHashRoute('tenant', fallbackTab);
    }
  }, [experienceConfig, appContext, activeTab, entitledBusinessTabIds, visibleBusinessTabIds, unifiedNavItems]);

  // Global Ctrl + K for Command Palette
  useEffect(() => {
    const handleKeyDown = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        setIsCommandPaletteOpen((prev) => !prev);
      }
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, []);

  const handleLoginSuccess = (user: any) => {
    localStorage.removeItem('salampos_cached_customers');
    localStorage.removeItem('salampos_store_settings');
    localStorage.removeItem('salampos_crm_settings');
    localStorage.removeItem('salampos_active_branch');
    Object.keys(localStorage).forEach((key) => {
      if (key.startsWith('salampos_branch_warehouses_') || key.startsWith('salampos_active_warehouse_')) {
        localStorage.removeItem(key);
      }
    });
    catalogService.clearCache();
    usePosStore.getState().detachSessionState();
    usePosStore.getState().setCachedCustomers([]);
    const nextTenantId = resolveTenantIdFromUser(user);
    const nextUserId = Number(user?.id || 0);
    if (nextTenantId > 0 && nextUserId > 0) {
      usePosStore.getState().syncPersistenceContext({
        tenantId: nextTenantId,
        userId: nextUserId,
      });
    }
    setCurrentUser(user);
    setIsLoginModalOpen(false);
    const role = normalizeUserRole(user?.role, user?.email);
    const eco = getEcosystemInfo();
    if (isPlatformRole(role) && !eco.is_multi_host) {
      setAppContext('platform');
      setActivePlatformTab('dashboard');
      setHashRoute('platform', 'dashboard');
    } else {
      setAppContext('tenant');
      navigateToBusinessTab('pos');
      loadActiveShift();
    }
  };

  const handleLogout = () => {
    localStorage.removeItem(getTokenStorageKey());
    localStorage.removeItem(getUserStorageKey());
    localStorage.removeItem('salampos_cached_customers');
    localStorage.removeItem('salampos_store_settings');
    localStorage.removeItem('salampos_crm_settings');
    localStorage.removeItem('salampos_active_branch');
    Object.keys(localStorage).forEach((key) => {
      if (key.startsWith('salampos_branch_warehouses_') || key.startsWith('salampos_active_warehouse_')) {
        localStorage.removeItem(key);
      }
    });
    catalogService.clearCache();
    usePosStore.getState().detachSessionState();
    usePosStore.getState().setCachedCustomers([]);
    usePosStore.getState().setActiveBranch(0, 'Cabang Utama');
    useExperienceStore.getState().reset();
    usePlatformStore.getState().exitDemoMode();
    hasAppliedDefaultTabRef.current = false;
    setCurrentUser(null);
    setActiveShift(null);
    setAppContext('tenant');
    navigateToBusinessTab('pos');
    setIsLoginModalOpen(true);
  };

  useEffect(() => {
    const onAuthExpired = () => {
      handleLogout();
    };
    window.addEventListener('salampos:auth-expired', onAuthExpired);
    return () => window.removeEventListener('salampos:auth-expired', onAuthExpired);
  }, []);

  const handleOnboardingComplete = (userPayload: any) => {
    if (userPayload && userPayload.email) {
      setCurrentUser(userPayload);
      setIsLoginModalOpen(false);
    }
    setIsOnboardingOpen(false);
    setAppContext('tenant');
    fetchExperienceConfig();
    const nextRole = normalizeUserRole(userPayload?.role, userPayload?.email);
    const targetTab: BusinessTab = canAccessBusinessTab(nextRole, 'dashboard') ? 'dashboard' : 'pos';
    setActiveTabState(targetTab);
    setHashRoute('tenant', targetTab);
  };

  // Rute Publik Pendaftaran Mandiri Reseller (tidak membutuhkan login)
  const publicResellerMatch =
    typeof window !== 'undefined'
      ? window.location.pathname.match(/\/daftar-reseller\/([^/?#]+)/) ||
        window.location.hash.match(/daftar-reseller\/([^/?#]+)/)
      : null;

  if (publicResellerMatch && publicResellerMatch[1]) {
    return (
      <ToastProvider>
        <Suspense
          fallback={
            <div className="min-h-screen flex items-center justify-center bg-slate-50 text-xs font-bold text-slate-500">
              Memuat formulir reseller...
            </div>
          }
        >
          <PublicResellerRegisterPage slug={decodeURIComponent(publicResellerMatch[1])} />
        </Suspense>
      </ToastProvider>
    );
  }

  // Rute Publik Storefront Toko Online (tidak membutuhkan login)
  const publicStorefrontMatch =
    typeof window !== 'undefined'
      ? window.location.pathname.match(/\/toko\/([^/?#]+)/) ||
        window.location.hash.match(/toko\/([^/?#]+)/)
      : null;

  if (publicStorefrontMatch && publicStorefrontMatch[1]) {
    return (
      <ToastProvider>
        <Suspense
          fallback={
            <div className="min-h-screen flex items-center justify-center bg-slate-50 text-xs font-bold text-slate-500">
              Memuat toko online...
            </div>
          }
        >
          <PublicStorefrontPage storeSlug={decodeURIComponent(publicStorefrontMatch[1])} />
        </Suspense>
      </ToastProvider>
    );
  }

  // 0. FULL-PAGE AUTH GATE (Jika belum login / belum memiliki token)
  if (!isAuthChecked) {
    return null;
  }

  if (!currentUser) {
    return (
      <ToastProvider>
        <LoginModal
          isOpen={true}
          fullPage={true}
          onSuccess={handleLoginSuccess}
          onOpenForgotPassword={() => setIsForgotPasswordOpen(true)}
          onOpenOnboarding={() => setIsOnboardingOpen(true)}
        />
        <ForgotPasswordModal
          isOpen={isForgotPasswordOpen}
          onClose={() => setIsForgotPasswordOpen(false)}
          onSuccess={() => {
            setIsForgotPasswordOpen(false);
          }}
        />
        <NewTenantOnboardingModal
          isOpen={isOnboardingOpen}
          onClose={() => setIsOnboardingOpen(false)}
          onComplete={handleOnboardingComplete}
        />
      </ToastProvider>
    );
  }

  // 1. JIKA BERADA DI DALAM LINGKUNGAN PLATFORM MANAGEMENT (SUPER ADMIN ONLY)
  if (appContext === 'platform') {
    return (
      <ToastProvider>
        <Suspense
          fallback={
            <div className="min-h-screen flex items-center justify-center bg-slate-50 text-xs font-bold text-slate-500">
              Memuat Platform Console...
            </div>
          }
        >
          <PlatformAdminLayout onLogout={handleLogout}>
          <OfflineBanner />
          <SwUpdateBanner />
          {activePlatformTab === 'dashboard' && <PlatformDashboardScreen />}
          {activePlatformTab === 'retention' && <PlatformRetentionScreen />}
          {activePlatformTab === 'tenants' && <TenantDirectoryScreen />}
          {activePlatformTab === 'entitlements' && <PlatformEntitlementInspectorScreen />}
          {activePlatformTab === 'demo_env' && <PlatformDemoEnvironmentScreen />}
          {activePlatformTab === 'tickets' && <PlatformTicketsScreen />}
          {activePlatformTab === 'plans' && <PlatformCatalogScreen section="plans" />}
          {activePlatformTab === 'features' && <PlatformCatalogScreen section="features" />}
          {activePlatformTab === 'core_features' && <PlatformCatalogScreen section="core_features" />}
          {activePlatformTab === 'plan_mapping' && <PlatformCatalogScreen section="plan_mapping" />}
          {activePlatformTab === 'functional_addons' && <PlatformCatalogScreen section="functional_addons" />}
          {activePlatformTab === 'capacity_addons' && <PlatformCatalogScreen section="capacity_addons" />}
          {activePlatformTab === 'subscriptions' && <PlatformSubscriptionsScreen />}
          {activePlatformTab === 'billing' && <PlatformBillingScreen />}
          {activePlatformTab === 'finance' && <PlatformFinanceScreen />}
          {activePlatformTab === 'announcements' && <PlatformAnnouncementsScreen />}
          {activePlatformTab === 'notifications' && <PlatformNotificationsScreen />}
          {activePlatformTab === 'team' && <PlatformTeamScreen />}
          {activePlatformTab === 'users' && <PlatformUsersScreen />}
          {activePlatformTab === 'health' && <PlatformHealthScreen />}
          {activePlatformTab === 'backups' && <PlatformBackupScreen />}
          {activePlatformTab === 'audit' && <PlatformAuditTrailScreen />}
          {activePlatformTab === 'notes' && <PlatformNotesScreen />}
          {activePlatformTab === 'landing_page' && <PlatformLandingPageScreen />}
          {activePlatformTab === 'store_templates' && <PlatformStoreTemplatesScreen />}

          {/* Global Modals */}
          <LoginModal
            isOpen={isLoginModalOpen}
            onSuccess={handleLoginSuccess}
            onClose={() => setIsLoginModalOpen(false)}
            onOpenForgotPassword={() => setIsForgotPasswordOpen(true)}
            onOpenOnboarding={() => setIsOnboardingOpen(true)}
          />
          <ForgotPasswordModal
            isOpen={isForgotPasswordOpen}
            onClose={() => setIsForgotPasswordOpen(false)}
            onSuccess={() => {
              setIsLoginModalOpen(true);
            }}
          />
          <NewTenantOnboardingModal
            isOpen={isOnboardingOpen}
            onClose={() => setIsOnboardingOpen(false)}
            onComplete={handleOnboardingComplete}
          />
        </PlatformAdminLayout>
        </Suspense>
      </ToastProvider>
    );
  }

  const effectiveTenantName = demoSession
    ? demoSession.tenant.name
    : impersonatedTenant
    ? impersonatedTenant.name
    : currentUser?.store || 'Toko Sumber Rejeki';

  const businessScreenContent = (
    <>
      {activeTab === 'pos' && (isDesktop ? <PosCashierScreen /> : <IonicPosCashier />)}
      {activeTab === 'sales_history' &&
        (isDesktop ? <SalesHistoryScreen /> : <IonicSalesHistoryView />)}
      {activeTab === 'omnichannel' && (isDesktop ? <OmnichannelScreen /> : <IonicOmnichannelView />)}
      {activeTab === 'dashboard' &&
        (isDesktop ? (
          <ExecutiveDashboardScreen
            onNavigateToReport={(opts) => {
              setReportNavTarget({ ...(opts || {}), nonce: Date.now() });
              navigateToBusinessTab('reports');
            }}
          />
        ) : (
          <IonicDashboardView
            onOpenPos={() => navigateToBusinessTab('pos')}
            onNavigateToReport={() => navigateToBusinessTab('reports')}
          />
        ))}
      {activeTab === 'reports' &&
        (isDesktop ? (
          <ReportCenterScreen initialTarget={reportNavTarget} />
        ) : (
          <IonicReportView />
        ))}
      {activeTab === 'catalog' && (isDesktop ? <CatalogManagementScreen /> : <IonicCatalogView />)}
      {activeTab === 'inventory' && (isDesktop ? <InventoryScreen /> : <IonicInventoryView />)}
      {activeTab === 'procurement' && (isDesktop ? <ProcurementScreen /> : <IonicProcurementView />)}
      {activeTab === 'finance' && <FinanceAccountingScreen />}
      {activeTab === 'crm' && (isDesktop ? <CustomerCrmScreen /> : <IonicCustomerCrmView />)}
      {activeTab === 'store_settings' && <StoreSettingsScreen />}
      {activeTab === 'audit_logs' && <TenantAuditScreen />}
      {activeTab === 'support_tickets' && <TenantSupportTicketsScreen />}
      {activeTab === 'devices' && <DeviceSettingsScreen />}
      {activeTab === 'preferences' && <MyPreferencesScreen currentUser={currentUser} />}
    </>
  );

  // 2. JIKA BERADA DI DALAM LINGKUNGAN BUSINESS MANAGEMENT (TENANT APP / POS TOKO)
  return (
    <ToastProvider>
      <div className="h-screen flex flex-col bg-slate-100/80 font-sans antialiased text-slate-900 overflow-hidden">
        {/* Offline Mode Indicator & PWA Update Prompt */}
        <OfflineBanner />
        <SwUpdateBanner />

        {/* Support Mode Top Banner (Muncul jika Super Admin sedang masuk toko) */}
        <SupportModeBanner />
        <SubscriptionBanner onOpenSubscriptionTab={() => navigateToBusinessTab('store_settings')} />

        {isDesktop ? (
          <>
            {/* DESKTOP >= 1024px: Tetap memakai React + Tailwind Web Desktop utuh */}
            <BusinessHeader
              activeTab={activeTab}
              activeTabTitle={activeTabTitle}
              tenantName={effectiveTenantName}
              onOpenCommandPalette={() => setIsCommandPaletteOpen(true)}
              onOpenLoginModal={() => setIsLoginModalOpen(true)}
              currentUser={currentUser}
              onLogout={handleLogout}
              onSelectTab={navigateToBusinessTab}
            />

            <div className="flex-1 flex overflow-hidden min-h-0">
              {activeTab !== 'pos' && (
                <BusinessSidebar
                  activeTab={activeTab}
                  setActiveTab={navigateToBusinessTab}
                  tenantName={effectiveTenantName}
                  currentUser={currentUser}
                />
              )}

              <div className="flex-1 flex flex-col min-w-0 overflow-hidden">
                <main className={`flex-1 overflow-hidden flex flex-col ${activeTab === 'pos' ? 'pb-0' : 'pb-24 md:pb-0'}`}>
                  <Suspense
                    fallback={
                      <div className="flex-1 flex items-center justify-center bg-slate-50 text-xs font-bold text-slate-500">
                        Memuat halaman...
                      </div>
                    }
                  >
                    {businessScreenContent}
                  </Suspense>
                </main>
              </div>
            </div>

            {activeTab !== 'pos' && (
              <MobileBottomNavigation
                activeTab={activeTab}
                setActiveTab={navigateToBusinessTab}
                onLogout={handleLogout}
                currentUser={currentUser}
              />
            )}
          </>
        ) : (
          /* MOBILE & TABLET < 1024px: Ionic React Shell terisolasi */
          <Suspense
            fallback={
              <div className="flex-1 flex items-center justify-center bg-slate-50 text-xs font-bold text-slate-500">
                Memuat antarmuka perangkat...
              </div>
            }
          >
            <IonicShell
              activeTab={activeTab}
              activeTabTitle={activeTabTitle}
              setActiveTab={navigateToBusinessTab}
              tenantName={effectiveTenantName}
              currentUser={currentUser}
              onLogout={handleLogout}
              onOpenLoginModal={() => setIsLoginModalOpen(true)}
            >
              {businessScreenContent}
            </IonicShell>
          </Suspense>
        )}

        {/* Global Command Palette (Ctrl + K) */}
        <CommandPaletteModal
          isOpen={isCommandPaletteOpen}
          onClose={() => setIsCommandPaletteOpen(false)}
          onSelectTab={navigateToBusinessTab}
          currentUser={currentUser}
        />

        {/* Modals & Overlays */}
        <PaymentModal />
        <ReceiptModal />
        <ShiftModal />
        <LoginModal
          isOpen={isLoginModalOpen}
          onSuccess={handleLoginSuccess}
          onClose={() => setIsLoginModalOpen(false)}
          onOpenForgotPassword={() => setIsForgotPasswordOpen(true)}
          onOpenOnboarding={() => setIsOnboardingOpen(true)}
        />
        <ForgotPasswordModal
          isOpen={isForgotPasswordOpen}
          onClose={() => setIsForgotPasswordOpen(false)}
          onSuccess={() => {
            setIsLoginModalOpen(true);
          }}
        />
        <NewTenantOnboardingModal
          isOpen={isOnboardingOpen}
          onClose={() => setIsOnboardingOpen(false)}
          onComplete={handleOnboardingComplete}
        />
      </div>
    </ToastProvider>
  );
};

export default App;
