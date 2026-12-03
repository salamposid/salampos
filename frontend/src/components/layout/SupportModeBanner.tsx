import React from 'react';
import { usePlatformStore } from '../../stores/usePlatformStore';
import { getConsoleUrl, getEcosystemInfo } from '../../utils/ecosystem';
import { setHashRoute } from '../../utils/navigation';
import { ShieldAlert, LogOut } from 'lucide-react';

export const SupportModeBanner: React.FC = () => {
  const { impersonatedTenant, stopImpersonation } = usePlatformStore();

  if (!impersonatedTenant) return null;

  const handleExitSupport = () => {
    const eco = getEcosystemInfo();
    stopImpersonation();
    if (eco.is_multi_host) {
      window.location.href = getConsoleUrl();
    } else {
      setHashRoute('platform', 'tenants');
    }
  };

  return (
    <div className="bg-gradient-to-r from-amber-500 via-orange-600 to-amber-600 text-white px-4 py-2.5 shadow-md sticky top-0 z-50 flex flex-wrap items-center justify-between text-xs font-semibold gap-2">
      <div className="flex items-center space-x-2">
        <span className="p-1 bg-white/20 rounded-md">
          <ShieldAlert className="w-4 h-4 text-white animate-pulse" />
        </span>
        <div>
          <span className="uppercase tracking-wider font-extrabold bg-black/20 px-2 py-0.5 rounded text-[10px] mr-2">
            Mode Bantuan Aktif (Support Impersonation)
          </span>
          <span>
            Anda sedang menginspeksi toko: <strong className="underline decoration-white/60">{impersonatedTenant.name}</strong> ({impersonatedTenant.business_code})
          </span>
        </div>
      </div>

      <div className="flex items-center space-x-2">
        <span className="text-[11px] text-amber-100 hidden sm:inline">
          Seluruh aktivitas terekam ke Platform Audit Log
        </span>
        <button
          onClick={handleExitSupport}
          className="px-3 py-1 bg-white hover:bg-amber-50 text-orange-800 font-bold rounded-lg shadow-xs flex items-center space-x-1.5 transition-all text-xs active:scale-95"
        >
          <LogOut className="w-3.5 h-3.5" />
          <span>Keluar dari Toko Ini</span>
        </button>
      </div>
    </div>
  );
};
