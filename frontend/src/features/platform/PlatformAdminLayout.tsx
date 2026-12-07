import React, { useEffect, useRef, useState } from 'react';
import { usePlatformStore, type PlatformTabType } from '../../stores/usePlatformStore';
import { canAccessPlatformTab, normalizeUserRole, setHashRoute } from '../../utils/navigation';
import { apiClient } from '../../services/api/apiClient';
import { getAppUrl, getEcosystemInfo, getUserStorageKey } from '../../utils/ecosystem';
import {
  LayoutDashboard,
  Building2,
  Layers,
  Receipt,
  Megaphone,
  ShieldCheck,
  Store,
  LogOut,
  ChevronRight,
  TrendingUp,
  LifeBuoy,
  UserCog,
  Users,
  Server,
  StickyNote,
  Bell,
  Landmark,
  DatabaseBackup,
  Sparkles,
  Sliders,
  PackagePlus,
  Gauge,
  KeyRound,
  CreditCard,
  Globe,
  LayoutTemplate,
  Menu,
  X,
} from 'lucide-react';

interface PlatformAdminLayoutProps {
  children: React.ReactNode;
  onLogout?: () => void;
}

export const PlatformAdminLayout: React.FC<PlatformAdminLayoutProps> = ({ children, onLogout }) => {
  const { activePlatformTab, setActivePlatformTab, setAppContext, triggerTenantsReset } = usePlatformStore();
  const [isOpeningApp, setIsOpeningApp] = useState(false);
  const [isBellOpen, setIsBellOpen] = useState(false);
  const [isMobileNavOpen, setIsMobileNavOpen] = useState(false);
  const bellRef = useRef<HTMLDivElement>(null);
  const [unreadCount, setUnreadCount] = useState(0);
  const [recentNotifs, setRecentNotifs] = useState<Array<{ id: number; title: string; tenant_name: string; is_read: boolean }>>([]);

  useEffect(() => {
    if (!isBellOpen) return;

    const handleClickOutside = (event: MouseEvent | TouchEvent) => {
      if (bellRef.current && !bellRef.current.contains(event.target as Node)) {
        setIsBellOpen(false);
      }
    };

    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setIsBellOpen(false);
      }
    };

    document.addEventListener('mousedown', handleClickOutside);
    document.addEventListener('touchstart', handleClickOutside);
    document.addEventListener('keydown', handleKeyDown);

    return () => {
      document.removeEventListener('mousedown', handleClickOutside);
      document.removeEventListener('touchstart', handleClickOutside);
      document.removeEventListener('keydown', handleKeyDown);
    };
  }, [isBellOpen]);

  useEffect(() => {
    try {
      const rawUser = localStorage.getItem(getUserStorageKey());
      const parsedUser = rawUser ? JSON.parse(rawUser) : null;
      const role = normalizeUserRole(parsedUser?.role);
      if (!['super_admin', 'platform_finance', 'platform_support'].includes(role)) {
        return;
      }
    } catch {
      return;
    }

    apiClient
      .get('/platform/notifications/inbox')
      .then((res: any) => {
        const data = res?.data?.items ? res.data : res?.data?.data;
        if (data) {
          setUnreadCount(data.unread_count ?? 0);
          setRecentNotifs((data.items ?? []).slice(0, 5));
        }
      })
      .catch(() => {});
  }, [activePlatformTab]);

  const navGroups = [
    {
      title: 'Dashboard & Analitik',
      items: [
        { id: 'dashboard' as PlatformTabType, label: 'Dashboard Platform', icon: LayoutDashboard },
        { id: 'retention' as PlatformTabType, label: 'Retensi & Churn', icon: TrendingUp },
      ],
    },
    {
      title: 'Pelanggan & Tenant',
      items: [
        { id: 'tenants' as PlatformTabType, label: 'Organisasi & Tenant', icon: Building2 },
        { id: 'users' as PlatformTabType, label: 'Pengguna Toko', icon: Users },
        { id: 'entitlements' as PlatformTabType, label: 'Entitlement & Override', icon: KeyRound },
      ],
    },
    {
      title: 'Produk & Monetisasi',
      items: [
        { id: 'plans' as PlatformTabType, label: 'Paket Langganan', icon: Layers },
        { id: 'features' as PlatformTabType, label: 'Katalog Fitur', icon: Sliders },
        { id: 'core_features' as PlatformTabType, label: 'Fasilitas Dasar', icon: Sparkles },
        { id: 'plan_mapping' as PlatformTabType, label: 'Pemetaan Fitur Paket', icon: ShieldCheck },
        { id: 'functional_addons' as PlatformTabType, label: 'Add-on Fungsional', icon: PackagePlus },
        { id: 'capacity_addons' as PlatformTabType, label: 'Add-on Kapasitas', icon: Gauge },
      ],
    },
    {
      title: 'Langganan & Billing',
      items: [
        { id: 'subscriptions' as PlatformTabType, label: 'Langganan Tenant', icon: CreditCard },
        { id: 'billing' as PlatformTabType, label: 'Tagihan & Pembayaran', icon: Receipt },
        { id: 'finance' as PlatformTabType, label: 'Keuangan Platform', icon: Landmark },
      ],
    },
    {
      title: 'Customer Support',
      items: [
        { id: 'tickets' as PlatformTabType, label: 'Tiket Bantuan', icon: LifeBuoy },
        { id: 'notifications' as PlatformTabType, label: 'Notifikasi & Tindak Lanjut', icon: Bell },
        { id: 'announcements' as PlatformTabType, label: 'Pengumuman Sistem', icon: Megaphone },
        { id: 'notes' as PlatformTabType, label: 'Catatan', icon: StickyNote },
      ],
    },
    {
      title: 'Operasional & Keamanan',
      items: [
        { id: 'demo_env' as PlatformTabType, label: 'Demo Environment', icon: Sparkles },
        { id: 'team' as PlatformTabType, label: 'Tim Platform & RBAC', icon: UserCog },
        { id: 'health' as PlatformTabType, label: 'Kesehatan Sistem', icon: Server },
        { id: 'backups' as PlatformTabType, label: 'Backup & Keamanan', icon: DatabaseBackup },
        { id: 'audit' as PlatformTabType, label: 'Audit Trail Platform', icon: ShieldCheck },
      ],
    },
    {
      title: 'Website Management',
      items: [
        { id: 'landing_page' as PlatformTabType, label: 'Landing Page', icon: Globe },
        { id: 'store_templates' as PlatformTabType, label: 'Template Toko', icon: LayoutTemplate },
      ],
    },
  ];

  const currentUserMeta = (() => {
    try {
      const raw = localStorage.getItem(getUserStorageKey());
      const parsed = raw ? JSON.parse(raw) : null;
      const role = normalizeUserRole(parsed?.role, parsed?.email);
      const name = parsed?.name || (role === 'platform_finance' ? 'Platform Finance' : role === 'platform_support' ? 'Platform Support' : 'Super Administrator');
      const roleLabel = role === 'platform_finance' ? 'Finance' : role === 'platform_support' ? 'Support' : 'SalamPOS Host';
      const initials = name
        .split(/\s+/)
        .slice(0, 2)
        .map((w: string) => w.charAt(0).toUpperCase())
        .join('') || 'SA';
      return { role, name, roleLabel, initials };
    } catch {
      return { role: 'super_admin' as const, name: 'Super Administrator', roleLabel: 'SalamPOS Host', initials: 'SA' };
    }
  })();
  const currentPlatformRole = currentUserMeta.role;

  const visibleNavGroups = navGroups
    .map((g) => ({
      ...g,
      items: g.items.filter((item) => canAccessPlatformTab(currentPlatformRole, item.id)),
    }))
    .filter((g) => g.items.length > 0);

  const handleSelectTab = (tabId: PlatformTabType) => {
    if (tabId === 'tenants') {
      triggerTenantsReset();
    }
    setIsMobileNavOpen(false);
    setActivePlatformTab(tabId);
    setHashRoute('platform', tabId);
  };

  const handleSwitchToTenant = async () => {
    const eco = getEcosystemInfo();
    if (!eco.is_multi_host) {
      setAppContext('tenant');
      setHashRoute('tenant', 'dashboard');
      return;
    }

    if (isOpeningApp) return;
    setIsOpeningApp(true);
    try {
      const res: any = await apiClient.post('/auth/impersonate-ticket', {});
      const ticket = res.data?.ticket;
      if (ticket) {
        window.open(`${getAppUrl()}/#/?impersonate_ticket=${encodeURIComponent(ticket)}`, '_blank');
      } else {
        window.open(getAppUrl(), '_blank');
      }
    } catch {
      window.open(getAppUrl(), '_blank');
    } finally {
      setIsOpeningApp(false);
    }
  };

  return (
    <div className="h-screen flex flex-col bg-slate-100/80 font-sans antialiased text-slate-800 overflow-hidden">
      {/* Platform Floating Full-Width Header */}
      <div className="px-2.5 sm:px-3 pt-2.5 shrink-0 z-40">
        <header className="bg-gradient-to-r from-[#115E59] via-[#0F766E] to-[#115E59] text-white rounded-2xl shadow-lg shadow-teal-950/15 border border-teal-400/20 select-none animate-fade-in transition-all duration-300">
          <div className="w-full px-3 sm:px-5">
            <div className="flex items-center justify-between h-14 sm:h-16">
              {/* Logo & Brand Identity */}
              <div className="flex items-center space-x-2.5 sm:space-x-3 group">
                <button
                  type="button"
                  onClick={() => setIsMobileNavOpen((v) => !v)}
                  aria-label="Menu Navigasi Platform"
                  className="md:hidden p-2 bg-white/10 hover:bg-white/20 text-white rounded-xl border border-white/15 cursor-pointer"
                >
                  {isMobileNavOpen ? <X className="w-4 h-4" /> : <Menu className="w-4 h-4" />}
                </button>
                <div className="w-9 h-9 rounded-xl bg-teal-300 text-[#115E59] flex items-center justify-center font-black text-lg shadow-md transition-transform duration-200 group-hover:scale-105">
                  S
                </div>
                <div className="flex items-center space-x-2">
                  <span className="text-base sm:text-lg font-black tracking-tight text-white">SalamPOS</span>
                  <span className="hidden sm:inline-flex text-[10px] font-extrabold uppercase tracking-widest px-2.5 py-0.5 rounded-full bg-white/10 text-teal-100 border border-white/15">
                    Platform Console
                  </span>
                </div>
              </div>

              {/* Right Status Actions */}
              <div className="flex items-center space-x-2 sm:space-x-3">
                {/* Notification Bell Dropdown */}
                <div ref={bellRef} className="relative">
                  <button
                    type="button"
                    onClick={() => setIsBellOpen((v) => !v)}
                    title="Notifikasi Platform"
                    className="relative p-2 bg-white/10 hover:bg-white/20 text-white rounded-xl border border-white/15 transition-all cursor-pointer"
                  >
                    <Bell className="w-4 h-4" />
                    {unreadCount > 0 && (
                      <span className="absolute -top-1 -right-1 min-w-[16px] h-4 px-1 rounded-full bg-rose-500 text-white text-[10px] font-black flex items-center justify-center">
                        {unreadCount > 99 ? '99+' : unreadCount}
                      </span>
                    )}
                  </button>

                  {isBellOpen && (
                    <div className="absolute right-0 mt-2 w-80 bg-white text-slate-800 rounded-2xl shadow-2xl border border-slate-200 overflow-hidden z-50">
                      <div className="p-3 border-b border-slate-100 flex items-center justify-between bg-slate-50">
                        <span className="text-xs font-black text-slate-800">Notifikasi Platform</span>
                        <span className="text-[10px] font-bold text-teal-700">{unreadCount} belum dibaca</span>
                      </div>
                      <div className="divide-y divide-slate-100 max-h-64 overflow-y-auto">
                        {recentNotifs.length === 0 ? (
                          <p className="p-4 text-center text-xs text-slate-400">Tidak ada notifikasi baru.</p>
                        ) : (
                          recentNotifs.map((n) => (
                            <button
                              key={n.id}
                              type="button"
                              onClick={() => {
                                setIsBellOpen(false);
                                handleSelectTab('notifications');
                              }}
                              className={`w-full text-left p-3 hover:bg-slate-50 transition-colors cursor-pointer ${
                                !n.is_read ? 'bg-teal-50/40' : ''
                              }`}
                            >
                              <p className="text-xs font-bold text-slate-800 line-clamp-1">{n.title}</p>
                              <p className="text-[10px] text-slate-500 mt-0.5">{n.tenant_name}</p>
                            </button>
                          ))
                        )}
                      </div>
                      <button
                        type="button"
                        onClick={() => {
                          setIsBellOpen(false);
                          handleSelectTab('notifications');
                        }}
                        className="w-full py-2.5 bg-slate-50 hover:bg-teal-50 text-teal-800 text-xs font-bold border-t border-slate-100 cursor-pointer"
                      >
                        Lihat Semua &amp; Tindak Lanjuti →
                      </button>
                    </div>
                  )}
                </div>

                {/* Switch to Business Tenant App Button */}
                <button
                  type="button"
                  onClick={handleSwitchToTenant}
                  className="px-3.5 py-1.5 bg-white/10 hover:bg-white/20 text-white rounded-xl text-xs font-bold transition-all duration-200 hover:-translate-y-0.5 active:scale-95 flex items-center space-x-1.5 border border-white/15 cursor-pointer"
                  title="Buka Antarmuka Toko Tenant (Business App)"
                >
                  <Store className="w-3.5 h-3.5 text-teal-200" />
                  <span className="hidden sm:inline">Buka Aplikasi Toko</span>
                </button>

                {/* Admin Avatar & Logout */}
                <div className="flex items-center space-x-2 pl-2 sm:pl-3 border-l border-teal-500/30">
                  <div className="text-right hidden sm:block">
                    <p className="text-xs font-bold text-white leading-none">{currentUserMeta.name}</p>
                    <p className="text-[10px] text-teal-200">{currentUserMeta.roleLabel}</p>
                  </div>
                  <div className="hidden sm:flex w-8 h-8 rounded-full bg-teal-300 text-[#115E59] items-center justify-center font-bold text-xs shadow-xs">
                    {currentUserMeta.initials}
                  </div>
                  {onLogout && (
                    <button
                      type="button"
                      onClick={onLogout}
                      title="Keluar / Logout"
                      className="p-1.5 bg-white/10 hover:bg-rose-500/30 text-teal-100 hover:text-white rounded-xl border border-white/15 transition-all duration-200 hover:-translate-y-0.5 active:scale-95 cursor-pointer"
                    >
                      <LogOut className="w-4 h-4" />
                    </button>
                  )}
                </div>
              </div>
            </div>
          </div>
        </header>
      </div>

      {/* Main Body (Floating Sidebar + Content) */}
      <div className="flex-1 flex w-full overflow-hidden min-h-0">
        {/* Platform Left Floating Sidebar */}
        <aside className="w-64 bg-gradient-to-b from-[#115E59] via-[#0F766E] to-[#115E59] text-white border border-teal-400/20 md:my-2.5 md:ml-3 md:rounded-2xl shadow-lg shadow-teal-950/15 p-4 shrink-0 hidden md:flex flex-col justify-between overflow-y-auto">
          <div className="space-y-6">
            {visibleNavGroups.map((group) => (
              <div key={group.title}>
                <p className="text-[11px] font-bold uppercase tracking-wider text-teal-200/80 px-3 mb-1.5">
                  {group.title}
                </p>
                <div className="space-y-0.5">
                  {group.items.map((item) => {
                    const Icon = item.icon;
                    const isActive = activePlatformTab === item.id;
                    return (
                      <button
                        key={item.id}
                        type="button"
                        onClick={() => handleSelectTab(item.id)}
                        className={`w-full flex items-center justify-between gap-2 text-left px-3 py-2 rounded-xl text-xs font-semibold transition-all ${
                          isActive
                            ? 'bg-white text-[#0F766E] font-bold shadow-sm'
                            : 'text-teal-50/90 hover:bg-white/10 hover:text-white'
                        }`}
                      >
                        <div className="flex items-center space-x-2.5 min-w-0">
                          <Icon
                            className={`w-4 h-4 shrink-0 ${
                              isActive ? 'text-[#0D9488]' : 'text-teal-200/80'
                            }`}
                          />
                          <span className="text-left leading-snug">{item.label}</span>
                        </div>
                        {isActive && <ChevronRight className="w-3.5 h-3.5 shrink-0 text-[#0D9488]" />}
                      </button>
                    );
                  })}
                </div>
              </div>
            ))}
          </div>

          {/* Sidebar Footer Info */}
          <div className="pt-4 border-t border-white/15 text-xs text-teal-100/75 text-center">
            SalamPOS Platform Console
          </div>
        </aside>

        {/* Mobile Navigation Drawer */}
        {isMobileNavOpen && (
          <div className="fixed inset-0 z-50 flex md:hidden">
            <div
              className="fixed inset-0 bg-slate-900/50 backdrop-blur-xs"
              onClick={() => setIsMobileNavOpen(false)}
            />
            <aside className="relative z-10 w-72 max-w-[85vw] bg-gradient-to-b from-[#115E59] via-[#0F766E] to-[#115E59] text-white h-full shadow-2xl p-4 flex flex-col justify-between overflow-y-auto">
              <div className="space-y-5">
                <div className="flex items-center justify-between border-b border-white/15 pb-3">
                  <span className="text-sm font-black text-white">Menu Platform Console</span>
                  <button
                    type="button"
                    onClick={() => setIsMobileNavOpen(false)}
                    className="p-1.5 rounded-lg text-teal-100 hover:bg-white/10 hover:text-white"
                  >
                    <X className="w-4 h-4" />
                  </button>
                </div>
                {visibleNavGroups.map((group) => (
                  <div key={group.title}>
                    <p className="text-[11px] font-bold uppercase tracking-wider text-teal-200/80 px-3 mb-1.5">
                      {group.title}
                    </p>
                    <div className="space-y-0.5">
                      {group.items.map((item) => {
                        const Icon = item.icon;
                        const isActive = activePlatformTab === item.id;
                        return (
                          <button
                            key={item.id}
                            type="button"
                            onClick={() => handleSelectTab(item.id)}
                            className={`w-full flex items-center justify-between gap-2 text-left px-3 py-2.5 rounded-xl text-xs font-semibold transition-all ${
                              isActive
                                ? 'bg-white text-[#0F766E] font-bold shadow-sm'
                                : 'text-teal-50/90 hover:bg-white/10 hover:text-white'
                            }`}
                          >
                            <div className="flex items-center space-x-2.5 min-w-0">
                              <Icon className={`w-4 h-4 shrink-0 ${isActive ? 'text-[#0D9488]' : 'text-teal-200/80'}`} />
                              <span className="text-left leading-snug">{item.label}</span>
                            </div>
                            {isActive && <ChevronRight className="w-3.5 h-3.5 shrink-0 text-[#0D9488]" />}
                          </button>
                        );
                      })}
                    </div>
                  </div>
                ))}
              </div>
              <div className="pt-4 border-t border-white/15 text-xs text-teal-100/75 text-center">
                SalamPOS Platform Console
              </div>
            </aside>
          </div>
        )}

        {/* Content Area */}
        <main className="flex-1 overflow-y-auto p-4 sm:p-6">
          {children}
        </main>
      </div>
    </div>
  );
};
