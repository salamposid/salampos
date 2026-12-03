import { create } from 'zustand';

export type AppContextType = 'platform' | 'tenant';

export type PlatformTabType =
  | 'dashboard'
  | 'retention'
  | 'tenants'
  | 'tickets'
  | 'users'
  | 'plans'
  | 'subscriptions'
  | 'billing'
  | 'finance'
  | 'modules'
  | 'announcements'
  | 'notifications'
  | 'team'
  | 'health'
  | 'backups'
  | 'notes'
  | 'settings'
  | 'audit';

export interface TenantItem {
  id: number;
  slug: string;
  name: string;
  business_code: string;
  business_type?: string;
  owner_name: string;
  owner_email: string;
  owner_phone?: string;
  status: 'active' | 'suspended' | 'trial' | 'past_due' | 'inactive';
  current_plan: string;
  branches_count: number;
  active_cashiers_count: number;
  created_at: string;
  subscription_expires_at?: string;
  mrr_amount?: number;
}

interface PlatformState {
  appContext: AppContextType;
  activePlatformTab: PlatformTabType;
  tenantsResetTick: number;
  impersonatedTenant: TenantItem | null;
  platformAnnouncements: Array<{
    id: number;
    title: string;
    message: string;
    level: 'info' | 'warning' | 'urgent';
    is_active: boolean;
    created_at: string;
  }>;

  // Actions
  setAppContext: (ctx: AppContextType) => void;
  setActivePlatformTab: (tab: PlatformTabType) => void;
  triggerTenantsReset: () => void;
  startImpersonation: (tenant: TenantItem) => void;
  stopImpersonation: () => void;
  addAnnouncement: (announcement: {
    title: string;
    message: string;
    level: 'info' | 'warning' | 'urgent';
  }) => void;
  toggleAnnouncement: (id: number) => void;
}

export const usePlatformStore = create<PlatformState>((set) => ({
  appContext: 'platform', // default untuk Super Admin atau switchable
  activePlatformTab: 'dashboard',
  tenantsResetTick: 0,
  impersonatedTenant: null,
  platformAnnouncements: [
    {
      id: 1,
      title: 'Pemeliharaan Server Terjadwal',
      message: 'Akan dilakukan peningkatan infrastruktur database pada hari Minggu pukul 23:00 - 24:00 WIB.',
      level: 'info',
      is_active: true,
      created_at: '2026-11-24',
    },
  ],

  setAppContext: (ctx) => set({ appContext: ctx }),
  setActivePlatformTab: (tab) => set({ activePlatformTab: tab }),
  triggerTenantsReset: () => set((state) => ({ tenantsResetTick: state.tenantsResetTick + 1 })),

  startImpersonation: (tenant) =>
    set({
      impersonatedTenant: tenant,
      appContext: 'tenant', // Langsung alihkan layar ke Business App toko yang dibantu
    }),

  stopImpersonation: () =>
    set({
      impersonatedTenant: null,
      appContext: 'platform', // Kembali ke Platform Console
    }),

  addAnnouncement: (item) =>
    set((state) => ({
      platformAnnouncements: [
        {
          id: Date.now(),
          ...item,
          is_active: true,
          created_at: new Date().toISOString().split('T')[0],
        },
        ...state.platformAnnouncements,
      ],
    })),

  toggleAnnouncement: (id) =>
    set((state) => ({
      platformAnnouncements: state.platformAnnouncements.map((a) =>
        a.id === id ? { ...a, is_active: !a.is_active } : a
      ),
    })),
}));
