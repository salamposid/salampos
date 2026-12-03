import React, { useEffect, useState } from 'react';
import { apiClient } from '../../services/api/apiClient';
import { UserCog, Plus, RefreshCw, X, CheckCircle2 } from 'lucide-react';

interface StaffItem {
  id: number;
  name: string;
  email: string;
  role: 'super_admin' | 'platform_finance' | 'platform_support';
  status: string;
  created_at: string;
}

export const PlatformTeamScreen: React.FC = () => {
  const [staff, setStaff] = useState<StaffItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [feedback, setFeedback] = useState<string | null>(null);

  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [role, setRole] = useState<'super_admin' | 'platform_finance' | 'platform_support'>('platform_support');
  const [saving, setSaving] = useState(false);

  const loadTeam = async () => {
    setLoading(true);
    try {
      const res: any = await apiClient.get('/platform/team');
      const list = Array.isArray(res?.data) ? res.data : (res?.data?.data ?? []);
      setStaff(list);
    } catch {
      // ignore
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadTeam();
  }, []);

  const handleCreate = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setFeedback(null);
    try {
      await apiClient.post('/platform/team', { name, email, password, role });
      setName('');
      setEmail('');
      setPassword('');
      setIsModalOpen(false);
      setFeedback('Anggota tim platform berhasil ditambahkan.');
      await loadTeam();
      setTimeout(() => setFeedback(null), 3500);
    } catch {
      setFeedback('Gagal menambahkan staf (pastikan email unik & sandi minimal 8 karakter).');
    } finally {
      setSaving(false);
    }
  };

  const handleRoleChange = async (id: number, nextRole: string) => {
    try {
      await apiClient.post(`/platform/team/${id}/role`, { role: nextRole });
      setFeedback('Peran staf platform berhasil diperbarui.');
      await loadTeam();
      setTimeout(() => setFeedback(null), 3000);
    } catch {
      // ignore
    }
  };

  const roleLabel = (r: string) => {
    switch (r) {
      case 'super_admin':
        return 'Super Admin (Akses Penuh)';
      case 'platform_finance':
        return 'Tim Finance (Billing & MRR)';
      case 'platform_support':
        return 'Tim Support (Helpdesk & Bantuan)';
      default:
        return r;
    }
  };

  return (
    <div className="space-y-6 animate-fade-in">
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-black text-slate-800 tracking-tight flex items-center space-x-2">
            <UserCog className="w-6 h-6 text-[#0D9488]" />
            <span>Tim Platform & Hak Akses (RBAC)</span>
          </h1>
          <p className="text-xs text-slate-500 mt-1">
            Kelola akun operator internal SalamPOS (Super Admin, Tim Finance, dan Tim Customer Support).
          </p>
        </div>

        <div className="flex items-center space-x-2">
          <button
            type="button"
            onClick={loadTeam}
            disabled={loading}
            className="px-3.5 py-2 bg-white hover:bg-slate-50 text-slate-700 border border-slate-200 rounded-xl text-xs font-bold flex items-center space-x-1.5 cursor-pointer"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${loading ? 'animate-spin' : ''}`} />
            <span>Muat Ulang</span>
          </button>
          <button
            type="button"
            onClick={() => setIsModalOpen(true)}
            className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold flex items-center space-x-1.5 cursor-pointer"
          >
            <Plus className="w-4 h-4" />
            <span>Tambah Operator</span>
          </button>
        </div>
      </div>

      {feedback && (
        <div className="p-3 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-xl text-xs font-bold flex items-center space-x-2">
          <CheckCircle2 className="w-4 h-4 text-emerald-600" />
          <span>{feedback}</span>
        </div>
      )}

      <div className="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="bg-slate-50/80 border-b border-slate-200 text-[11px] font-bold text-slate-500 uppercase tracking-wider">
                <th className="py-3.5 px-4">Nama Operator</th>
                <th className="py-3.5 px-4">Email Login</th>
                <th className="py-3.5 px-4">Peran RBAC</th>
                <th className="py-3.5 px-4 text-center">Status</th>
                <th className="py-3.5 px-4 text-right">Ubah Peran</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {staff.map((s) => (
                <tr key={s.id} className="hover:bg-slate-50/70">
                  <td className="py-3.5 px-4 font-bold text-slate-800">{s.name}</td>
                  <td className="py-3.5 px-4 text-slate-600 font-mono">{s.email}</td>
                  <td className="py-3.5 px-4">
                    <span className="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-teal-50 text-teal-800 border border-teal-200">
                      {roleLabel(s.role)}
                    </span>
                  </td>
                  <td className="py-3.5 px-4 text-center">
                    <span className="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                      {s.status === 'active' ? 'Aktif' : s.status}
                    </span>
                  </td>
                  <td className="py-3.5 px-4 text-right">
                    <select
                      value={s.role}
                      onChange={(e) => handleRoleChange(s.id, e.target.value)}
                      className="px-2.5 py-1 border border-slate-200 rounded-lg text-[11px] font-bold bg-white cursor-pointer"
                    >
                      <option value="super_admin">Super Admin</option>
                      <option value="platform_finance">Tim Finance</option>
                      <option value="platform_support">Tim Support</option>
                    </select>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {isModalOpen && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4">
          <div className="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden border border-slate-200">
            <div className="p-4 border-b border-slate-100 flex items-center justify-between">
              <h3 className="font-bold text-sm text-slate-800">Tambah Operator Internal Platform</h3>
              <button type="button" onClick={() => setIsModalOpen(false)} className="p-1 text-slate-400 cursor-pointer">
                <X className="w-4 h-4" />
              </button>
            </div>
            <form onSubmit={handleCreate} className="p-5 space-y-3.5 text-xs">
              <div>
                <label className="block font-bold text-slate-700 mb-1">Nama Lengkap</label>
                <input
                  type="text"
                  required
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  className="w-full px-3 py-2 border border-slate-200 rounded-xl"
                />
              </div>
              <div>
                <label className="block font-bold text-slate-700 mb-1">Email</label>
                <input
                  type="email"
                  required
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  className="w-full px-3 py-2 border border-slate-200 rounded-xl"
                />
              </div>
              <div>
                <label className="block font-bold text-slate-700 mb-1">Kata Sandi Minimal 8 Karakter</label>
                <input
                  type="password"
                  required
                  minLength={8}
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  className="w-full px-3 py-2 border border-slate-200 rounded-xl"
                />
              </div>
              <div>
                <label className="block font-bold text-slate-700 mb-1">Peran RBAC</label>
                <select
                  value={role}
                  onChange={(e) => setRole(e.target.value as any)}
                  className="w-full px-3 py-2 border border-slate-200 rounded-xl"
                >
                  <option value="platform_support">Tim Support (Helpdesk & Bantuan)</option>
                  <option value="platform_finance">Tim Finance (Billing & MRR)</option>
                  <option value="super_admin">Super Admin (Akses Penuh)</option>
                </select>
              </div>
              <div className="flex justify-end space-x-2 pt-2">
                <button
                  type="button"
                  onClick={() => setIsModalOpen(false)}
                  className="px-4 py-2 bg-slate-100 text-slate-700 rounded-xl font-bold cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={saving}
                  className="px-4 py-2 bg-[#0D9488] text-white rounded-xl font-bold cursor-pointer disabled:opacity-50"
                >
                  {saving ? 'Menyimpan...' : 'Simpan Operator'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
};
