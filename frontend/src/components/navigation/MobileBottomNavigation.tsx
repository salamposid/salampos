import React, { useState, useEffect } from 'react';
import {
  LayoutDashboard,
  Package,
  ShoppingBag,
  BarChart3,
  Menu,
  Boxes,
  Users,
  ShieldAlert,
  LogOut,
  X,
  Printer,
  Sliders,
  Receipt,
  Truck,
  Globe,
  ShieldCheck,
} from 'lucide-react';
import { usePlatformStore } from '../../stores/usePlatformStore';
import { canAccessBusinessTab, normalizeUserRole } from '../../utils/navigation';
import { BusinessTab } from '../../App';

interface MobileBottomNavigationProps {
  activeTab: BusinessTab;
  setActiveTab: (tab: BusinessTab) => void;
  onLogout?: () => void;
  currentUser?: any;
}

export const MobileBottomNavigation: React.FC<MobileBottomNavigationProps> = ({
  activeTab,
  setActiveTab,
  onLogout,
  currentUser,
}) => {
  const { setAppContext } = usePlatformStore();
  const [isMoreDrawerOpen, setIsMoreDrawerOpen] = useState(false);

  const userRole = normalizeUserRole(currentUser?.role, currentUser?.email);

  // Close drawer on Escape
  useEffect(() => {
    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape' && isMoreDrawerOpen) {
        setIsMoreDrawerOpen(false);
      }
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [isMoreDrawerOpen]);

  // Determine standard 4 slots (left 2, right 2) around center Kasir button
  let leftSlot1: { id: BusinessTab; label: string; icon: any };
  let leftSlot2: { id: BusinessTab; label: string; icon: any };
  let rightSlot1: { id: BusinessTab; label: string; icon: any };

  if (userRole === 'cashier') {
    leftSlot1 = { id: 'sales_history', label: 'Riwayat', icon: Receipt };
    leftSlot2 = { id: 'crm', label: 'Pelanggan', icon: Users };
    rightSlot1 = { id: 'preferences', label: 'Preferensi', icon: Sliders };
  } else if (userRole === 'supervisor') {
    leftSlot1 = { id: 'dashboard', label: 'Beranda', icon: LayoutDashboard };
    leftSlot2 = { id: 'inventory', label: 'Stok', icon: Boxes };
    rightSlot1 = { id: 'sales_history', label: 'Riwayat', icon: Receipt };
  } else if (userRole === 'admin') {
    leftSlot1 = { id: 'dashboard', label: 'Beranda', icon: LayoutDashboard };
    leftSlot2 = { id: 'catalog', label: 'Produk', icon: Package };
    rightSlot1 = { id: 'inventory', label: 'Stok', icon: Boxes };
  } else {
    // owner & super_admin
    leftSlot1 = { id: 'dashboard', label: 'Beranda', icon: LayoutDashboard };
    leftSlot2 = { id: 'catalog', label: 'Produk', icon: Package };
    rightSlot1 = { id: 'finance', label: 'Keuangan', icon: BarChart3 };
  }

  const primaryTabIds: BusinessTab[] = [leftSlot1.id, leftSlot2.id, 'pos', rightSlot1.id];
  const isMoreActive = !primaryTabIds.includes(activeTab);

  // All secondary modules for the drawer
  const drawerCandidates: Array<{ id: BusinessTab; label: string; icon: any }> = [
    { id: 'sales_history', label: 'Riwayat Transaksi', icon: Receipt },
    { id: 'omnichannel', label: 'Omnichannel & Toko', icon: Globe },
    { id: 'catalog', label: 'Katalog Produk', icon: Package },
    { id: 'inventory', label: 'Stok & Gudang', icon: Boxes },
    { id: 'procurement', label: 'Pengadaan & PO', icon: Truck },
    { id: 'finance', label: 'Keuangan SAK EMKM', icon: BarChart3 },
    { id: 'crm', label: 'Pelanggan', icon: Users },
    { id: 'audit_logs', label: 'Audit & Aktivitas', icon: ShieldCheck },
    { id: 'devices', label: 'Perangkat Kasir', icon: Printer },
    { id: 'preferences', label: 'Preferensi Saya', icon: Sliders },
  ];

  // Filter drawer items by role and exclude those already in primary bar
  const visibleDrawerItems = drawerCandidates.filter(
    (item) =>
      item.id !== leftSlot1.id &&
      item.id !== leftSlot2.id &&
      item.id !== rightSlot1.id &&
      canAccessBusinessTab(userRole, item.id)
  );

  return (
    <>
      {/* 5-Item Mobile Bottom Navigation Bar */}
      <nav className="fixed bottom-0 left-0 right-0 z-40 bg-white/95 backdrop-blur-md border-t border-slate-200 md:hidden shadow-lg select-none pb-[env(safe-area-inset-bottom,0px)]">
        <div className="grid grid-cols-5 h-16 items-center px-1">
          {/* Slot 1 */}
          <button
            onClick={() => setActiveTab(leftSlot1.id)}
            className={`flex flex-col items-center justify-center h-full min-h-[48px] py-1 transition-all ${
              activeTab === leftSlot1.id ? 'text-[#0D9488]' : 'text-slate-500 hover:text-slate-800'
            }`}
          >
            <leftSlot1.icon className="w-5 h-5 mb-0.5" />
            <span className="text-xs font-semibold">{leftSlot1.label}</span>
          </button>

          {/* Slot 2 */}
          <button
            onClick={() => setActiveTab(leftSlot2.id)}
            className={`flex flex-col items-center justify-center h-full min-h-[48px] py-1 transition-all ${
              activeTab === leftSlot2.id ? 'text-[#0D9488]' : 'text-slate-500 hover:text-slate-800'
            }`}
          >
            <leftSlot2.icon className="w-5 h-5 mb-0.5" />
            <span className="text-xs font-semibold">{leftSlot2.label}</span>
          </button>

          {/* Slot 3: Transaksi POS (Menonjol & Terangkat / Raised Button) */}
          <div className="flex justify-center -mt-5">
            <button
              onClick={() => setActiveTab('pos')}
              className={`w-14 h-14 rounded-2xl flex flex-col items-center justify-center shadow-lg transition-transform active:scale-95 ${
                activeTab === 'pos'
                  ? 'bg-gradient-to-br from-teal-500 to-[#115E59] text-white ring-4 ring-teal-100'
                  : 'bg-[#0D9488] text-white shadow-teal-600/30'
              }`}
            >
              <ShoppingBag className="w-6 h-6" />
              <span className="text-[10px] font-black tracking-tight mt-0.5 uppercase">Kasir</span>
            </button>
          </div>

          {/* Slot 4 */}
          <button
            onClick={() => setActiveTab(rightSlot1.id)}
            className={`flex flex-col items-center justify-center h-full min-h-[48px] py-1 transition-all ${
              activeTab === rightSlot1.id ? 'text-[#0D9488]' : 'text-slate-500 hover:text-slate-800'
            }`}
          >
            <rightSlot1.icon className="w-5 h-5 mb-0.5" />
            <span className="text-xs font-semibold">{rightSlot1.label}</span>
          </button>

          {/* Slot 5: Lainnya */}
          <button
            onClick={() => setIsMoreDrawerOpen(true)}
            className={`flex flex-col items-center justify-center h-full min-h-[48px] py-1 transition-all relative ${
              isMoreActive || isMoreDrawerOpen ? 'text-[#0D9488]' : 'text-slate-500 hover:text-slate-800'
            }`}
          >
            <div className="relative">
              <Menu className="w-5 h-5 mb-0.5" />
              {isMoreActive && (
                <span className="absolute -top-0.5 -right-0.5 w-2 h-2 rounded-full bg-[#0D9488] ring-2 ring-white" />
              )}
            </div>
            <span className="text-xs font-semibold">Lainnya</span>
          </button>
        </div>
      </nav>

      {/* Drawer "Lainnya" Mobile */}
      {isMoreDrawerOpen && (
        <div
          onClick={() => setIsMoreDrawerOpen(false)}
          className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/60 backdrop-blur-xs md:hidden animate-fade-in"
        >
          <div
            onClick={(e) => e.stopPropagation()}
            className="bg-white rounded-t-3xl shadow-2xl w-full max-h-[80vh] overflow-y-auto p-5 border-t border-slate-100 pb-[calc(1.5rem+env(safe-area-inset-bottom,0px))]"
          >
            <div className="flex justify-between items-center border-b border-slate-100 pb-3 mb-4">
              <h3 className="font-extrabold text-sm text-slate-800">Modul Tambahan & Pengaturan</h3>
              <button
                type="button"
                onClick={() => setIsMoreDrawerOpen(false)}
                className="p-1.5 text-slate-400 hover:text-slate-600 rounded-lg hover:bg-slate-100"
                aria-label="Tutup drawer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="grid grid-cols-2 gap-3 text-xs mb-4">
              {visibleDrawerItems.map((item) => {
                const Icon = item.icon;
                const isItemActive = activeTab === item.id;
                return (
                  <button
                    key={item.id}
                    onClick={() => {
                      setActiveTab(item.id);
                      setIsMoreDrawerOpen(false);
                    }}
                    className={`p-3 border rounded-2xl flex flex-col items-center justify-center space-y-1.5 transition-all cursor-pointer ${
                      isItemActive
                        ? 'bg-teal-50 border-teal-300 text-[#0F766E] shadow-2xs font-bold'
                        : 'bg-slate-50 hover:bg-teal-50/50 border-slate-200 text-slate-700'
                    }`}
                  >
                    <Icon className={`w-6 h-6 ${isItemActive ? 'text-[#0D9488]' : 'text-slate-600'}`} />
                    <span className="font-bold text-center">{item.label}</span>
                  </button>
                );
              })}
            </div>

            <div className="space-y-2 pt-2 border-t border-slate-100 text-xs">
              {userRole === 'super_admin' && (
                <button
                  onClick={() => {
                    setAppContext('platform');
                    setIsMoreDrawerOpen(false);
                  }}
                  className="w-full py-2.5 px-4 bg-slate-900 text-teal-300 font-bold rounded-xl flex items-center justify-center space-x-2"
                >
                  <ShieldAlert className="w-4 h-4 text-teal-400" />
                  <span>Buka Platform Console</span>
                </button>
              )}

              {onLogout && (
                <button
                  onClick={() => {
                    setIsMoreDrawerOpen(false);
                    onLogout();
                  }}
                  className="w-full py-2.5 px-4 bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold rounded-xl flex items-center justify-center space-x-2 transition-colors"
                >
                  <LogOut className="w-4 h-4" />
                  <span>Keluar Akun (Logout)</span>
                </button>
              )}
            </div>
          </div>
        </div>
      )}
    </>
  );
};
