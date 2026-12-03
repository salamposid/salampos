import React, { useState } from 'react';
import {
  ShoppingBag,
  Receipt,
  BarChart3,
  Package,
  Boxes,
  Landmark,
  Users,
  ChevronLeft,
  ChevronRight,
  Printer,
  Sliders,
  Truck,
  Globe,
  Store,
  ShieldCheck,
  LifeBuoy,
  FileBarChart2,
} from 'lucide-react';
import { canAccessBusinessTab, normalizeUserRole } from '../../utils/navigation';
import { BusinessTab } from '../../App';

interface BusinessSidebarProps {
  activeTab: string;
  setActiveTab: (tab: BusinessTab) => void;
  tenantName?: string;
  currentUser?: any;
}

export const BusinessSidebar: React.FC<BusinessSidebarProps> = ({
  activeTab,
  setActiveTab,
  tenantName = 'SalamPOS Store',
  currentUser,
}) => {
  const [isCollapsed, setIsCollapsed] = useState(() => {
    return localStorage.getItem('salampos_sidebar_collapsed') === 'true';
  });

  const toggleSidebar = () => {
    setIsCollapsed((prev) => {
      const next = !prev;
      localStorage.setItem('salampos_sidebar_collapsed', String(next));
      return next;
    });
  };

  const userRole = normalizeUserRole(currentUser?.role, currentUser?.email);

  const menuGroups = [
    {
      title: 'Operasional',
      items: [
        { id: 'pos', label: 'Kasir (POS)', icon: ShoppingBag },
        { id: 'sales_history', label: 'Riwayat Transaksi', icon: Receipt },
        { id: 'omnichannel', label: 'Omnichannel & Toko', icon: Globe },
        { id: 'dashboard', label: 'Executive BI', icon: BarChart3 },
        { id: 'reports', label: 'Pusat Laporan', icon: FileBarChart2 },
      ],
    },
    {
      title: 'Produk & Gudang',
      items: [
        { id: 'catalog', label: 'Master Produk', icon: Package },
        { id: 'inventory', label: 'Stok & Gudang', icon: Boxes },
        { id: 'procurement', label: 'Pengadaan & PO', icon: Truck },
      ],
    },
    {
      title: 'Keuangan & CRM',
      items: [
        { id: 'finance', label: 'Keuangan SAK EMKM', icon: Landmark },
        { id: 'crm', label: 'Pelanggan', icon: Users },
      ],
    },
    {
      title: 'Pengaturan & Sistem',
      items: [
        { id: 'store_settings', label: 'Pengaturan Toko', icon: Store },
        { id: 'audit_logs', label: 'Audit & Aktivitas', icon: ShieldCheck },
        { id: 'support_tickets', label: 'Bantuan & Tiket', icon: LifeBuoy },
        { id: 'devices', label: 'Perangkat Kasir', icon: Printer },
        { id: 'preferences', label: 'Preferensi Saya', icon: Sliders },
      ],
    },
  ];

  const visibleGroups = menuGroups
    .map((group) => ({
      ...group,
      items: group.items.filter((item) => canAccessBusinessTab(userRole, item.id as BusinessTab)),
    }))
    .filter((group) => group.items.length > 0);

  return (
    <aside
      className={`bg-[#115E59] text-white md:my-2.5 md:ml-3 md:rounded-l-2xl md:rounded-r-none shadow-sm shrink-0 hidden md:flex flex-col justify-between transition-[width] duration-300 ease-out select-none ${
        isCollapsed ? 'w-16' : 'w-[220px]'
      }`}
    >
      <div className="flex-1 overflow-y-auto overflow-x-hidden">
        {/* Menu Items */}
        <div className="py-3 pl-2 pr-0 space-y-3">
          {visibleGroups.map((group) => (
            <div key={group.title}>
              {!isCollapsed && (
                <p className="text-[10px] font-bold uppercase tracking-wider text-teal-200/75 px-2.5 pr-3 mb-1">
                  {group.title}
                </p>
              )}
              <div className="space-y-0.5">
                {group.items.map((item) => {
                  const Icon = item.icon;
                  const isActive = activeTab === item.id;
                  return (
                    <div key={item.id} className="relative group">
                      <button
                        onClick={() => setActiveTab(item.id as BusinessTab)}
                        className={`relative w-full flex items-center text-[12.5px] rounded-l-xl rounded-r-none transition-[background-color,color] duration-200 ease-out cursor-pointer ${
                          isCollapsed ? 'justify-center py-2.5 px-2' : 'pl-3 pr-3 py-2 space-x-2.5'
                        } ${
                          isActive
                            ? 'bg-[#F8FAFC] text-[#0F766E] font-bold'
                            : 'text-teal-50/90 hover:bg-white/10 hover:text-white font-semibold'
                        }`}
                      >
                        {/* Left Accent Indicator */}
                        <span
                          aria-hidden="true"
                          className={`absolute left-1 top-1/2 -translate-y-1/2 w-1 rounded-full bg-[#0D9488] transition-all duration-200 ease-out ${
                            isActive ? 'h-4 opacity-100' : 'h-0 opacity-0'
                          }`}
                        />

                        {/* Inverted-Radius Concave Cutouts (Always mounted for smooth opacity fade) */}
                        <span
                          aria-hidden="true"
                          className={`pointer-events-none absolute right-0 -top-3 w-3 h-3 transition-opacity duration-200 ease-out ${
                            isActive ? 'opacity-100' : 'opacity-0'
                          }`}
                          style={{
                            background: 'radial-gradient(circle at 0 0, transparent 12px, #F8FAFC 12.5px)',
                          }}
                        />
                        <span
                          aria-hidden="true"
                          className={`pointer-events-none absolute right-0 -bottom-3 w-3 h-3 transition-opacity duration-200 ease-out ${
                            isActive ? 'opacity-100' : 'opacity-0'
                          }`}
                          style={{
                            background: 'radial-gradient(circle at 0 100%, transparent 12px, #F8FAFC 12.5px)',
                          }}
                        />

                        <Icon
                          className={`w-4 h-4 shrink-0 transition-colors duration-200 ${
                            isActive ? 'text-[#0D9488]' : 'text-teal-200/80 group-hover:text-white'
                          }`}
                        />
                        {!isCollapsed && <span className="truncate">{item.label}</span>}
                      </button>

                      {/* Tooltip for Collapsed State */}
                      {isCollapsed && (
                        <div className="absolute left-full ml-2 top-1/2 -translate-y-1/2 px-2.5 py-1 bg-slate-900 text-white text-[11px] font-bold rounded-lg shadow-lg whitespace-nowrap opacity-0 pointer-events-none group-hover:opacity-100 transition-opacity z-50">
                          {item.label}
                        </div>
                      )}
                    </div>
                  );
                })}
              </div>
            </div>
          ))}
        </div>
      </div>

      {/* Collapse Toggle Footer Button */}
      <div className="p-2.5 border-t border-teal-800/70">
        <button
          onClick={toggleSidebar}
          className="w-full p-2.5 rounded-xl hover:bg-white/10 text-teal-100/90 hover:text-white flex items-center justify-center space-x-2 transition-colors text-xs font-semibold cursor-pointer"
          title={isCollapsed ? 'Perluas Sidebar' : 'Ciutkan Sidebar'}
        >
          {isCollapsed ? (
            <ChevronRight className="w-4 h-4" />
          ) : (
            <>
              <ChevronLeft className="w-4 h-4" />
              <span>Ciutkan Sidebar</span>
            </>
          )}
        </button>
      </div>
    </aside>
  );
};
