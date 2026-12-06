import React, { useCallback, useEffect, useState } from 'react';
import { apiClient } from '../../services/api/apiClient';
import { KeyRound, Plus, Power, RefreshCw, X } from 'lucide-react';

export const PlatformEntitlementInspectorScreen: React.FC = () => {
  const [tenants, setTenants] = useState<Array<{ id: number; name: string }>>([]);
  const [selectedTenantId, setSelectedTenantId] = useState<number>(() => {
    const saved = sessionStorage.getItem('salampos_inspector_tenant_id');
    return saved ? Number(saved) : 1;
  });

  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<any>(null);
  const [feedback, setFeedback] = useState<{ type: 'ok' | 'err'; text: string } | null>(null);

  const [showOverrideModal, setShowOverrideModal] = useState(false);
  const [overrideForm, setOverrideForm] = useState({
    override_type: 'feature_grant' as 'feature_grant' | 'feature_revoke' | 'quota_adjustment',
    target_key: '',
    value: 1,
    reason: '',
    starts_at: '',
    expires_at: '',
  });
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    apiClient.get('/platform/commercial/subscriptions').then((res: any) => {
      const rawList = Array.isArray(res?.data) ? res.data : (res?.data?.data ?? []);
      const list = rawList.map((r: any) => ({ id: r.tenant_id, name: r.tenant_name }));
      setTenants(list);
      if (list.length > 0 && !list.some((t: any) => t.id === selectedTenantId)) {
        setSelectedTenantId(list[0].id);
      }
    }).catch(() => {});
  }, [selectedTenantId]);

  const loadEntitlements = useCallback(async (tid: number) => {
    if (!tid) return;
    setLoading(true);
    try {
      const res: any = await apiClient.get(`/platform/commercial/tenants/${tid}/entitlements`);
      setData(res?.data?.tenant ? res.data : (res?.data?.data ?? null));
    } catch (e: any) {
      setFeedback({ type: 'err', text: e?.response?.data?.message || 'Gagal memuat entitlement tenant.' });
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    loadEntitlements(selectedTenantId);
  }, [selectedTenantId, loadEntitlements]);

  const handleCreateOverride = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!window.confirm('Terapkan override entitlement ini pada tenant?')) return;
    setSaving(true);
    try {
      await apiClient.post(`/platform/commercial/tenants/${selectedTenantId}/overrides`, {
        override_type: overrideForm.override_type,
        target_key: overrideForm.target_key.trim(),
        value: overrideForm.override_type === 'quota_adjustment' ? Number(overrideForm.value) : null,
        reason: overrideForm.reason,
        starts_at: overrideForm.starts_at || null,
        expires_at: overrideForm.expires_at || null,
      });
      setShowOverrideModal(false);
      setOverrideForm({ override_type: 'feature_grant', target_key: '', value: 1, reason: '', starts_at: '', expires_at: '' });
      setFeedback({ type: 'ok', text: 'Override entitlement berhasil diterapkan & dicatat ke audit log.' });
      await loadEntitlements(selectedTenantId);
    } catch (err: any) {
      setFeedback({ type: 'err', text: err?.response?.data?.message || 'Gagal menyimpan override.' });
    } finally {
      setSaving(false);
    }
  };

  const handleToggleOverride = async (overrideId: number) => {
    if (!window.confirm('Ubah status aktif override ini?')) return;
    try {
      await apiClient.post(`/platform/commercial/overrides/${overrideId}/toggle`);
      await loadEntitlements(selectedTenantId);
    } catch (err: any) {
      setFeedback({ type: 'err', text: err?.response?.data?.message || 'Gagal mengubah status override.' });
    }
  };

  const ent = data?.entitlements;
  const featureList = ent?.features ? Object.values(ent.features) as any[] : [];
  const quotasList = ent?.quotas ? Object.values(ent.quotas) as any[] : [];
  const addonsList = ent?.addons ?? [];
  const overrideHistory = data?.override_history ?? [];

  return (
    <div className="space-y-6">
      <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4 bg-white p-5 rounded-xl border border-slate-200 shadow-sm">
        <div className="flex items-start gap-3">
          <div className="p-2.5 rounded-lg bg-teal-50 border border-teal-100">
            <KeyRound className="w-5 h-5 text-teal-600" />
          </div>
          <div>
            <h1 className="text-xl font-bold text-slate-900">Tenant Entitlement Inspector & Overrides</h1>
            <p className="text-sm text-slate-500 mt-0.5">Sumber kebenaran tunggal dari TenantEntitlementService::getEntitlementDetails().</p>
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <select
            value={selectedTenantId}
            onChange={(e) => setSelectedTenantId(Number(e.target.value))}
            className="px-3 py-2 border border-slate-300 rounded-lg text-sm font-semibold text-slate-800 bg-white"
          >
            {tenants.map((t) => (
              <option key={t.id} value={t.id}>{t.name} (#{t.id})</option>
            ))}
          </select>
          <button
            type="button"
            onClick={() => loadEntitlements(selectedTenantId)}
            className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-semibold rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50"
          >
            <RefreshCw className="w-4 h-4" /> Refresh
          </button>
          <button
            type="button"
            onClick={() => setShowOverrideModal(true)}
            className="inline-flex items-center gap-1.5 px-3.5 py-2 text-sm font-semibold rounded-lg bg-teal-600 text-white hover:bg-teal-700"
          >
            <Plus className="w-4 h-4" /> Tambah Override
          </button>
        </div>
      </div>

      {feedback && (
        <div className={`px-4 py-3 rounded-lg border text-sm font-medium flex items-center justify-between ${
          feedback.type === 'ok' ? 'bg-teal-50 border-teal-200 text-teal-800' : 'bg-rose-50 border-rose-200 text-rose-800'
        }`}>
          <span>{feedback.text}</span>
          <button type="button" onClick={() => setFeedback(null)}><X className="w-4 h-4" /></button>
        </div>
      )}

      {loading || !ent ? (
        <div className="bg-white rounded-xl border border-slate-200 p-10 text-center text-sm text-slate-500">Memuat entitlement tenant...</div>
      ) : (
        <>
          {/* Summary */}
          <div className="grid grid-cols-1 sm:grid-cols-4 gap-4">
            <div className="bg-white p-4 rounded-xl border border-slate-200">
              <div className="text-xs text-slate-500">Paket Dasar</div>
              <div className="text-lg font-bold text-slate-900 mt-1">{ent.plan?.code ?? 'Tanpa Paket'}</div>
            </div>
            <div className="bg-white p-4 rounded-xl border border-slate-200">
              <div className="text-xs text-slate-500">Lifecycle State</div>
              <div className="text-lg font-bold text-teal-700 uppercase mt-1">{ent.lifecycle_state}</div>
            </div>
            <div className="bg-white p-4 rounded-xl border border-slate-200">
              <div className="text-xs text-slate-500">Feature Efektif Aktif</div>
              <div className="text-lg font-bold text-slate-900 tabular-nums mt-1">{ent.effective_features?.length ?? 0}</div>
            </div>
            <div className="bg-white p-4 rounded-xl border border-slate-200">
              <div className="text-xs text-slate-500">Add-on Aktif</div>
              <div className="text-lg font-bold text-slate-900 tabular-nums mt-1">{addonsList.length}</div>
            </div>
          </div>

          {/* Quotas Table */}
          <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
            <div className="px-5 py-3.5 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2">
              <span className="font-bold text-slate-900">Rincian Kuota &amp; Pemakaian Aktual</span>
              <button
                type="button"
                disabled={saving}
                onClick={async () => {
                  if (!selectedTenantId) return;
                  setSaving(true);
                  try {
                    await apiClient.post(`/platform/commercial/tenants/${selectedTenantId}/reconcile-capacity`);
                    setFeedback({ type: 'ok', text: 'Rekonsiliasi pemakaian kapasitas berhasil dijalankan.' });
                    await loadEntitlements(selectedTenantId);
                  } catch (e: any) {
                    setFeedback({ type: 'err', text: e?.response?.data?.message || 'Gagal melakukan rekonsiliasi kapasitas.' });
                  } finally {
                    setSaving(false);
                  }
                }}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border border-teal-200 bg-teal-50 text-teal-700 hover:bg-teal-100 disabled:opacity-50 cursor-pointer"
              >
                <RefreshCw className="w-3.5 h-3.5" />
                Rekonsiliasi Kapasitas
              </button>
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm text-left">
                <thead className="bg-slate-50 text-xs uppercase text-slate-600 border-b border-slate-200">
                  <tr>
                    <th className="px-4 py-2.5">Quota Key</th>
                    <th className="px-4 py-2.5 text-right">Base</th>
                    <th className="px-4 py-2.5 text-right">Add-on / Override</th>
                    <th className="px-4 py-2.5 text-right">Pemakaian Aktual</th>
                    <th className="px-4 py-2.5 text-right">Batas Efektif</th>
                    <th className="px-4 py-2.5 text-right">Persentase</th>
                    <th className="px-4 py-2.5">Status</th>
                    <th className="px-4 py-2.5">Metering</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100 tabular-nums">
                  {quotasList.map((q: any) => {
                    const statusBadge =
                      q.status === 'exceeded'
                        ? 'bg-rose-100 text-rose-800'
                        : q.status === 'warning'
                          ? 'bg-amber-100 text-amber-800'
                          : q.status === 'normal'
                            ? 'bg-emerald-100 text-emerald-800'
                            : 'bg-slate-100 text-slate-600';
                    const statusLabel =
                      q.status === 'exceeded'
                        ? 'Melewati Batas'
                        : q.status === 'warning'
                          ? 'Mendekati Batas'
                          : q.status === 'normal'
                            ? 'Normal'
                            : 'Unlimited';

                    const extraTotal = Number(q.capacity_addons || 0) + Number(q.legacy_settings_extra || 0) + Number(q.override_adjustment || 0);

                    return (
                      <tr key={q.quota_key}>
                        <td className="px-4 py-2.5 font-mono text-xs">{q.quota_key}</td>
                        <td className="px-4 py-2.5 text-right">{q.base_plan}</td>
                        <td className="px-4 py-2.5 text-right text-teal-700">{extraTotal >= 0 ? `+${extraTotal}` : extraTotal}</td>
                        <td className="px-4 py-2.5 text-right font-semibold text-slate-900">{q.used ?? 0}</td>
                        <td className="px-4 py-2.5 text-right font-bold text-slate-900">{q.is_unlimited ? 'Unlimited' : q.effective}</td>
                        <td className="px-4 py-2.5 text-right">{q.is_unlimited || !q.effective ? '—' : `${q.percentage ?? 0}%`}</td>
                        <td className="px-4 py-2.5 text-xs">
                          <span className={`px-2 py-0.5 rounded-full font-semibold ${statusBadge}`}>{statusLabel}</span>
                        </td>
                        <td className="px-4 py-2.5 text-xs">{q.metering_ready ? 'Siap' : 'Fondasi'}</td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </div>

          {/* Override History */}
          <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
            <div className="px-5 py-3.5 border-b border-slate-200 font-bold text-slate-900">Riwayat & Status Entitlement Override</div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm text-left">
                <thead className="bg-slate-50 text-xs uppercase text-slate-600 border-b border-slate-200">
                  <tr>
                    <th className="px-4 py-2.5">Jenis</th>
                    <th className="px-4 py-2.5">Target</th>
                    <th className="px-4 py-2.5">Nilai</th>
                    <th className="px-4 py-2.5">Alasan & Pembuat</th>
                    <th className="px-4 py-2.5">Masa Berlaku</th>
                    <th className="px-4 py-2.5 text-right">Status</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {overrideHistory.length === 0 ? (
                    <tr><td colSpan={6} className="px-4 py-6 text-center text-xs text-slate-400">Belum ada override untuk tenant ini.</td></tr>
                  ) : overrideHistory.map((ov: any) => (
                    <tr key={ov.id}>
                      <td className="px-4 py-2.5 text-xs font-semibold uppercase">{ov.override_type}</td>
                      <td className="px-4 py-2.5 font-mono text-xs">{ov.target_key}</td>
                      <td className="px-4 py-2.5 tabular-nums">{ov.value ?? '—'}</td>
                      <td className="px-4 py-2.5 text-xs">
                        <div className="text-slate-800">{ov.reason}</div>
                        <div className="text-slate-400">Oleh: {ov.created_by_name || 'Platform Admin'}</div>
                      </td>
                      <td className="px-4 py-2.5 text-xs tabular-nums text-slate-500">
                        {ov.starts_at ? ov.starts_at.slice(0, 10) : 'Sekarang'} s/d {ov.expires_at ? ov.expires_at.slice(0, 10) : 'Permanen'}
                      </td>
                      <td className="px-4 py-2.5 text-right">
                        <button
                          type="button"
                          onClick={() => handleToggleOverride(ov.id)}
                          className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold ${
                            ov.is_active ? 'bg-teal-100 text-teal-800' : 'bg-slate-200 text-slate-600'
                          }`}
                        >
                          <Power className="w-3 h-3" /> {ov.is_active ? 'Aktif' : 'Nonaktif'}
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>

          {/* Feature Sources */}
          <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
            <div className="px-5 py-3.5 border-b border-slate-200 font-bold text-slate-900">Detail Sumber Entitlement Fitur</div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm text-left">
                <thead className="bg-slate-50 text-xs uppercase text-slate-600 border-b border-slate-200">
                  <tr>
                    <th className="px-4 py-2.5">Feature Key</th>
                    <th className="px-4 py-2.5">Status</th>
                    <th className="px-4 py-2.5">Sumber Entitlement</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {featureList.map((f: any) => (
                    <tr key={f.feature_key}>
                      <td className="px-4 py-2.5">
                        <div className="font-semibold text-slate-900">{f.name}</div>
                        <div className="font-mono text-xs text-slate-500">{f.feature_key}</div>
                      </td>
                      <td className="px-4 py-2.5">
                        <span className={`px-2 py-0.5 rounded-full text-xs font-semibold ${
                          f.enabled ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'
                        }`}>
                          {f.enabled ? 'Aktif' : (f.blocked_reason || 'Tidak Tersedia')}
                        </span>
                      </td>
                      <td className="px-4 py-2.5">
                        <div className="flex flex-wrap gap-1.5">
                          {(f.sources ?? []).length === 0 ? (
                            <span className="text-xs text-slate-400">—</span>
                          ) : (f.sources ?? []).map((s: any, idx: number) => (
                            <span key={idx} className="px-2 py-0.5 rounded bg-slate-100 text-xs font-medium text-slate-700">
                              {s.source}{s.plan_code ? `: ${s.plan_code}` : ''}{s.addon_code ? `: ${s.addon_code}` : ''}{s.override_type ? `: ${s.override_type}` : ''}
                            </span>
                          ))}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        </>
      )}

      {showOverrideModal && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4">
          <form onSubmit={handleCreateOverride} className="bg-white rounded-xl max-w-md w-full p-6 space-y-4 shadow-xl">
            <div className="flex items-center justify-between">
              <h3 className="text-lg font-bold text-slate-900">Tambah Entitlement Override</h3>
              <button type="button" onClick={() => setShowOverrideModal(false)}><X className="w-5 h-5 text-slate-400" /></button>
            </div>
            <div className="space-y-3">
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1">Jenis Override</label>
                <select
                  value={overrideForm.override_type}
                  onChange={(e) => setOverrideForm({ ...overrideForm, override_type: e.target.value as any })}
                  className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"
                >
                  <option value="feature_grant">Feature Grant</option>
                  <option value="feature_revoke">Feature Revoke</option>
                  <option value="quota_adjustment">Quota Adjustment</option>
                </select>
              </div>
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1">
                  {overrideForm.override_type === 'quota_adjustment' ? 'Quota Key (mis. max_branches)' : 'Feature Key (mis. inventory.multi_warehouse)'}
                </label>
                <input
                  type="text"
                  required
                  value={overrideForm.target_key}
                  onChange={(e) => setOverrideForm({ ...overrideForm, target_key: e.target.value })}
                  className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm font-mono"
                />
              </div>
              {overrideForm.override_type === 'quota_adjustment' && (
                <div>
                  <label className="block text-xs font-semibold text-slate-700 mb-1">Penyesuaian Kuota (+/-)</label>
                  <input
                    type="number"
                    required
                    value={overrideForm.value}
                    onChange={(e) => setOverrideForm({ ...overrideForm, value: Number(e.target.value) })}
                    className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm tabular-nums"
                  />
                </div>
              )}
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1">Alasan (Wajib untuk Audit Log)</label>
                <textarea
                  required
                  rows={2}
                  value={overrideForm.reason}
                  onChange={(e) => setOverrideForm({ ...overrideForm, reason: e.target.value })}
                  className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"
                />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-semibold text-slate-700 mb-1">Mulai (Opsional)</label>
                  <input type="date" value={overrideForm.starts_at} onChange={(e) => setOverrideForm({ ...overrideForm, starts_at: e.target.value })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-700 mb-1">Berakhir (Opsional)</label>
                  <input type="date" value={overrideForm.expires_at} onChange={(e) => setOverrideForm({ ...overrideForm, expires_at: e.target.value })} className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
                </div>
              </div>
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <button type="button" onClick={() => setShowOverrideModal(false)} className="px-4 py-2 text-sm font-semibold rounded-lg border border-slate-200 text-slate-700">Batal</button>
              <button type="submit" disabled={saving} className="px-4 py-2 text-sm font-semibold rounded-lg bg-teal-600 text-white hover:bg-teal-700">Simpan Override</button>
            </div>
          </form>
        </div>
      )}
    </div>
  );
};
