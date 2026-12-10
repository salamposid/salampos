import {
  ShoppingBag,
  Receipt,
  BarChart3,
  Package,
  Boxes,
  Landmark,
  Users,
  Printer,
  Sliders,
  Truck,
  Globe,
  Store,
  ShieldCheck,
  LifeBuoy,
  FileBarChart2,
  LayoutDashboard,
  Circle,
  type LucideIcon,
} from 'lucide-react';
import type { BusinessTab } from '../../App';
import type {
  ExperienceConfiguration,
  ExperienceNavItem,
} from '../../services/api/experienceService';
import { canAccessBusinessTab, type UserRole } from '../../utils/navigation';

export interface UnifiedNavItem extends ExperienceNavItem {
  IconComponent: LucideIcon;
}

export interface UnifiedNavGroup {
  key: string;
  title: string;
  items: UnifiedNavItem[];
}

const ICON_MAP: Record<string, LucideIcon> = {
  'shopping-bag': ShoppingBag,
  receipt: Receipt,
  'bar-chart-3': BarChart3,
  'layout-dashboard': LayoutDashboard,
  package: Package,
  boxes: Boxes,
  landmark: Landmark,
  users: Users,
  printer: Printer,
  sliders: Sliders,
  truck: Truck,
  globe: Globe,
  store: Store,
  'shield-check': ShieldCheck,
  'life-buoy': LifeBuoy,
  'file-bar-chart-2': FileBarChart2,
};

export function resolveNavIcon(iconKey?: string): LucideIcon {
  if (!iconKey) return Circle;
  return ICON_MAP[iconKey] || Circle;
}

/**
 * Fallback navigasi lokal (mode Business) saat API EML masih memuat atau saat offline.
 * Tetap menggunakan satu sumber definisi yang sama untuk desktop, mobile, dan command palette.
 */
const FALLBACK_NAV_ITEMS: ExperienceNavItem[] = [
  {
    id: 'pos',
    code: 'pos',
    group: 'operasional',
    group_label: 'Operasional',
    label: 'Kasir (POS)',
    short_label: 'Kasir',
    description: 'Layar kasir utama, barcode scanner, dan pembayaran',
    route: '#/pos',
    icon: 'shopping-bag',
    sort_order: 10,
    visible: true,
    required_entitlement: 'pos_sales',
  },
  {
    id: 'sales_history',
    code: 'sales_history',
    group: 'operasional',
    group_label: 'Operasional',
    label: 'Riwayat Transaksi',
    short_label: 'Riwayat',
    description: 'Daftar seluruh nota penjualan, cetak ulang struk, dan retur',
    route: '#/sales-history',
    icon: 'receipt',
    sort_order: 20,
    visible: true,
    required_entitlement: 'pos_sales',
  },
  {
    id: 'dashboard',
    code: 'dashboard',
    group: 'operasional',
    group_label: 'Operasional',
    label: 'Beranda',
    short_label: 'Beranda',
    description: 'Ringkasan penjualan, laba kotor, stok menipis, dan performa produk',
    route: '#/dashboard',
    icon: 'bar-chart-3',
    sort_order: 30,
    visible: true,
    required_entitlement: null,
  },
  {
    id: 'reports',
    code: 'reports',
    group: 'operasional',
    group_label: 'Operasional',
    label: 'Laporan',
    short_label: 'Laporan',
    description: 'Pusat laporan penjualan, stok, dan keuangan bisnis',
    route: '#/reports',
    icon: 'file-bar-chart-2',
    sort_order: 40,
    visible: true,
    required_entitlement: null,
  },
  {
    id: 'catalog',
    code: 'catalog',
    group: 'produk_stok',
    group_label: 'Produk & Persediaan',
    label: 'Produk',
    short_label: 'Produk',
    description: 'Daftar produk, SKU, barcode, dan harga jual',
    route: '#/catalog',
    icon: 'package',
    sort_order: 60,
    visible: true,
    required_entitlement: 'catalog',
  },
  {
    id: 'inventory',
    code: 'inventory',
    group: 'produk_stok',
    group_label: 'Produk & Persediaan',
    label: 'Persediaan',
    short_label: 'Stok',
    description: 'Saldo stok cabang, kartu mutasi, dan stok opname',
    route: '#/inventory',
    icon: 'boxes',
    sort_order: 70,
    visible: true,
    required_entitlement: 'inventory',
  },
  {
    id: 'procurement',
    code: 'procurement',
    group: 'produk_stok',
    group_label: 'Produk & Persediaan',
    label: 'Pembelian',
    short_label: 'Pembelian',
    description: 'Pembelian barang, penerimaan stok, dan daftar supplier',
    route: '#/procurement',
    icon: 'truck',
    sort_order: 80,
    visible: true,
    required_entitlement: 'procurement',
  },
  {
    id: 'finance',
    code: 'finance',
    group: 'keuangan_crm',
    group_label: 'Keuangan & Pelanggan',
    label: 'Keuangan',
    short_label: 'Keuangan',
    description: 'Buku kas, pengeluaran, laba rugi, dan piutang/utang',
    route: '#/finance',
    icon: 'landmark',
    sort_order: 90,
    visible: true,
    required_entitlement: 'finance_sak',
  },
  {
    id: 'crm',
    code: 'crm',
    group: 'keuangan_crm',
    group_label: 'Keuangan & Pelanggan',
    label: 'Pelanggan',
    short_label: 'Pelanggan',
    description: 'Data pelanggan, poin loyalitas, dan plafon tempo',
    route: '#/crm',
    icon: 'users',
    sort_order: 100,
    visible: true,
    required_entitlement: 'crm',
  },
  {
    id: 'store_settings',
    code: 'store_settings',
    group: 'pengaturan',
    group_label: 'Pengaturan & Sistem',
    label: 'Pengaturan Toko',
    short_label: 'Toko',
    description: 'Profil toko, cabang, karyawan, shift, pajak, dan mode tampilan',
    route: '#/store-settings',
    icon: 'store',
    sort_order: 110,
    visible: true,
    required_entitlement: null,
  },
  {
    id: 'audit_logs',
    code: 'audit_logs',
    group: 'pengaturan',
    group_label: 'Pengaturan & Sistem',
    label: 'Audit & Aktivitas',
    short_label: 'Audit',
    description: 'Log aktivitas operasional toko dan perubahan pengaturan',
    route: '#/audit-logs',
    icon: 'shield-check',
    sort_order: 120,
    visible: true,
    required_entitlement: null,
  },
  {
    id: 'support_tickets',
    code: 'support_tickets',
    group: 'pengaturan',
    group_label: 'Pengaturan & Sistem',
    label: 'Bantuan & Tiket',
    short_label: 'Bantuan',
    description: 'Tiket bantuan dan dukungan operasional SalamPOS',
    route: '#/support-tickets',
    icon: 'life-buoy',
    sort_order: 130,
    visible: true,
    required_entitlement: null,
  },
  {
    id: 'devices',
    code: 'devices',
    group: 'pengaturan',
    group_label: 'Pengaturan & Sistem',
    label: 'Perangkat Kasir',
    short_label: 'Perangkat',
    description: 'Pengaturan printer thermal 58/80mm, laci kas, dan barcode',
    route: '#/devices',
    icon: 'printer',
    sort_order: 140,
    visible: true,
    required_entitlement: null,
  },
  {
    id: 'preferences',
    code: 'preferences',
    group: 'pengaturan',
    group_label: 'Pengaturan & Sistem',
    label: 'Preferensi Saya',
    short_label: 'Preferensi',
    description: 'Skala ukuran huruf, mode gelap/terang, dan tampilan pribadi',
    route: '#/preferences',
    icon: 'sliders',
    sort_order: 150,
    visible: true,
    required_entitlement: null,
  },
];

/**
 * Menghasilkan daftar navigasi terpadu dari konfigurasi EML backend (atau fallback lokal).
 * Selalu menerapkan filter role UI agar konsisten.
 */
export function getUnifiedNavigationItems(
  config: ExperienceConfiguration | null,
  userRole: UserRole
): UnifiedNavItem[] {
  const source = config?.navigation && config.navigation.length > 0
    ? config.navigation
    : FALLBACK_NAV_ITEMS.filter((item) => canAccessBusinessTab(userRole, item.id));

  const baseSorted = source
    .filter((item) => item.visible && canAccessBusinessTab(userRole, item.id))
    .slice()
    .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));

  const customOrder = config?.user_preferences?.effective_menu_order ?? [];
  if (customOrder.length > 0) {
    const orderMap = new Map<string, number>();
    customOrder.forEach((id, idx) => orderMap.set(id, idx));
    baseSorted.sort((a, b) => {
      const idxA = orderMap.get(a.id);
      const idxB = orderMap.get(b.id);
      if (idxA !== undefined && idxB !== undefined) return idxA - idxB;
      if (idxA !== undefined) return -1;
      if (idxB !== undefined) return 1;
      return (a.sort_order ?? 0) - (b.sort_order ?? 0);
    });
  }

  return baseSorted.map((item) => ({
    ...item,
    IconComponent: resolveNavIcon(item.icon),
  }));
}

export function getEntitledBusinessTabIds(
  config: ExperienceConfiguration | null,
  userRole: UserRole
): Set<BusinessTab> {
  if (!config) {
    return new Set(
      FALLBACK_NAV_ITEMS
        .filter((item) => canAccessBusinessTab(userRole, item.id))
        .map((item) => item.id)
    );
  }

  const allowed = new Set<BusinessTab>();
  for (const item of config.navigation ?? []) {
    if (canAccessBusinessTab(userRole, item.id)) {
      allowed.add(item.id);
    }
  }
  for (const hiddenId of config.hidden_by_mode ?? []) {
    const tabId = hiddenId as BusinessTab;
    if (canAccessBusinessTab(userRole, tabId)) {
      allowed.add(tabId);
    }
  }

  return allowed;
}

/**
 * Mengelompokkan item navigasi untuk BusinessSidebar (desktop).
 */
export function groupUnifiedNavigation(items: UnifiedNavItem[]): UnifiedNavGroup[] {
  const groupsMap = new Map<string, UnifiedNavGroup>();

  for (const item of items) {
    const key = item.group || 'operasional';
    if (!groupsMap.has(key)) {
      groupsMap.set(key, {
        key,
        title: item.group_label || 'Operasional',
        items: [],
      });
    }
    groupsMap.get(key)!.items.push(item);
  }

  return Array.from(groupsMap.values()).filter((g) => g.items.length > 0);
}

/**
 * Membangun 3 slot utama di sekitar tombol Kasir terangkat + daftar drawer "Lainnya"
 * dari sumber navigasi terpadu yang SAMA dengan BusinessSidebar.
 */
export function buildMobileNavigationSlots(
  items: UnifiedNavItem[],
  config: ExperienceConfiguration | null,
  userRole: UserRole,
  maxPrimarySlots = 3
): {
  primarySlots: UnifiedNavItem[];
  drawerItems: UnifiedNavItem[];
} {
  const byId = new Map<BusinessTab, UnifiedNavItem>();
  for (const item of items) {
    byId.set(item.id, item);
  }

  const fallbackPreferred: Record<string, BusinessTab[]> = {
    cashier: ['sales_history', 'crm', 'preferences'],
    supervisor: ['dashboard', 'catalog', 'sales_history', 'reports'],
    admin: ['dashboard', 'catalog', 'sales_history', 'reports'],
    owner: ['dashboard', 'catalog', 'sales_history', 'reports'],
    super_admin: ['dashboard', 'catalog', 'sales_history', 'reports'],
  };

  const favoriteIds = (config?.user_preferences?.effective_favorite_menus ?? []) as BusinessTab[];
  const preferredIds: BusinessTab[] = [
    ...favoriteIds,
    ...(maxPrimarySlots === 3 && config?.mobile_primary_tabs && config.mobile_primary_tabs.length > 0
      ? config.mobile_primary_tabs
      : fallbackPreferred[userRole] || ['dashboard', 'catalog', 'sales_history', 'reports']),
  ];

  const primarySlots: UnifiedNavItem[] = [];
  const usedIds = new Set<BusinessTab>(['pos']);

  for (const id of preferredIds) {
    if (primarySlots.length >= maxPrimarySlots) break;
    if (usedIds.has(id)) continue;
    const matched = byId.get(id);
    if (matched) {
      primarySlots.push(matched);
      usedIds.add(id);
    }
  }

  // Lengkapi slot jika kurang dari maxPrimarySlots dari menu lain yang tersedia
  if (primarySlots.length < maxPrimarySlots) {
    for (const item of items) {
      if (primarySlots.length >= maxPrimarySlots) break;
      if (usedIds.has(item.id)) continue;
      primarySlots.push(item);
      usedIds.add(item.id);
    }
  }

  const drawerItems = items.filter((item) => !usedIds.has(item.id));

  return { primarySlots, drawerItems };
}

/**
 * Ambil judul tab yang selaras dengan Experience Mode aktif.
 */
export function resolveUnifiedTabTitle(
  tab: BusinessTab,
  items: UnifiedNavItem[],
  fallbackTitles: Record<string, string>
): string {
  const matched = items.find((i) => i.id === tab);
  if (matched) {
    return matched.label;
  }
  return fallbackTitles[tab] || 'SalamPOS';
}
