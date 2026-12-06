import React, { useCallback, useEffect, useState } from 'react';
import { apiClient } from '../../services/api/apiClient';
import { FormattedNumberInput } from '../../components/common/FormattedNumberInput';
import { CoreFeatureManagementPanel } from './CoreFeatureManagementPanel';
import {
  Check,
  Edit3,
  Gauge,
  Layers,
  Lock,
  PackagePlus,
  RefreshCw,
  ShieldCheck,
  Sliders,
  Trash2,
  X,
} from 'lucide-react';

export type CatalogSectionType =
  | 'plans'
  | 'features'
  | 'core_features'
  | 'plan_mapping'
  | 'functional_addons'
  | 'capacity_addons';

interface CommercialPlan {
  id: number;
  code: string;
  name: string;
  description: string | null;
  price_monthly: number;
  price_yearly: number;
  is_active: boolean;
  sort_order: number;
  subscribers_count: number;
  can_delete?: boolean;
  quotas: {
    max_branches: number;
    max_warehouses: number;
    max_cashiers: number;
    max_products: number;
    grace_period_days: number;
  };
  feature_ids: number[];
}

interface CatalogFeature {
  id: number;
  feature_key: string;
  name: string;
  description: string | null;
  module_id: number;
  module_code: string | null;
  module_name: string | null;
  feature_type: 'core' | 'plan' | 'addon' | 'future';
  is_core: boolean;
  is_active: boolean;
  implementation_status: 'implemented' | 'planned';
}

interface CatalogAddon {
  id: number;
  addon_code: string;
  name: string;
  description: string | null;
  addon_type: 'functional' | 'capacity';
  unit: string | null;
  price_monthly: number;
  price_yearly: number;
  is_active: boolean;
  is_sellable: boolean;
  metering_ready: boolean;
  implementation_ready: boolean;
  entitlement_key: string | null;
  entitlement_value: number | null;
  features: Array<{ id: number; feature_key: string; name: string; is_active: boolean; feature_type: string }>;
  dependencies: Array<{ dependency_type: string; required_addon_code: string; required_addon_name: string }>;
}

const fmtIdr = (n: number) => `Rp ${Math.round(n || 0).toLocaleString('id-ID')}`;

export const PlatformCatalogScreen: React.FC<{ section: CatalogSectionType }> = ({ section }) => {
  if (section === 'core_features') {
    return <CoreFeatureManagementPanel />;
  }

  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [feedback, setFeedback] = useState<{ type: 'ok' | 'err'; text: string } | null>(null);

  const [plans, setPlans] = useState<CommercialPlan[]>([]);
  const [features, setFeatures] = useState<CatalogFeature[]>([]);
  const [addons, setAddons] = useState<CatalogAddon[]>([]);
  const [mappingMatrix, setMappingMatrix] = useState<Record<number, number[]>>({});
  const [selectedPlanId, setSelectedPlanId] = useState<number | null>(null);
  const [featureFilter, setFeatureFilter] = useState<string>('all');

  // Edit modals
  const [editingPlan, setEditingPlan] = useState<CommercialPlan | null>(null);
  const [planForm, setPlanForm] = useState({ name: '', description: '', price_monthly: 0, price_yearly: 0, is_active: true, sort_order: 0 });

  const [editingFeature, setEditingFeature] = useState<CatalogFeature | null>(null);
  const [featureForm, setFeatureForm] = useState({ name: '', description: '', is_active: true });

  const [editingAddon, setEditingAddon] = useState<CatalogAddon | null>(null);
  const [addonForm, setAddonForm] = useState({ name: '', description: '', price_monthly: 0, price_yearly: 0, is_active: true, is_sellable: true });

  const loadData = useCallback(async () => {
    setLoading(true);
    try {
      if (section === 'plans') {
        const res: any = await apiClient.get('/platform/commercial/plans');
        setPlans(Array.isArray(res?.data) ? res.data : (res?.data?.data ?? []));
      } else if (section === 'features') {
        const res: any = await apiClient.get('/platform/commercial/features');
        setFeatures(Array.isArray(res?.data) ? res.data : (res?.data?.data ?? []));
      } else if (section === 'plan_mapping') {
        const res: any = await apiClient.get('/platform/commercial/plan-mapping');
        const data = res?.data?.plans ? res.data : (res?.data?.data ?? {});
        const loadedPlans: CommercialPlan[] = data.plans ?? [];
        setPlans(loadedPlans);
        setFeatures(data.features ?? []);
        setMappingMatrix(data.mappings ?? {});
        if (loadedPlans.length > 0 && !selectedPlanId) {
          setSelectedPlanId(loadedPlans[0].id);
        }
      } else {
        const res: any = await apiClient.get('/platform/commercial/addons');
        setAddons(Array.isArray(res?.data) ? res.data : (res?.data?.data ?? []));
      }
    } catch (e: any) {
      setFeedback({ type: 'err', text: e?.response?.data?.message || 'Gagal memuat data katalog komersial.' });
    } finally {
      setLoading(false);
    }
  }, [section, selectedPlanId]);

  useEffect(() => {
    setFeedback(null);
    loadData();
  }, [loadData]);

  const handleSavePlan = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editingPlan) return;
    if (!window.confirm(`Simpan perubahan paket ${editingPlan.code}? Perubahan harga hanya berlaku untuk invoice baru.`)) return;

    setSaving(true);
    try {
      await apiClient.put(`/platform/commercial/plans/${editingPlan.id}`, planForm);
      setEditingPlan(null);
      setFeedback({ type: 'ok', text: `Paket ${editingPlan.code} berhasil diperbarui.` });
      await loadData();
    } catch (err: any) {
      setFeedback({ type: 'err', text: err?.response?.data?.message || 'Gagal menyimpan paket.' });
    } finally {
      setSaving(false);
    }
  };

  const handleDeletePlan = async (plan: CommercialPlan) => {
    if (!window.confirm(`Hapus permanen paket "${plan.name}" (${plan.code})? Tindakan ini tidak dapat dibatalkan.`)) {
      return;
    }
    setSaving(true);
    try {
      await apiClient.delete(`/platform/commercial/plans/${plan.id}`);
      setFeedback({ type: 'ok', text: `Paket ${plan.code} berhasil dihapus.` });
      await loadData();
    } catch (err: any) {
      setFeedback({ type: 'err', text: err?.response?.data?.message || err?.message || 'Gagal menghapus paket.' });
    } finally {
      setSaving(false);
    }
  };

  const handleSaveFeature = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editingFeature) return;
    setSaving(true);
    try {
      await apiClient.put(`/platform/commercial/features/${editingFeature.id}`, featureForm);
      setEditingFeature(null);
      setFeedback({ type: 'ok', text: `Feature ${editingFeature.feature_key} berhasil diperbarui.` });
      await loadData();
    } catch (err: any) {
      setFeedback({ type: 'err', text: err?.response?.data?.message || 'Gagal memperbarui feature.' });
    } finally {
      setSaving(false);
    }
  };

  const handleSaveAddon = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editingAddon) return;
    if (!window.confirm(`Simpan perubahan Add-on ${editingAddon.addon_code}? Invoice lama tidak akan berubah.`)) return;
    setSaving(true);
    try {
      await apiClient.put(`/platform/commercial/addons/${editingAddon.id}`, addonForm);
      setEditingAddon(null);
      setFeedback({ type: 'ok', text: `Add-on ${editingAddon.addon_code} berhasil diperbarui.` });
      await loadData();
    } catch (err: any) {
      setFeedback({ type: 'err', text: err?.response?.data?.message || 'Gagal memperbarui add-on.' });
    } finally {
      setSaving(false);
    }
  };

  const toggleFeatureInPlan = (planId: number, featureId: number) => {
    setMappingMatrix((prev) => {
      const current = prev[planId] ?? [];
      const exists = current.includes(featureId);
      return {
        ...prev,
        [planId]: exists ? current.filter((id) => id !== featureId) : [...current, featureId],
      };
    });
  };

  const handleSavePlanMapping = async (planId: number) => {
    const plan = plans.find((p) => p.id === planId);
    if (!window.confirm(`Simpan pemetaan feature untuk paket ${plan?.code ?? planId}?`)) return;
    setSaving(true);
    try {
      await apiClient.put(`/platform/commercial/plan-mapping/${planId}`, {
        feature_ids: mappingMatrix[planId] ?? [],
      });
      setFeedback({ type: 'ok', text: `Pemetaan feature paket ${plan?.code ?? ''} berhasil disimpan.` });
    } catch (err: any) {
      setFeedback({ type: 'err', text: err?.response?.data?.message || 'Gagal menyimpan pemetaan.' });
    } finally {
      setSaving(false);
    }
  };

  const sectionMeta: Record<CatalogSectionType, { title: string; desc: string; icon: React.ReactNode }> = {
    plans: { title: 'Subscription Plans', desc: 'Kelola harga bulanan/tahunan, urutan tampilan, kuota dasar, dan status paket langganan.', icon: <Layers className="w-5 h-5 text-teal-600" /> },
    features: { title: 'Feature Catalog', desc: 'Master daftar fitur SalamPOS berdasarkan modul, jenis (core/plan/addon/future), dan status implementasi.', icon: <Sliders className="w-5 h-5 text-teal-600" /> },
    core_features: { title: 'Fasilitas Dasar', desc: 'Pengelolaan dinamis Core Features yang aktif secara global untuk seluruh tenant.', icon: <ShieldCheck className="w-5 h-5 text-teal-600" /> },
    plan_mapping: { title: 'Plan Feature Mapping', desc: 'Atur hak fitur untuk paket Starter, Professional, Business, dan Enterprise melalui tabel plan_features.', icon: <ShieldCheck className="w-5 h-5 text-teal-600" /> },
    functional_addons: { title: 'Functional Add-ons', desc: 'Kelola harga, status jual, dependency, dan feature yang dibuka oleh 10 Functional Add-on.', icon: <PackagePlus className="w-5 h-5 text-teal-600" /> },
    capacity_addons: { title: 'Capacity Add-ons', desc: 'Kelola harga dan kesiapan metering untuk 8 Capacity Add-on (cabang, gudang, kasir, produk, dll.).', icon: <Gauge className="w-5 h-5 text-teal-600" /> },
  };

  const meta = sectionMeta[section];
  const filteredAddons = addons.filter((a) =>
    section === 'functional_addons' ? a.addon_type === 'functional' : a.addon_type === 'capacity'
  );
  const filteredFeatures = features.filter((f) => featureFilter === 'all' || f.feature_type === featureFilter);

  return (
    <div className="space-y-6">
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 bg-white p-5 rounded-xl border border-slate-200 shadow-sm">
        <div className="flex items-start gap-3">
          <div className="p-2.5 rounded-lg bg-teal-50 border border-teal-100">{meta.icon}</div>
          <div>
            <h1 className="text-xl font-bold text-slate-900">{meta.title}</h1>
            <p className="text-sm text-slate-500 mt-0.5">{meta.desc}</p>
          </div>
        </div>
        <button
          type="button"
          onClick={loadData}
          className="inline-flex items-center gap-2 px-3.5 py-2 text-sm font-semibold rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50"
        >
          <RefreshCw className="w-4 h-4" />
          Muat Ulang
        </button>
      </div>

      {feedback && (
        <div className={`px-4 py-3 rounded-lg border text-sm font-medium flex items-center justify-between ${
          feedback.type === 'ok' ? 'bg-teal-50 border-teal-200 text-teal-800' : 'bg-rose-50 border-rose-200 text-rose-800'
        }`}>
          <span>{feedback.text}</span>
          <button type="button" onClick={() => setFeedback(null)}><X className="w-4 h-4" /></button>
        </div>
      )}

      {loading ? (
        <div className="bg-white rounded-xl border border-slate-200 p-12 text-center text-sm text-slate-500">Memuat data katalog...</div>
      ) : null}

      {/* SECTION: PLANS */}
      {!loading && section === 'plans' && (
        <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4">
          {plans.map((p) => (
            <div key={p.id} className="bg-white rounded-xl border border-slate-200 p-5 shadow-sm flex flex-col justify-between space-y-4">
              <div>
                <div className="flex items-center justify-between gap-2">
                  <span className="text-xs font-bold uppercase tracking-wider px-2 py-0.5 rounded bg-slate-100 text-slate-700">{p.code}</span>
                  <span className={`text-xs font-semibold px-2 py-0.5 rounded-full ${p.is_active ? 'bg-teal-100 text-teal-800' : 'bg-slate-200 text-slate-600'}`}>
                    {p.is_active ? 'Aktif' : 'Nonaktif'}
                  </span>
                </div>
                <h3 className="text-lg font-bold text-slate-900 mt-2">{p.name}</h3>
                <p className="text-xs text-slate-500 mt-1 line-clamp-2">{p.description || '—'}</p>

                <div className="mt-4 pt-3 border-t border-slate-100 space-y-1 tabular-nums">
                  <div className="flex justify-between text-sm">
                    <span className="text-slate-500">Bulanan</span>
                    <span className="font-bold text-slate-900">{fmtIdr(p.price_monthly)}</span>
                  </div>
                  <div className="flex justify-between text-sm">
                    <span className="text-slate-500">Tahunan</span>
                    <span className="font-bold text-teal-700">{fmtIdr(p.price_yearly)}</span>
                  </div>
                </div>

                <div className="mt-3 pt-3 border-t border-slate-100 text-xs text-slate-600 space-y-1 tabular-nums">
                  <div className="flex justify-between"><span>Cabang / Gudang</span><span>{p.quotas.max_branches} / {p.quotas.max_warehouses}</span></div>
                  <div className="flex justify-between"><span>Kasir / Produk</span><span>{p.quotas.max_cashiers} / {p.quotas.max_products || 'Unlimited'}</span></div>
                  <div className="flex justify-between"><span>Feature Terpetakan</span><span className="font-semibold">{p.feature_ids.length} fitur</span></div>
                  <div className="flex justify-between"><span>Tenant Aktif</span><span className="font-semibold">{p.subscribers_count} toko</span></div>
                </div>
              </div>

              <div className="flex items-center gap-2">
                <button
                  type="button"
                  onClick={() => {
                    setEditingPlan(p);
                    setPlanForm({
                      name: p.name,
                      description: p.description || '',
                      price_monthly: p.price_monthly,
                      price_yearly: p.price_yearly,
                      is_active: p.is_active,
                      sort_order: p.sort_order,
                    });
                  }}
                  className="flex-1 inline-flex items-center justify-center gap-2 px-3 py-2 text-sm font-semibold rounded-lg bg-teal-600 text-white hover:bg-teal-700"
                >
                  <Edit3 className="w-4 h-4" />
                  Ubah Paket & Harga
                </button>
                {p.can_delete && (
                  <button
                    type="button"
                    disabled={saving}
                    onClick={() => handleDeletePlan(p)}
                    title={`Hapus paket ${p.code}`}
                    className="inline-flex items-center justify-center gap-1.5 px-3 py-2 text-sm font-semibold rounded-lg border border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100 disabled:opacity-50"
                  >
                    <Trash2 className="w-4 h-4" />
                    Hapus
                  </button>
                )}
              </div>
            </div>
          ))}
        </div>
      )}

      {/* SECTION: FEATURES */}
      {!loading && section === 'features' && (
        <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <div className="p-4 border-b border-slate-200 flex flex-wrap gap-2">
            {['all', 'core', 'plan', 'addon', 'future'].map((t) => (
              <button
                key={t}
                type="button"
                onClick={() => setFeatureFilter(t)}
                className={`px-3 py-1.5 rounded-lg text-xs font-semibold uppercase ${
                  featureFilter === t ? 'bg-teal-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'
                }`}
              >
                {t === 'all' ? `Semua (${features.length})` : t}
              </button>
            ))}
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 text-slate-600 text-xs uppercase border-b border-slate-200">
                <tr>
                  <th className="px-4 py-3">Feature Key</th>
                  <th className="px-4 py-3">Nama & Keterangan</th>
                  <th className="px-4 py-3">Modul</th>
                  <th className="px-4 py-3">Jenis</th>
                  <th className="px-4 py-3">Implementasi</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {filteredFeatures.map((f) => (
                  <tr key={f.id} className="hover:bg-slate-50">
                    <td className="px-4 py-3 font-mono text-xs text-slate-800">{f.feature_key}</td>
                    <td className="px-4 py-3">
                      <div className="font-semibold text-slate-900">{f.name}</div>
                      <div className="text-xs text-slate-500">{f.description || '—'}</div>
                    </td>
                    <td className="px-4 py-3 text-xs text-slate-600">{f.module_name || f.module_code}</td>
                    <td className="px-4 py-3">
                      <span className={`px-2 py-0.5 rounded text-xs font-semibold uppercase ${
                        f.feature_type === 'core' ? 'bg-teal-100 text-teal-800'
                          : f.feature_type === 'future' ? 'bg-amber-100 text-amber-800'
                          : f.feature_type === 'addon' ? 'bg-indigo-100 text-indigo-800'
                          : 'bg-sky-100 text-sky-800'
                      }`}>{f.feature_type}</span>
                    </td>
                    <td className="px-4 py-3 text-xs">
                      {f.implementation_status === 'implemented' ? 'Tersedia' : 'Planned (Future)'}
                    </td>
                    <td className="px-4 py-3">
                      <span className={`px-2 py-0.5 rounded-full text-xs font-semibold ${f.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'}`}>
                        {f.is_active ? 'Aktif' : 'Nonaktif'}
                      </span>
                    </td>
                    <td className="px-4 py-3 text-right">
                      <button
                        type="button"
                        onClick={() => {
                          setEditingFeature(f);
                          setFeatureForm({ name: f.name, description: f.description || '', is_active: f.is_active });
                        }}
                        className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-semibold rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-100"
                      >
                        <Edit3 className="w-3.5 h-3.5" /> Edit
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* SECTION: PLAN MAPPING */}
      {!loading && section === 'plan_mapping' && (
        <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <div className="p-4 border-b border-slate-200 flex flex-wrap items-center justify-between gap-3">
            <div className="flex flex-wrap gap-2">
              {plans.map((p) => (
                <button
                  key={p.id}
                  type="button"
                  onClick={() => setSelectedPlanId(p.id)}
                  className={`px-3.5 py-2 rounded-lg text-sm font-semibold ${
                    selectedPlanId === p.id ? 'bg-teal-600 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                  }`}
                >
                  {p.code} ({(mappingMatrix[p.id] ?? []).length})
                </button>
              ))}
            </div>
            {selectedPlanId && (
              <button
                type="button"
                disabled={saving}
                onClick={() => handleSavePlanMapping(selectedPlanId)}
                className="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-teal-600 text-white text-sm font-semibold hover:bg-teal-700 disabled:opacity-50"
              >
                <Check className="w-4 h-4" />
                Simpan Mapping Paket
              </button>
            )}
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 text-slate-600 text-xs uppercase border-b border-slate-200">
                <tr>
                  <th className="px-4 py-3">Feature</th>
                  <th className="px-4 py-3">Jenis</th>
                  {plans.map((p) => (
                    <th key={p.id} className="px-4 py-3 text-center">{p.code}</th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {features.map((f) => {
                  const locked = f.feature_type === 'future' || !f.is_active;
                  return (
                    <tr key={f.id} className={locked ? 'bg-slate-50 opacity-60' : 'hover:bg-slate-50'}>
                      <td className="px-4 py-2.5">
                        <div className="font-semibold text-slate-900">{f.name}</div>
                        <div className="font-mono text-xs text-slate-500">{f.feature_key}</div>
                      </td>
                      <td className="px-4 py-2.5 text-xs uppercase font-semibold text-slate-600">{f.feature_type}</td>
                      {plans.map((p) => {
                        const checked = (mappingMatrix[p.id] ?? []).includes(f.id) || f.is_core;
                        return (
                          <td key={p.id} className="px-4 py-2.5 text-center">
                            {f.is_core ? (
                              <span title="Core selalu aktif" className="inline-flex items-center justify-center w-5 h-5 rounded bg-teal-100 text-teal-700">
                                <Lock className="w-3 h-3" />
                              </span>
                            ) : (
                              <input
                                type="checkbox"
                                disabled={locked || p.id !== selectedPlanId}
                                checked={checked}
                                onChange={() => toggleFeatureInPlan(p.id, f.id)}
                                className="w-4 h-4 accent-teal-600 rounded cursor-pointer disabled:cursor-not-allowed"
                              />
                            )}
                          </td>
                        );
                      })}
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* SECTION: FUNCTIONAL & CAPACITY ADDONS */}
      {!loading && (section === 'functional_addons' || section === 'capacity_addons') && (
        <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 text-slate-600 text-xs uppercase border-b border-slate-200">
                <tr>
                  <th className="px-4 py-3">Kode & Nama</th>
                  <th className="px-4 py-3">Harga Bulanan</th>
                  <th className="px-4 py-3">Harga Tahunan</th>
                  <th className="px-4 py-3">{section === 'functional_addons' ? 'Feature & Dependency' : 'Entitlement & Metering'}</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {filteredAddons.map((a) => (
                  <tr key={a.id} className="hover:bg-slate-50">
                    <td className="px-4 py-3">
                      <div className="font-mono text-xs font-bold text-teal-700">{a.addon_code}</div>
                      <div className="font-semibold text-slate-900">{a.name}</div>
                      <div className="text-xs text-slate-500">{a.description || '—'}</div>
                    </td>
                    <td className="px-4 py-3 font-semibold tabular-nums">{fmtIdr(a.price_monthly)}</td>
                    <td className="px-4 py-3 font-semibold tabular-nums text-teal-700">{fmtIdr(a.price_yearly)}</td>
                    <td className="px-4 py-3 text-xs space-y-1">
                      {section === 'functional_addons' ? (
                        <>
                          <div className="flex flex-wrap gap-1">
                            {a.features.map((f) => (
                              <span key={f.id} className="px-1.5 py-0.5 bg-slate-100 rounded font-mono text-[11px]">{f.feature_key}</span>
                            ))}
                          </div>
                          {a.dependencies.length > 0 && (
                            <div className="text-amber-700 font-medium">
                              Requires: {a.dependencies.map((d) => d.required_addon_code).join(', ')}
                            </div>
                          )}
                        </>
                      ) : (
                        <>
                          <div className="font-mono">{a.entitlement_key} (+{a.entitlement_value} {a.unit})</div>
                          <span className={`inline-block px-2 py-0.5 rounded text-[11px] font-semibold ${
                            a.metering_ready ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'
                          }`}>
                            {a.metering_ready ? 'Metering Siap' : 'Belum Ada Metering'}
                          </span>
                        </>
                      )}
                    </td>
                    <td className="px-4 py-3 text-xs space-y-1">
                      <div>
                        <span className={`px-2 py-0.5 rounded-full font-semibold ${a.is_active ? 'bg-teal-100 text-teal-800' : 'bg-slate-200 text-slate-600'}`}>
                          {a.is_active ? 'Aktif' : 'Nonaktif'}
                        </span>
                      </div>
                      <div>
                        <span className={`px-2 py-0.5 rounded-full font-semibold ${a.is_sellable ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-700'}`}>
                          {a.is_sellable ? 'Dapat Dijual' : 'Tidak Dijual'}
                        </span>
                      </div>
                    </td>
                    <td className="px-4 py-3 text-right">
                      <button
                        type="button"
                        onClick={() => {
                          setEditingAddon(a);
                          setAddonForm({
                            name: a.name,
                            description: a.description || '',
                            price_monthly: a.price_monthly,
                            price_yearly: a.price_yearly,
                            is_active: a.is_active,
                            is_sellable: a.is_sellable,
                          });
                        }}
                        className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-semibold rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-100"
                      >
                        <Edit3 className="w-3.5 h-3.5" /> Kelola
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* MODAL: EDIT PLAN */}
      {editingPlan && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4">
          <form onSubmit={handleSavePlan} className="bg-white rounded-xl max-w-lg w-full p-6 space-y-4 shadow-xl">
            <div className="flex items-center justify-between">
              <h3 className="text-lg font-bold text-slate-900">Edit Paket {editingPlan.code}</h3>
              <button type="button" onClick={() => setEditingPlan(null)}><X className="w-5 h-5 text-slate-400" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1">Nama Paket</label>
                <input type="text" required value={planForm.name} onChange={(e) => setPlanForm({ ...planForm, name: e.target.value })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
              </div>
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1">Deskripsi</label>
                <textarea rows={2} value={planForm.description} onChange={(e) => setPlanForm({ ...planForm, description: e.target.value })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-semibold text-slate-700 mb-1">Harga Bulanan (Rp)</label>
                  <FormattedNumberInput value={planForm.price_monthly} onChange={(v: number) => setPlanForm({ ...planForm, price_monthly: v })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm tabular-nums" />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-700 mb-1">Harga Tahunan (Rp)</label>
                  <FormattedNumberInput value={planForm.price_yearly} onChange={(v: number) => setPlanForm({ ...planForm, price_yearly: v })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm tabular-nums" />
                </div>
              </div>
              <div className="grid grid-cols-2 gap-3 items-center">
                <div>
                  <label className="block text-xs font-semibold text-slate-700 mb-1">Urutan Tampilan</label>
                  <input type="number" min={0} value={planForm.sort_order} onChange={(e) => setPlanForm({ ...planForm, sort_order: Number(e.target.value) })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm tabular-nums" />
                </div>
                <label className="inline-flex items-center gap-2 text-sm font-semibold text-slate-700 mt-5">
                  <input type="checkbox" checked={planForm.is_active} onChange={(e) => setPlanForm({ ...planForm, is_active: e.target.checked })} className="w-4 h-4 accent-teal-600" />
                  Paket Aktif
                </label>
              </div>
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <button type="button" onClick={() => setEditingPlan(null)} className="px-4 py-2 text-sm font-semibold rounded-lg border border-slate-200 text-slate-700">Batal</button>
              <button type="submit" disabled={saving} className="px-4 py-2 text-sm font-semibold rounded-lg bg-teal-600 text-white hover:bg-teal-700">Simpan</button>
            </div>
          </form>
        </div>
      )}

      {/* MODAL: EDIT FEATURE */}
      {editingFeature && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4">
          <form onSubmit={handleSaveFeature} className="bg-white rounded-xl max-w-md w-full p-6 space-y-4 shadow-xl">
            <div className="flex items-center justify-between">
              <h3 className="text-lg font-bold text-slate-900">Edit Feature</h3>
              <button type="button" onClick={() => setEditingFeature(null)}><X className="w-5 h-5 text-slate-400" /></button>
            </div>
            <div className="text-xs font-mono bg-slate-100 px-3 py-2 rounded text-slate-700">{editingFeature.feature_key}</div>
            <div className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1">Nama Feature</label>
                <input type="text" required value={featureForm.name} onChange={(e) => setFeatureForm({ ...featureForm, name: e.target.value })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
              </div>
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1">Keterangan</label>
                <textarea rows={2} value={featureForm.description} onChange={(e) => setFeatureForm({ ...featureForm, description: e.target.value })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
              </div>
              <label className="inline-flex items-center gap-2 text-sm font-semibold text-slate-700">
                <input
                  type="checkbox"
                  disabled={editingFeature.is_core || editingFeature.feature_type === 'future'}
                  checked={featureForm.is_active}
                  onChange={(e) => setFeatureForm({ ...featureForm, is_active: e.target.checked })}
                  className="w-4 h-4 accent-teal-600"
                />
                Status Aktif {editingFeature.is_core ? '(Core terkunci)' : editingFeature.feature_type === 'future' ? '(Future terkunci)' : ''}
              </label>
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <button type="button" onClick={() => setEditingFeature(null)} className="px-4 py-2 text-sm font-semibold rounded-lg border border-slate-200 text-slate-700">Batal</button>
              <button type="submit" disabled={saving} className="px-4 py-2 text-sm font-semibold rounded-lg bg-teal-600 text-white hover:bg-teal-700">Simpan</button>
            </div>
          </form>
        </div>
      )}

      {/* MODAL: EDIT ADDON */}
      {editingAddon && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4">
          <form onSubmit={handleSaveAddon} className="bg-white rounded-xl max-w-lg w-full p-6 space-y-4 shadow-xl">
            <div className="flex items-center justify-between">
              <h3 className="text-lg font-bold text-slate-900">Kelola Add-on {editingAddon.addon_code}</h3>
              <button type="button" onClick={() => setEditingAddon(null)}><X className="w-5 h-5 text-slate-400" /></button>
            </div>
            {!editingAddon.implementation_ready && (
              <div className="p-3 rounded-lg bg-amber-50 border border-amber-200 text-xs text-amber-800">
                Add-on ini belum memiliki implementasi/metering yang siap sehingga tidak dapat diaktifkan untuk penjualan.
              </div>
            )}
            <div className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1">Nama Produk</label>
                <input type="text" required value={addonForm.name} onChange={(e) => setAddonForm({ ...addonForm, name: e.target.value })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
              </div>
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1">Deskripsi</label>
                <textarea rows={2} value={addonForm.description} onChange={(e) => setAddonForm({ ...addonForm, description: e.target.value })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-semibold text-slate-700 mb-1">Harga Bulanan (Rp)</label>
                  <FormattedNumberInput value={addonForm.price_monthly} onChange={(v: number) => setAddonForm({ ...addonForm, price_monthly: v })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm tabular-nums" />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-700 mb-1">Harga Tahunan (Rp)</label>
                  <FormattedNumberInput value={addonForm.price_yearly} onChange={(v: number) => setAddonForm({ ...addonForm, price_yearly: v })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm tabular-nums" />
                </div>
              </div>
              <div className="flex gap-6 pt-1">
                <label className="inline-flex items-center gap-2 text-sm font-semibold text-slate-700">
                  <input type="checkbox" disabled={!editingAddon.implementation_ready} checked={addonForm.is_active} onChange={(e) => setAddonForm({ ...addonForm, is_active: e.target.checked })} className="w-4 h-4 accent-teal-600" />
                  Katalog Aktif
                </label>
                <label className="inline-flex items-center gap-2 text-sm font-semibold text-slate-700">
                  <input type="checkbox" disabled={!editingAddon.implementation_ready} checked={addonForm.is_sellable} onChange={(e) => setAddonForm({ ...addonForm, is_sellable: e.target.checked })} className="w-4 h-4 accent-teal-600" />
                  Dapat Dijual
                </label>
              </div>
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <button type="button" onClick={() => setEditingAddon(null)} className="px-4 py-2 text-sm font-semibold rounded-lg border border-slate-200 text-slate-700">Batal</button>
              <button type="submit" disabled={saving} className="px-4 py-2 text-sm font-semibold rounded-lg bg-teal-600 text-white hover:bg-teal-700">Simpan</button>
            </div>
          </form>
        </div>
      )}
    </div>
  );
};
