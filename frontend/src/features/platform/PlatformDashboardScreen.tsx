import React, { useEffect, useState } from 'react';
import { usePlatformStore } from '../../stores/usePlatformStore';
import { getUserStorageKey } from '../../utils/ecosystem';
import { normalizeUserRole } from '../../utils/navigation';
import { setHashRoute } from '../../utils/navigation';
import { apiClient } from '../../services/api/apiClient';
import {
  Building2,
  TrendingUp,
  CreditCard,
  ShieldCheck,
  Zap,
  RefreshCw,
  ArrowUpRight,
  Users2,
} from 'lucide-react';

interface OverviewData {
  total_tenants: number;
  active_tenants: number;
  trial_tenants: number;
  suspended_tenants: number;
  total_users: number;
  total_transactions: number;
  total_gmv: number;
  estimated_mrr: number;
  retention_rate: number;
  onboarding_funnel: {
    registered: number;
    branch_setup: number;
    catalog_ready: number;
    transacting: number;
  };
  plan_distribution: Array<{
    id: number;
    code: string;
    name: string;
    tenants_count: number;
  }>;
  recent_tenants: Array<{
    id: number;
    name: string;
    business_code: string | null;
    email: string | null;
    status: string;
    owner_name: string | null;
    created_at: string | null;
  }>;
}

export const PlatformDashboardScreen: React.FC = () => {
  const { setActivePlatformTab } = usePlatformStore();
  const [overview, setOverview] = useState<OverviewData | null>(null);
  const [loading, setLoading] = useState(true);

  const loadOverview = async () => {
    try {
      const rawUser = localStorage.getItem(getUserStorageKey());
      const parsedUser = rawUser ? JSON.parse(rawUser) : null;
      const role = normalizeUserRole(parsedUser?.role);
      if (!['super_admin', 'platform_finance', 'platform_support'].includes(role)) {
        setLoading(false);
        return;
      }
    } catch {
      setLoading(false);
      return;
    }

    setLoading(true);
    try {
      const res: any = await apiClient.get('/platform/overview');
      const payload = res?.data?.total_tenants !== undefined ? res.data : res?.data?.data;
      if (payload) {
        setOverview(payload);
      }
    } catch {
      // ignore
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadOverview();
  }, []);

  const goToTab = (tab: 'tenants' | 'plans' | 'billing' | 'audit') => {
    setActivePlatformTab(tab);
    setHashRoute('platform', tab);
  };

  const formatRp = (val: number) => `Rp ${Math.round(val || 0).toLocaleString('id-ID')}`;

  const funnel = overview?.onboarding_funnel ?? {
    registered: 0,
    branch_setup: 0,
    catalog_ready: 0,
    transacting: 0,
  };
  const funnelMax = Math.max(funnel.registered, 1);

  return (
    <div className="space-y-6 animate-fade-in">
      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-black text-slate-800 tracking-tight">
            Dashboard Eksekutif SaaS SalamPOS
          </h1>
          <p className="text-xs text-slate-500 mt-1">
            Data real-time organisasi tenant, pendapatan berulang (MRR), volume transaksi POS, dan aktivasi toko.
          </p>
        </div>

        <div className="flex items-center space-x-2">
          <button
            type="button"
            onClick={loadOverview}
            disabled={loading}
            className="px-3 py-1.5 bg-white hover:bg-slate-50 text-slate-700 border border-slate-200 rounded-xl text-xs font-bold flex items-center space-x-1.5 transition-all cursor-pointer"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${loading ? 'animate-spin' : ''}`} />
            <span>Segarkan</span>
          </button>
          <span className="px-3 py-1.5 bg-emerald-50 text-emerald-700 border border-emerald-200 rounded-full text-xs font-bold flex items-center space-x-1.5">
            <span className="w-2 h-2 rounded-full bg-emerald-500 animate-ping" />
            <span>Sistem Operasional Normal</span>
          </span>
        </div>
      </div>

      {/* 4 Core SaaS Metric Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div className="bg-white p-5 rounded-2xl border border-slate-200 shadow-xs hover:border-teal-500 transition-all">
          <div className="flex justify-between items-start">
            <span className="text-xs font-bold uppercase text-slate-400 tracking-wider">
              Tenant Organisasi
            </span>
            <div className="p-2 bg-teal-50 text-teal-700 rounded-xl">
              <Building2 className="w-5 h-5" />
            </div>
          </div>
          <h2 className="text-2xl font-black text-slate-800 mt-2 tabular-nums">
            {(overview?.total_tenants ?? 0).toLocaleString('id-ID')} Toko
          </h2>
          <div className="flex items-center space-x-1 mt-2 text-xs font-semibold text-emerald-600">
            <ArrowUpRight className="w-3.5 h-3.5" />
            <span>{overview?.active_tenants ?? 0} aktif</span>
            <span className="text-slate-400 font-normal ml-1">
              · {overview?.trial_tenants ?? 0} uji coba
            </span>
          </div>
        </div>

        <div className="bg-white p-5 rounded-2xl border border-slate-200 shadow-xs hover:border-teal-500 transition-all">
          <div className="flex justify-between items-start">
            <span className="text-xs font-bold uppercase text-slate-400 tracking-wider">
              Estimasi MRR
            </span>
            <div className="p-2 bg-indigo-50 text-indigo-700 rounded-xl">
              <CreditCard className="w-5 h-5" />
            </div>
          </div>
          <h2 className="text-2xl font-black text-indigo-900 mt-2 tabular-nums">
            {formatRp(overview?.estimated_mrr ?? 0)}
          </h2>
          <div className="flex items-center space-x-1 mt-2 text-xs font-semibold text-slate-500">
            <TrendingUp className="w-3.5 h-3.5 text-teal-600" />
            <span>Dari langganan berstatus aktif</span>
          </div>
        </div>

        <div className="bg-white p-5 rounded-2xl border border-slate-200 shadow-xs hover:border-teal-500 transition-all">
          <div className="flex justify-between items-start">
            <span className="text-xs font-bold uppercase text-slate-400 tracking-wider">
              Volume Transaksi POS
            </span>
            <div className="p-2 bg-emerald-50 text-emerald-700 rounded-xl">
              <Zap className="w-5 h-5" />
            </div>
          </div>
          <h2 className="text-2xl font-black text-slate-800 mt-2 tabular-nums">
            {(overview?.total_transactions ?? 0).toLocaleString('id-ID')} Tx
          </h2>
          <p className="text-xs text-slate-400 mt-2 tabular-nums">
            GMV Merchant: <strong className="text-slate-700">{formatRp(overview?.total_gmv ?? 0)}</strong>
          </p>
        </div>

        <div className="bg-white p-5 rounded-2xl border border-slate-200 shadow-xs hover:border-teal-500 transition-all">
          <div className="flex justify-between items-start">
            <span className="text-xs font-bold uppercase text-slate-400 tracking-wider">
              Tingkat Retensi & Pengguna
            </span>
            <div className="p-2 bg-amber-50 text-amber-700 rounded-xl">
              <ShieldCheck className="w-5 h-5" />
            </div>
          </div>
          <h2 className="text-2xl font-black text-slate-800 mt-2 tabular-nums">
            {(overview?.retention_rate ?? 100).toLocaleString('id-ID')}%
          </h2>
          <p className="text-xs text-slate-500 mt-2 flex items-center space-x-1 tabular-nums">
            <Users2 className="w-3.5 h-3.5 text-slate-400" />
            <span>{(overview?.total_users ?? 0).toLocaleString('id-ID')} akun pengguna terdaftar</span>
          </p>
        </div>
      </div>

      {/* Middle Section: Onboarding Funnel & Plan Distribution */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="lg:col-span-2 bg-white rounded-2xl border border-slate-200 shadow-xs p-6">
          <div className="flex items-center justify-between border-b border-slate-100 pb-3 mb-4">
            <div>
              <h3 className="text-base font-bold text-slate-800">
                Corong Aktivasi Pelanggan Baru (Onboarding Funnel)
              </h3>
              <p className="text-xs text-slate-500">
                Progres aktual tenant dari pendaftaran hingga mulai bertransaksi di kasir POS
              </p>
            </div>
            <button
              type="button"
              onClick={() => goToTab('tenants')}
              className="text-xs font-bold text-teal-700 hover:text-teal-800 cursor-pointer"
            >
              Lihat Direktori →
            </button>
          </div>

          <div className="space-y-4">
            {[
              { label: '1. Organisasi Terdaftar', value: funnel.registered, color: 'bg-teal-600' },
              { label: '2. Cabang / Outlet Dikonfigurasi', value: funnel.branch_setup, color: 'bg-teal-500' },
              { label: '3. Katalog Produk Tersedia', value: funnel.catalog_ready, color: 'bg-emerald-500' },
              { label: '4. Aktif Bertransaksi POS', value: funnel.transacting, color: 'bg-indigo-500' },
            ].map((step) => {
              const pct = Math.round((step.value / funnelMax) * 100);
              return (
                <div key={step.label}>
                  <div className="flex justify-between text-xs font-semibold text-slate-700 mb-1">
                    <span>{step.label}</span>
                    <span className="tabular-nums font-bold">
                      {step.value.toLocaleString('id-ID')} Toko ({pct}%)
                    </span>
                  </div>
                  <div className="w-full h-2.5 bg-slate-100 rounded-full overflow-hidden">
                    <div className={`h-full rounded-full ${step.color}`} style={{ width: `${pct}%` }} />
                  </div>
                </div>
              );
            })}
          </div>
        </div>

        {/* Plan Distribution */}
        <div className="bg-white rounded-2xl border border-slate-200 shadow-xs p-6">
          <div className="flex items-center justify-between border-b border-slate-100 pb-3 mb-4">
            <h3 className="text-base font-bold text-slate-800">Distribusi Paket Langganan</h3>
            <button
              type="button"
              onClick={() => goToTab('plans')}
              className="text-xs font-bold text-teal-700 hover:text-teal-800 cursor-pointer"
            >
              Kelola →
            </button>
          </div>

          <div className="space-y-3">
            {(overview?.plan_distribution ?? []).length === 0 ? (
              <p className="text-xs text-slate-400">Belum ada paket langganan terdaftar.</p>
            ) : (
              (overview?.plan_distribution ?? []).map((plan) => (
                <div
                  key={plan.id}
                  className="p-3 bg-slate-50 rounded-xl border border-slate-100 flex items-center justify-between"
                >
                  <div>
                    <p className="text-xs font-bold text-slate-800">{plan.name}</p>
                    <p className="text-[10px] font-mono text-slate-400">{plan.code}</p>
                  </div>
                  <span className="px-2.5 py-1 bg-teal-50 text-teal-800 rounded-lg text-xs font-black tabular-nums">
                    {plan.tenants_count.toLocaleString('id-ID')} Tenant
                  </span>
                </div>
              ))
            )}
          </div>
        </div>
      </div>

      {/* Recent Tenants */}
      <div className="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
        <div className="p-5 border-b border-slate-100 flex items-center justify-between">
          <div>
            <h3 className="text-base font-bold text-slate-800">Organisasi Tenant Terbaru</h3>
            <p className="text-xs text-slate-500">Daftar toko terbaru yang terdaftar pada database SalamPOS</p>
          </div>
          <button
            type="button"
            onClick={() => goToTab('tenants')}
            className="text-xs font-bold text-teal-700 hover:text-teal-800 cursor-pointer"
          >
            Semua Tenant →
          </button>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="bg-slate-50 border-b border-slate-200 text-[11px] font-bold text-slate-500 uppercase">
                <th className="py-3 px-4">Nama Toko</th>
                <th className="py-3 px-4">Kode Bisnis</th>
                <th className="py-3 px-4">Pemilik</th>
                <th className="py-3 px-4">Status</th>
                <th className="py-3 px-4">Terdaftar</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {(overview?.recent_tenants ?? []).map((t) => (
                <tr key={t.id} className="hover:bg-slate-50/70">
                  <td className="py-3 px-4 font-bold text-slate-800">{t.name}</td>
                  <td className="py-3 px-4 font-mono text-teal-700 font-semibold">{t.business_code || '-'}</td>
                  <td className="py-3 px-4 text-slate-600">{t.owner_name || t.email || '-'}</td>
                  <td className="py-3 px-4">
                    <span
                      className={`px-2.5 py-0.5 rounded-full text-[10px] font-bold ${
                        t.status === 'active'
                          ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                          : 'bg-rose-50 text-rose-700 border border-rose-200'
                      }`}
                    >
                      {t.status === 'active' ? 'Aktif' : 'Ditangguhkan'}
                    </span>
                  </td>
                  <td className="py-3 px-4 text-slate-500 tabular-nums">
                    {t.created_at ? new Date(t.created_at).toLocaleDateString('id-ID') : '-'}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
};
