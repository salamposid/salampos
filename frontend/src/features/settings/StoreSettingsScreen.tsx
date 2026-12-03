import React, { useEffect, useState } from 'react';
import {
  Store,
  Building2,
  Users,
  Clock,
  Percent,
  CheckCircle2,
  Loader2,
  Plus,
  Pencil,
  Upload,
  Trash2,
  X,
  ShieldCheck,
  CreditCard,
  KeyRound,
  ShoppingBag,
  UtensilsCrossed,
  Layers,
  Package,
  UserCheck,
  Ban,
} from 'lucide-react';
import { TenantSubscriptionTab } from './TenantSubscriptionTab';
import {
  storeSettingsService,
  type StoreProfile,
  type StoreBranch,
  type StoreEmployee,
  type StoreShiftSettings,
  type StoreTaxSettings,
  type StorePosSettings,
} from '../../services/api/storeSettingsService';
import { usePosStore } from '../../stores/usePosStore';
import { FormattedNumberInput } from '../../components/common/FormattedNumberInput';

type SettingsTab = 'profile' | 'branches' | 'employees' | 'pos' | 'shift' | 'tax' | 'subscription';

export const StoreSettingsScreen: React.FC = () => {
  const [activeTab, setActiveTab] = useState<SettingsTab>('profile');
  const [isLoading, setIsLoading] = useState(true);
  const [isSaving, setIsSaving] = useState(false);
  const [toast, setToast] = useState<string | null>(null);

  const [profile, setProfile] = useState<StoreProfile | null>(null);
  const [isEditingProfile, setIsEditingProfile] = useState(false);
  const [profileSnapshot, setProfileSnapshot] = useState<StoreProfile | null>(null);
  const [logoFile, setLogoFile] = useState<File | null>(null);
  const [logoPreview, setLogoPreview] = useState<string | null>(null);

  const [branches, setBranches] = useState<StoreBranch[]>([]);
  const [employees, setEmployees] = useState<StoreEmployee[]>([]);
  const [shiftSettings, setShiftSettings] = useState<StoreShiftSettings>({
    require_open_shift: true,
    default_opening_cash: 200000,
    variance_tolerance: 5000,
    blind_close: false,
    require_variance_note: true,
    shifts: [
      { name: 'Shift Pagi', start_time: '07:00', end_time: '15:00' },
      { name: 'Shift Siang / Malam', start_time: '15:00', end_time: '23:00' },
    ],
  });
  const [taxSettings, setTaxSettings] = useState<StoreTaxSettings>({
    tax_enabled: true,
    tax_name: 'PPN',
    tax_rate: 11,
    tax_inclusive: false,
    rounding_mode: 0,
    rounding_label: 'Pembulatan Kasir',
    rounding_direction: 'nearest',
  });
  const [posSettings, setPosSettings] = useState<StorePosSettings>({
    enable_fnb_mode: usePosStore.getState().enableFnbMode,
    enable_multi_unit: usePosStore.getState().enableMultiUnit,
    recipient_mode: usePosStore.getState().recipientMode,
  });

  // Branch Modal
  const [branchModalOpen, setBranchModalOpen] = useState(false);
  const [editingBranch, setEditingBranch] = useState<StoreBranch | null>(null);
  const [branchForm, setBranchForm] = useState({
    name: '',
    branch_code: '',
    branch_type: 'store' as 'store' | 'outlet' | 'office' | 'kiosk',
    phone: '',
    email: '',
    address: '',
    manager_name: '',
    manager_phone: '',
    is_main_branch: false,
    status: 'active' as 'active' | 'inactive',
  });

  // Employee Modal
  const [empModalOpen, setEmpModalOpen] = useState(false);
  const [resetPwdEmp, setResetPwdEmp] = useState<StoreEmployee | null>(null);
  const [resetPwdForm, setResetPwdForm] = useState({ password: '', password_confirmation: '' });
  const [editingEmp, setEditingEmp] = useState<StoreEmployee | null>(null);
  const [empForm, setEmpForm] = useState({
    name: '',
    email: '',
    phone: '',
    role: 'cashier' as 'cashier' | 'supervisor' | 'admin' | 'owner',
    status: 'active' as 'active' | 'inactive',
    branch_id: '' as string | number,
    password: '',
  });

  const showToast = (msg: string) => {
    setToast(msg);
    setTimeout(() => setToast(null), 4000);
  };

  const loadAll = async () => {
    setIsLoading(true);
    try {
      const data = await storeSettingsService.getAll();
      setProfile(data.profile);
      setLogoPreview(data.profile.logo || null);
      setBranches(data.branches || []);
      setEmployees(data.employees || []);
      if (data.shift_settings) setShiftSettings(data.shift_settings);
      if (data.tax_settings) setTaxSettings(data.tax_settings);
      if (data.pos_settings) {
        setPosSettings(data.pos_settings);
        usePosStore.getState().syncStorePosSettings(data.pos_settings);
      }
    } catch {
      // keep fallback state
    } finally {
      setIsLoading(false);
    }
  };

  useEffect(() => {
    loadAll();
  }, []);

  const handleSaveProfile = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!profile) return;
    setIsSaving(true);
    try {
      const fd = new FormData();
      fd.append('name', profile.name);
      if (profile.legal_name) fd.append('legal_name', profile.legal_name);
      if (profile.tax_number) fd.append('tax_number', profile.tax_number);
      fd.append('email', profile.email);
      fd.append('phone', profile.phone);
      if (profile.address) fd.append('address', profile.address);
      if (profile.slogan) fd.append('slogan', profile.slogan);
      if (profile.receipt_footer) fd.append('receipt_footer', profile.receipt_footer);
      if (logoFile) fd.append('logo', logoFile);

      const updated = await storeSettingsService.updateProfile(fd);
      setProfile(updated.profile);
      setProfileSnapshot(updated.profile);
      setLogoFile(null);
      setLogoPreview(updated.profile.logo || logoPreview);
      setIsEditingProfile(false);
      showToast('Identitas & profil toko berhasil disimpan.');
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Gagal menyimpan profil toko.');
    } finally {
      setIsSaving(false);
    }
  };

  const startEditProfile = () => {
    setProfileSnapshot(profile);
    setLogoFile(null);
    setIsEditingProfile(true);
  };

  const cancelEditProfile = () => {
    if (profileSnapshot) {
      setProfile(profileSnapshot);
      setLogoPreview(profileSnapshot.logo || null);
    }
    setLogoFile(null);
    setIsEditingProfile(false);
  };

  const openBranchModal = (b?: StoreBranch) => {
    if (b) {
      setEditingBranch(b);
      setBranchForm({
        name: b.name,
        branch_code: b.branch_code,
        branch_type: b.branch_type,
        phone: b.phone || '',
        email: b.email || '',
        address: b.address || '',
        manager_name: b.manager_name || '',
        manager_phone: b.manager_phone || '',
        is_main_branch: b.is_main_branch,
        status: b.status,
      });
    } else {
      setEditingBranch(null);
      setBranchForm({
        name: '',
        branch_code: '',
        branch_type: 'store',
        phone: '',
        email: '',
        address: '',
        manager_name: '',
        manager_phone: '',
        is_main_branch: false,
        status: 'active',
      });
    }
    setBranchModalOpen(true);
  };

  const handleSaveBranch = async (e: React.FormEvent) => {
    e.preventDefault();
    setIsSaving(true);
    try {
      if (editingBranch) {
        await storeSettingsService.updateBranch(editingBranch.id, branchForm);
        showToast('Data cabang berhasil diperbarui.');
      } else {
        await storeSettingsService.createBranch(branchForm);
        showToast('Cabang baru berhasil ditambahkan.');
      }
      setBranchModalOpen(false);
      await loadAll();
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Gagal menyimpan data cabang.');
    } finally {
      setIsSaving(false);
    }
  };

  const openEmpModal = (emp?: StoreEmployee) => {
    if (emp) {
      setEditingEmp(emp);
      setEmpForm({
        name: emp.name,
        email: emp.email,
        phone: emp.phone || '',
        role: emp.role,
        status: emp.status,
        branch_id: emp.branch_id ?? '',
        password: '',
      });
    } else {
      setEditingEmp(null);
      setEmpForm({
        name: '',
        email: '',
        phone: '',
        role: 'cashier',
        status: 'active',
        branch_id: branches[0]?.id ?? '',
        password: '',
      });
    }
    setEmpModalOpen(true);
  };

  const handleSaveEmployee = async (e: React.FormEvent) => {
    e.preventDefault();
    setIsSaving(true);
    try {
      const branchId = empForm.branch_id ? Number(empForm.branch_id) : null;
      if (editingEmp) {
        await storeSettingsService.updateEmployee(editingEmp.id, {
          name: empForm.name,
          phone: empForm.phone || undefined,
          role: empForm.role,
          status: empForm.status,
          branch_id: branchId,
          ...(empForm.password ? { password: empForm.password } : {}),
        });
        showToast('Data karyawan berhasil diperbarui.');
      } else {
        await storeSettingsService.createEmployee({
          name: empForm.name,
          email: empForm.email,
          phone: empForm.phone || undefined,
          role: empForm.role,
          password: empForm.password,
          branch_id: branchId,
        });
        showToast('Akun karyawan baru berhasil dibuat.');
      }
      setEmpModalOpen(false);
      await loadAll();
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Gagal menyimpan akun karyawan.');
    } finally {
      setIsSaving(false);
    }
  };

  const handleResetEmployeePassword = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!resetPwdEmp) return;
    if (resetPwdForm.password.length < 6) {
      alert('Kata sandi baru minimal 6 karakter.');
      return;
    }
    if (resetPwdForm.password !== resetPwdForm.password_confirmation) {
      alert('Konfirmasi kata sandi baru tidak cocok.');
      return;
    }

    setIsSaving(true);
    try {
      await storeSettingsService.resetEmployeePassword(resetPwdEmp.id, resetPwdForm);
      showToast(`Kata sandi "${resetPwdEmp.name}" berhasil direset & sesi lamanya dicabut.`);
      setResetPwdEmp(null);
      setResetPwdForm({ password: '', password_confirmation: '' });
    } catch (err: any) {
      alert(err?.response?.data?.detail || err?.response?.data?.message || 'Gagal mereset kata sandi karyawan.');
    } finally {
      setIsSaving(false);
    }
  };

  const handleSaveShift = async (e: React.FormEvent) => {
    e.preventDefault();
    setIsSaving(true);
    try {
      const saved = await storeSettingsService.updateShiftSettings(shiftSettings);
      setShiftSettings(saved);
      await storeSettingsService.getAll();
      showToast('Pengaturan shift kasir berhasil disimpan.');
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Gagal menyimpan pengaturan shift.');
    } finally {
      setIsSaving(false);
    }
  };

  const handleSaveTax = async (e: React.FormEvent) => {
    e.preventDefault();
    setIsSaving(true);
    try {
      const saved = await storeSettingsService.updateTaxSettings(taxSettings);
      setTaxSettings(saved);
      await storeSettingsService.getAll();
      showToast('Pengaturan pajak & pembulatan berhasil disimpan.');
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Gagal menyimpan pengaturan pajak.');
    } finally {
      setIsSaving(false);
    }
  };

  const handleSavePosSettings = async (e: React.FormEvent) => {
    e.preventDefault();
    setIsSaving(true);
    try {
      const saved = await storeSettingsService.updatePosSettings(posSettings);
      setPosSettings(saved);
      usePosStore.getState().syncStorePosSettings(saved);
      await storeSettingsService.getAll();
      showToast('Pengaturan operasional kasir berhasil disimpan untuk seluruh outlet.');
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Gagal menyimpan pengaturan operasional kasir.');
    } finally {
      setIsSaving(false);
    }
  };

  const profileDetails: Array<{
    label: string;
    value?: string | null;
    mono?: boolean;
    full?: boolean;
  }> = profile
    ? [
        { label: 'Nama Legal / Badan Usaha', value: profile.legal_name },
        { label: 'NPWP Toko', value: profile.tax_number, mono: true },
        { label: 'No. Telepon / WhatsApp Toko', value: profile.phone, mono: true },
        { label: 'Email Resmi Toko', value: profile.email },
        { label: 'Alamat Lengkap Toko Pusat', value: profile.address, full: true },
        { label: 'Catatan Footer Struk Belanja', value: profile.receipt_footer, full: true },
      ]
    : [];

  const tabs: Array<{ id: SettingsTab; label: string; icon: any }> = [
    { id: 'profile', label: 'Identitas Toko', icon: Store },
    { id: 'branches', label: 'Cabang & Outlet', icon: Building2 },
    { id: 'employees', label: 'Karyawan & Kasir', icon: Users },
    { id: 'pos', label: 'Operasional Kasir', icon: ShoppingBag },
    { id: 'shift', label: 'Pengaturan Shift', icon: Clock },
    { id: 'tax', label: 'Pajak & Pembulatan', icon: Percent },
    { id: 'subscription', label: 'Langganan & Kuota', icon: CreditCard },
  ];

  return (
    <div className="flex-1 flex flex-col h-full bg-[#F8FAFC] p-4 sm:p-6 lg:p-8 overflow-y-auto">
      <div className="max-w-6xl mx-auto w-full space-y-6">
        <div className="pb-4 border-b border-slate-200">
          <h1 className="text-xl sm:text-2xl font-black text-slate-900 tracking-tight flex items-center gap-2">
            <Store className="w-6 h-6 text-[#0D9488]" />
            <span>Pengaturan Toko &amp; Operasional</span>
          </h1>
          <p className="text-xs sm:text-sm text-slate-500 mt-1">
            Pusat pengaturan identitas toko, logo, cabang, akun kasir/karyawan, aturan shift, dan pajak.
          </p>
        </div>

        {toast && (
          <div className="fixed top-5 right-5 z-50 px-4 py-3 bg-teal-50 border border-teal-300 rounded-2xl shadow-lg text-xs font-bold text-teal-900 flex items-center gap-2 animate-fade-in">
            <CheckCircle2 className="w-4 h-4 text-[#0D9488]" />
            <span>{toast}</span>
          </div>
        )}

        {/* 5-Tab Switcher */}
        <div className="flex flex-wrap gap-1.5 bg-white p-1.5 rounded-2xl border border-slate-200 shadow-2xs">
          {tabs.map((t) => {
            const Icon = t.icon;
            const active = activeTab === t.id;
            return (
              <button
                key={t.id}
                type="button"
                onClick={() => setActiveTab(t.id)}
                className={`px-3.5 py-2 rounded-xl text-xs font-bold flex items-center gap-2 transition-all cursor-pointer ${
                  active ? 'bg-[#0D9488] text-white shadow-xs' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-50'
                }`}
              >
                <Icon className="w-4 h-4" />
                <span>{t.label}</span>
              </button>
            );
          })}
        </div>

        {isLoading ? (
          <div className="py-16 text-center text-slate-400">
            <Loader2 className="w-8 h-8 animate-spin mx-auto mb-2 text-[#0D9488]" />
            <p className="text-xs font-medium">Memuat pengaturan toko...</p>
          </div>
        ) : (
          <>
            {/* TAB 1: IDENTITAS TOKO (RINGKASAN) */}
            {activeTab === 'profile' && profile && !isEditingProfile && (
              <div className="bg-white rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
                <div className="flex flex-col sm:flex-row sm:items-center gap-5 p-6 border-b border-slate-100">
                  <div className="w-20 h-20 rounded-2xl border border-slate-200 bg-slate-50 flex items-center justify-center overflow-hidden shrink-0">
                    {logoPreview ? (
                      <img src={logoPreview} alt="Logo Toko" className="w-full h-full object-cover" />
                    ) : (
                      <Store className="w-8 h-8 text-slate-300" />
                    )}
                  </div>
                  <div className="flex-1 min-w-0 space-y-1.5">
                    <span className="inline-block px-2 py-0.5 rounded-full bg-teal-50 border border-teal-200 text-[10px] font-bold text-[#0F766E] uppercase tracking-wide">
                      Identitas Toko
                    </span>
                    <h2 className="text-base font-black text-slate-900 truncate">{profile.name}</h2>
                    <p className="text-xs text-slate-500 truncate">
                      {profile.slogan || 'Slogan struk belum diatur'}
                    </p>
                  </div>
                  <button
                    type="button"
                    onClick={startEditProfile}
                    className="shrink-0 inline-flex items-center justify-center gap-1.5 min-h-[48px] px-4 py-2.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-extrabold cursor-pointer"
                  >
                    <Pencil className="w-4 h-4" />
                    <span>Edit Identitas</span>
                  </button>
                </div>

                <div className="p-6 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-4">
                  {profileDetails.map((item) => (
                    <div key={item.label} className={item.full ? 'sm:col-span-2' : ''}>
                      <p className="text-[10px] font-bold uppercase tracking-wide text-slate-500 mb-0.5">
                        {item.label}
                      </p>
                      <p
                        className={`text-xs font-semibold text-slate-800 whitespace-pre-line ${
                          item.mono ? 'tabular-nums' : ''
                        }`}
                      >
                        {item.value || <span className="text-slate-400 font-medium">Belum diisi</span>}
                      </p>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {/* TAB 1: FORM EDIT IDENTITAS TOKO */}
            {activeTab === 'profile' && profile && isEditingProfile && (
              <form onSubmit={handleSaveProfile} className="bg-white p-6 rounded-3xl border border-slate-200 shadow-xs space-y-5">
                <div className="flex flex-col sm:flex-row sm:items-center gap-5 pb-5 border-b border-slate-100">
                  <div className="w-20 h-20 rounded-2xl border border-slate-200 bg-slate-50 flex items-center justify-center overflow-hidden shrink-0">
                    {logoPreview ? (
                      <img src={logoPreview} alt="Logo Toko" className="w-full h-full object-cover" />
                    ) : (
                      <Store className="w-8 h-8 text-slate-300" />
                    )}
                  </div>
                  <div className="space-y-1.5">
                    <h2 className="text-sm font-black text-slate-900">Logo &amp; Identitas Brand</h2>
                    <p className="text-xs text-slate-500">Logo akan tampil di Header, Faktur A4, dan halaman pendaftaran reseller.</p>
                    <label className="inline-flex items-center gap-1.5 px-3 py-1.5 bg-teal-50 hover:bg-teal-100 text-[#0F766E] border border-teal-200 rounded-xl text-xs font-bold cursor-pointer">
                      <Upload className="w-3.5 h-3.5" />
                      <span>Unggah Logo Baru</span>
                      <input
                        type="file"
                        accept="image/*"
                        className="hidden"
                        onChange={(e) => {
                          const f = e.target.files?.[0] || null;
                          setLogoFile(f);
                          if (f) setLogoPreview(URL.createObjectURL(f));
                        }}
                      />
                    </label>
                  </div>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                  <div>
                    <label className="block text-xs font-bold text-slate-700 mb-1">Nama Toko *</label>
                    <input
                      type="text"
                      required
                      value={profile.name}
                      onChange={(e) => setProfile({ ...profile, name: e.target.value })}
                      className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-[#0D9488] outline-none"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-bold text-slate-700 mb-1">Slogan / Tagline Struk</label>
                    <input
                      type="text"
                      value={profile.slogan || ''}
                      onChange={(e) => setProfile({ ...profile, slogan: e.target.value })}
                      placeholder="Contoh: Belanja Hemat & Terpercaya"
                      className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] outline-none"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-bold text-slate-700 mb-1">Nama Legal / Badan Usaha</label>
                    <input
                      type="text"
                      value={profile.legal_name || ''}
                      onChange={(e) => setProfile({ ...profile, legal_name: e.target.value })}
                      placeholder="Contoh: PT Salam Retail Nusantara"
                      className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] outline-none"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-bold text-slate-700 mb-1">NPWP Toko</label>
                    <input
                      type="text"
                      value={profile.tax_number || ''}
                      onChange={(e) => setProfile({ ...profile, tax_number: e.target.value })}
                      className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs tabular-nums focus:ring-2 focus:ring-[#0D9488] outline-none"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-bold text-slate-700 mb-1">No. Telepon / WhatsApp Toko *</label>
                    <input
                      type="tel"
                      required
                      value={profile.phone}
                      onChange={(e) => setProfile({ ...profile, phone: e.target.value })}
                      className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs tabular-nums focus:ring-2 focus:ring-[#0D9488] outline-none"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-bold text-slate-700 mb-1">Email Resmi Toko *</label>
                    <input
                      type="email"
                      required
                      value={profile.email}
                      onChange={(e) => setProfile({ ...profile, email: e.target.value })}
                      className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] outline-none"
                    />
                  </div>
                </div>

                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">Alamat Lengkap Toko Pusat</label>
                  <textarea
                    rows={2}
                    value={profile.address || ''}
                    onChange={(e) => setProfile({ ...profile, address: e.target.value })}
                    className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] outline-none resize-none"
                  />
                </div>

                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">Catatan Footer Struk Belanja</label>
                  <textarea
                    rows={2}
                    value={profile.receipt_footer || ''}
                    onChange={(e) => setProfile({ ...profile, receipt_footer: e.target.value })}
                    className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] outline-none resize-none"
                  />
                </div>

                <div className="flex justify-end gap-2 pt-2">
                  <button
                    type="button"
                    onClick={cancelEditProfile}
                    disabled={isSaving}
                    className="min-h-[48px] px-5 py-2.5 border border-slate-200 hover:bg-slate-50 text-slate-600 rounded-xl text-xs font-bold cursor-pointer disabled:opacity-60"
                  >
                    Batal
                  </button>
                  <button
                    type="submit"
                    disabled={isSaving}
                    className="min-h-[48px] px-5 py-2.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-extrabold cursor-pointer disabled:opacity-60"
                  >
                    {isSaving ? 'Menyimpan...' : 'Simpan Profil Toko'}
                  </button>
                </div>
              </form>
            )}

            {/* TAB 2: CABANG & OUTLET */}
            {activeTab === 'branches' && (
              <div className="space-y-4">
                <div className="flex items-center justify-between bg-white p-4 rounded-3xl border border-slate-200 shadow-xs">
                  <div>
                    <h2 className="text-sm font-black text-slate-900">Daftar Cabang / Outlet</h2>
                    <p className="text-xs text-slate-500">Cabang aktif akan langsung muncul pada pemilih cabang di header kasir.</p>
                  </div>
                  <button
                    type="button"
                    onClick={() => openBranchModal()}
                    className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold flex items-center gap-1.5 cursor-pointer"
                  >
                    <Plus className="w-4 h-4" />
                    <span>Tambah Cabang</span>
                  </button>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                  {branches.map((b) => (
                    <div key={b.id} className="bg-white p-5 rounded-3xl border border-slate-200 shadow-xs space-y-2">
                      <div className="flex items-start justify-between gap-2">
                        <div>
                          <div className="flex items-center gap-2">
                            <span className="font-mono text-[10px] font-bold px-2 py-0.5 rounded bg-slate-100 text-slate-700">
                              {b.branch_code}
                            </span>
                            {b.is_main_branch && (
                              <span className="text-[10px] font-bold px-2 py-0.5 rounded-full bg-teal-50 text-[#0F766E] border border-teal-200">
                                Cabang Utama
                              </span>
                            )}
                          </div>
                          <h3 className="text-sm font-black text-slate-900 mt-1">{b.name}</h3>
                        </div>
                        <button
                          type="button"
                          onClick={() => openBranchModal(b)}
                          className="p-2 rounded-xl bg-slate-50 hover:bg-teal-50 text-slate-600 hover:text-[#0F766E] cursor-pointer"
                        >
                          <Pencil className="w-4 h-4" />
                        </button>
                      </div>
                      <p className="text-xs text-slate-600">{b.address || 'Alamat belum diisi'}</p>
                      <div className="text-[11px] text-slate-500 pt-2 border-t border-slate-100 flex flex-wrap justify-between gap-2">
                        <span>PJ: <strong className="text-slate-800">{b.manager_name || '-'}</strong></span>
                        <span className="tabular-nums">Kontak: <strong className="text-slate-800">{b.phone || '-'}</strong></span>
                      </div>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {/* TAB 3: KARYAWAN & AKUN KASIR */}
            {activeTab === 'employees' && (
              <div className="space-y-4">
                <div className="flex items-center justify-between bg-white p-4 rounded-3xl border border-slate-200 shadow-xs">
                  <div>
                    <h2 className="text-sm font-black text-slate-900">Data Karyawan &amp; Akun Kasir</h2>
                    <p className="text-xs text-slate-500">Atur akun login, hak akses (role), penempatan cabang, dan status aktif staf.</p>
                  </div>
                  <button
                    type="button"
                    onClick={() => openEmpModal()}
                    className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold flex items-center gap-1.5 cursor-pointer"
                  >
                    <Plus className="w-4 h-4" />
                    <span>Tambah Karyawan</span>
                  </button>
                </div>

                <div className="bg-white rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
                  <div className="overflow-x-auto">
                    <table className="w-full text-left text-xs">
                      <thead className="bg-slate-50 border-b border-slate-200 text-slate-600 font-extrabold uppercase">
                        <tr>
                          <th className="py-3 px-4">Nama &amp; Email</th>
                          <th className="py-3 px-4">No. HP</th>
                          <th className="py-3 px-4">Role</th>
                          <th className="py-3 px-4">Cabang</th>
                          <th className="py-3 px-4 text-center">Status</th>
                          <th className="py-3 px-4 text-center">Aksi</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-slate-100">
                        {employees.map((emp) => {
                          const br = branches.find((b) => b.id === emp.branch_id);
                          return (
                            <tr key={emp.id} className="hover:bg-slate-50/60">
                              <td className="py-3 px-4">
                                <div className="font-bold text-slate-900">{emp.name}</div>
                                <div className="text-[11px] text-slate-500">{emp.email}</div>
                              </td>
                              <td className="py-3 px-4 tabular-nums text-slate-600">{emp.phone || '-'}</td>
                              <td className="py-3 px-4">
                                <span className="px-2 py-0.5 rounded-md bg-teal-50 text-[#0F766E] font-bold uppercase text-[10px]">
                                  {emp.role}
                                </span>
                              </td>
                              <td className="py-3 px-4 text-slate-600">{br?.name || 'Semua / Utama'}</td>
                              <td className="py-3 px-4 text-center">
                                <span
                                  className={`px-2 py-0.5 rounded-full text-[10px] font-bold ${
                                    emp.status === 'active'
                                      ? 'bg-emerald-50 text-emerald-800'
                                      : 'bg-slate-100 text-slate-500'
                                  }`}
                                >
                                  {emp.status === 'active' ? 'Aktif' : 'Nonaktif'}
                                </span>
                              </td>
                              <td className="py-3 px-4 text-center">
                                <div className="inline-flex items-center gap-1.5">
                                  <button
                                    type="button"
                                    onClick={() => openEmpModal(emp)}
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-teal-50 text-slate-700 hover:text-[#0F766E] font-bold text-[11px] cursor-pointer"
                                  >
                                    <Pencil className="w-3 h-3" />
                                    <span>Edit</span>
                                  </button>
                                  <button
                                    type="button"
                                    onClick={() => {
                                      setResetPwdEmp(emp);
                                      setResetPwdForm({ password: '', password_confirmation: '' });
                                    }}
                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 font-bold text-[11px] cursor-pointer"
                                    title="Reset kata sandi karyawan & cabut sesi login lama"
                                  >
                                    <KeyRound className="w-3 h-3" />
                                    <span>Reset Password</span>
                                  </button>
                                </div>
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            )}

            {/* TAB 4: PENGATURAN SHIFT */}
            {activeTab === 'shift' && (
              <form onSubmit={handleSaveShift} className="bg-white p-6 rounded-3xl border border-slate-200 shadow-xs space-y-5">
                <div>
                  <h2 className="text-sm font-black text-slate-900 flex items-center gap-2">
                    <ShieldCheck className="w-4 h-4 text-[#0D9488]" />
                    <span>Aturan Kontrol Shift Kasir</span>
                  </h2>
                  <p className="text-xs text-slate-500 mt-1">
                    Mengatur kewajiban buka shift, modal kas awal, toleransi selisih kas, dan jadwal shift toko.
                  </p>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                  <div className="p-3 bg-slate-50 rounded-2xl border border-slate-200/80">
                    <label className="block text-xs font-bold text-slate-800 mb-1">
                      Modal Kas Awal Default (Rp)
                    </label>
                    <FormattedNumberInput
                      min={0}
                      value={shiftSettings.default_opening_cash}
                      onChange={(val) =>
                        setShiftSettings({ ...shiftSettings, default_opening_cash: val })
                      }
                      className="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-black outline-none focus:ring-2 focus:ring-[#0D9488]"
                    />
                  </div>
                  <div className="p-3 bg-slate-50 rounded-2xl border border-slate-200/80">
                    <label className="block text-xs font-bold text-slate-800 mb-1">
                      Toleransi Selisih Kas Tutup Shift (Rp)
                    </label>
                    <FormattedNumberInput
                      min={0}
                      value={shiftSettings.variance_tolerance}
                      onChange={(val) =>
                        setShiftSettings({ ...shiftSettings, variance_tolerance: val })
                      }
                      className="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-black outline-none focus:ring-2 focus:ring-[#0D9488]"
                    />
                  </div>
                </div>

                <div className="space-y-2.5">
                  <label className="flex items-center justify-between p-3 bg-slate-50 rounded-2xl border border-slate-200/80 cursor-pointer">
                    <div>
                      <span className="text-xs font-bold text-slate-800 block">Wajib Buka Shift sebelum transaksi kasir</span>
                      <span className="text-[11px] text-slate-500">Kasir tidak dapat memproses pembayaran bila shift belum dibuka.</span>
                    </div>
                    <input
                      type="checkbox"
                      checked={shiftSettings.require_open_shift}
                      onChange={(e) => setShiftSettings({ ...shiftSettings, require_open_shift: e.target.checked })}
                      className="w-4 h-4 rounded text-[#0D9488]"
                    />
                  </label>
                  <label className="flex items-center justify-between p-3 bg-slate-50 rounded-2xl border border-slate-200/80 cursor-pointer">
                    <div>
                      <span className="text-xs font-bold text-slate-800 block">Mode Blind Close (Sembunyikan Ekspektasi Kas Sistem)</span>
                      <span className="text-[11px] text-slate-500">Kasir menghitung uang fisik terlebih dahulu tanpa melihat target kas sistem.</span>
                    </div>
                    <input
                      type="checkbox"
                      checked={shiftSettings.blind_close}
                      onChange={(e) => setShiftSettings({ ...shiftSettings, blind_close: e.target.checked })}
                      className="w-4 h-4 rounded text-[#0D9488]"
                    />
                  </label>
                  <label className="flex items-center justify-between p-3 bg-slate-50 rounded-2xl border border-slate-200/80 cursor-pointer">
                    <div>
                      <span className="text-xs font-bold text-slate-800 block">Wajib isi catatan alasan jika ada selisih kas</span>
                      <span className="text-[11px] text-slate-500">Memudahkan audit pemilik toko saat rekonsiliasi tutup kasir.</span>
                    </div>
                    <input
                      type="checkbox"
                      checked={shiftSettings.require_variance_note}
                      onChange={(e) => setShiftSettings({ ...shiftSettings, require_variance_note: e.target.checked })}
                      className="w-4 h-4 rounded text-[#0D9488]"
                    />
                  </label>
                </div>

                {/* Jadwal Shift */}
                <div className="space-y-2">
                  <div className="flex items-center justify-between">
                    <span className="text-xs font-black text-slate-800">Jadwal / Nama Sesi Shift</span>
                    <button
                      type="button"
                      onClick={() =>
                        setShiftSettings({
                          ...shiftSettings,
                          shifts: [...shiftSettings.shifts, { name: 'Shift Baru', start_time: '08:00', end_time: '16:00' }],
                        })
                      }
                      className="text-xs font-bold text-[#0D9488] hover:underline flex items-center gap-1 cursor-pointer"
                    >
                      <Plus className="w-3.5 h-3.5" />
                      <span>Tambah Sesi</span>
                    </button>
                  </div>
                  {shiftSettings.shifts.map((s, idx) => (
                    <div key={idx} className="grid grid-cols-12 gap-2 items-center bg-slate-50 p-2.5 rounded-xl border border-slate-200">
                      <input
                        type="text"
                        value={s.name}
                        onChange={(e) => {
                          const next = [...shiftSettings.shifts];
                          next[idx] = { ...s, name: e.target.value };
                          setShiftSettings({ ...shiftSettings, shifts: next });
                        }}
                        className="col-span-5 px-2.5 py-1.5 bg-white border border-slate-300 rounded-lg text-xs font-bold"
                      />
                      <input
                        type="time"
                        value={s.start_time}
                        onChange={(e) => {
                          const next = [...shiftSettings.shifts];
                          next[idx] = { ...s, start_time: e.target.value };
                          setShiftSettings({ ...shiftSettings, shifts: next });
                        }}
                        className="col-span-3 px-2 py-1.5 bg-white border border-slate-300 rounded-lg text-xs tabular-nums"
                      />
                      <input
                        type="time"
                        value={s.end_time}
                        onChange={(e) => {
                          const next = [...shiftSettings.shifts];
                          next[idx] = { ...s, end_time: e.target.value };
                          setShiftSettings({ ...shiftSettings, shifts: next });
                        }}
                        className="col-span-3 px-2 py-1.5 bg-white border border-slate-300 rounded-lg text-xs tabular-nums"
                      />
                      <button
                        type="button"
                        disabled={shiftSettings.shifts.length <= 1}
                        onClick={() => {
                          const next = shiftSettings.shifts.filter((_, i) => i !== idx);
                          setShiftSettings({ ...shiftSettings, shifts: next });
                        }}
                        className="col-span-1 p-1.5 text-rose-500 hover:bg-rose-50 rounded-lg disabled:opacity-30 cursor-pointer"
                      >
                        <Trash2 className="w-4 h-4" />
                      </button>
                    </div>
                  ))}
                </div>

                <div className="flex justify-end">
                  <button
                    type="submit"
                    disabled={isSaving}
                    className="px-5 py-2.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-extrabold cursor-pointer disabled:opacity-60"
                  >
                    {isSaving ? 'Menyimpan...' : 'Simpan Pengaturan Shift'}
                  </button>
                </div>
              </form>
            )}

            {/* TAB 4: OPERASIONAL KASIR (POS) */}
            {activeTab === 'pos' && (
              <form onSubmit={handleSavePosSettings} className="bg-white p-6 rounded-3xl border border-slate-200 shadow-xs space-y-6">
                <div className="pb-3 border-b border-slate-100">
                  <h2 className="text-sm font-black text-slate-900 flex items-center gap-2">
                    <ShoppingBag className="w-4 h-4 text-[#0D9488]" />
                    <span>Aturan Operasional Layar Kasir (Berlaku Seluruh Outlet)</span>
                  </h2>
                  <p className="text-xs text-slate-500 mt-1">
                    Kebijakan transaksi resmi toko yang otomatis diterapkan ke semua kasir dan perangkat.
                  </p>
                </div>

                {/* Jenis Usaha & Fitur Meja */}
                <div className="space-y-2.5">
                  <label className="text-xs font-bold text-slate-800 flex items-center gap-1.5">
                    <UtensilsCrossed className="w-4 h-4 text-[#0D9488]" />
                    <span>Mode Bisnis &amp; Fitur Meja (Dine-In / Takeaway)</span>
                  </label>
                  <p className="text-[11px] text-slate-500">
                    Aktifkan tombol pilih meja di keranjang kasir khusus untuk usaha kuliner, restoran, atau kafe.
                  </p>
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <button
                      type="button"
                      onClick={() => setPosSettings({ ...posSettings, enable_fnb_mode: false })}
                      className={`min-h-[48px] py-2.5 px-4 text-xs font-bold rounded-xl border flex items-center justify-center gap-2 transition-all cursor-pointer ${
                        !posSettings.enable_fnb_mode
                          ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                          : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                      }`}
                    >
                      <Store className="w-4 h-4 text-[#0D9488] shrink-0" />
                      <span>Retail / Toko Umum</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => setPosSettings({ ...posSettings, enable_fnb_mode: true })}
                      className={`min-h-[48px] py-2.5 px-4 text-xs font-bold rounded-xl border flex items-center justify-center gap-2 transition-all cursor-pointer ${
                        posSettings.enable_fnb_mode
                          ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                          : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                      }`}
                    >
                      <UtensilsCrossed className="w-4 h-4 text-[#0D9488] shrink-0" />
                      <span>Resto &amp; Kafe (Meja)</span>
                    </button>
                  </div>
                </div>

                {/* Fitur Multi-Satuan */}
                <div className="pt-4 border-t border-slate-100 space-y-2.5">
                  <label className="text-xs font-bold text-slate-800 flex items-center gap-1.5">
                    <Layers className="w-4 h-4 text-[#0D9488]" />
                    <span>Fitur Multi-Satuan di Keranjang</span>
                  </label>
                  <p className="text-[11px] text-slate-500">
                    Aktifkan pilihan satuan bertingkat (Pcs, Dus, Karton) pada keranjang untuk toko grosir/semi-grosir.
                  </p>
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <button
                      type="button"
                      onClick={() => setPosSettings({ ...posSettings, enable_multi_unit: false })}
                      className={`min-h-[48px] py-2.5 px-4 text-xs font-bold rounded-xl border flex items-center justify-center gap-2 transition-all cursor-pointer ${
                        !posSettings.enable_multi_unit
                          ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                          : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                      }`}
                    >
                      <Package className="w-4 h-4 text-slate-500 shrink-0" />
                      <span>Satuan Tunggal (Default)</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => setPosSettings({ ...posSettings, enable_multi_unit: true })}
                      className={`min-h-[48px] py-2.5 px-4 text-xs font-bold rounded-xl border flex items-center justify-center gap-2 transition-all cursor-pointer ${
                        posSettings.enable_multi_unit
                          ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                          : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                      }`}
                    >
                      <Layers className="w-4 h-4 text-[#0D9488] shrink-0" />
                      <span>Aktifkan Multi-Satuan</span>
                    </button>
                  </div>
                </div>

                {/* Fitur Penerima Barang */}
                <div className="pt-4 border-t border-slate-100 space-y-2.5">
                  <label className="text-xs font-bold text-slate-800 flex items-center gap-1.5">
                    <UserCheck className="w-4 h-4 text-[#0D9488]" />
                    <span>Fitur Penerima Barang (Jastip / Reseller / Ekspedisi)</span>
                  </label>
                  <p className="text-[11px] text-slate-500">
                    Atur apakah kolom Penerima Barang di layar kasir disembunyikan, opsional, atau wajib diisi sebelum bayar.
                  </p>
                  <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <button
                      type="button"
                      onClick={() => setPosSettings({ ...posSettings, recipient_mode: 'off' })}
                      className={`min-h-[48px] py-2.5 px-4 text-xs font-bold rounded-xl border flex items-center justify-center gap-1.5 transition-all cursor-pointer ${
                        posSettings.recipient_mode === 'off'
                          ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                          : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                      }`}
                    >
                      <Ban className="w-3.5 h-3.5 text-slate-500 shrink-0" />
                      <span>Nonaktif (OFF)</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => setPosSettings({ ...posSettings, recipient_mode: 'optional' })}
                      className={`min-h-[48px] py-2.5 px-4 text-xs font-bold rounded-xl border flex items-center justify-center gap-1.5 transition-all cursor-pointer ${
                        posSettings.recipient_mode === 'optional'
                          ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                          : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                      }`}
                    >
                      <UserCheck className="w-3.5 h-3.5 text-[#0D9488] shrink-0" />
                      <span>ON — Opsional</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => setPosSettings({ ...posSettings, recipient_mode: 'required' })}
                      className={`min-h-[48px] py-2.5 px-4 text-xs font-bold rounded-xl border flex items-center justify-center gap-1.5 transition-all cursor-pointer ${
                        posSettings.recipient_mode === 'required'
                          ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                          : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                      }`}
                    >
                      <UserCheck className="w-3.5 h-3.5 text-[#0D9488] shrink-0" />
                      <span>ON — Wajib</span>
                    </button>
                  </div>
                </div>

                <div className="pt-4 border-t border-slate-100 flex justify-end">
                  <button
                    type="submit"
                    disabled={isSaving}
                    className="min-h-[48px] px-5 py-2.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-extrabold cursor-pointer disabled:opacity-60"
                  >
                    {isSaving ? 'Menyimpan...' : 'Simpan Operasional Kasir'}
                  </button>
                </div>
              </form>
            )}

            {/* TAB 5: PAJAK & PEMBULATAN */}
            {activeTab === 'tax' && (
              <form onSubmit={handleSaveTax} className="bg-white p-6 rounded-3xl border border-slate-200 shadow-xs space-y-5">
                <h2 className="text-sm font-black text-slate-900">Pengaturan Pajak (PPN) &amp; Pembulatan Kasir</h2>

                <label className="flex items-center justify-between p-3 bg-slate-50 rounded-2xl border border-slate-200/80 cursor-pointer">
                  <div>
                    <span className="text-xs font-bold text-slate-800 block">Aktifkan Pemungutan Pajak Penjualan</span>
                    <span className="text-[11px] text-slate-500">Jika nonaktif, seluruh transaksi kasir dihitung bebas pajak (0%).</span>
                  </div>
                  <input
                    type="checkbox"
                    checked={taxSettings.tax_enabled}
                    onChange={(e) => setTaxSettings({ ...taxSettings, tax_enabled: e.target.checked })}
                    className="w-4 h-4 rounded text-[#0D9488]"
                  />
                </label>

                <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                  <div>
                    <label className="block text-xs font-bold text-slate-700 mb-1">Nama Pajak</label>
                    <input
                      type="text"
                      value={taxSettings.tax_name}
                      onChange={(e) => setTaxSettings({ ...taxSettings, tax_name: e.target.value })}
                      className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-bold text-slate-700 mb-1">Tarif Pajak (%)</label>
                    <input
                      type="number"
                      min={0}
                      max={100}
                      step={0.5}
                      value={taxSettings.tax_rate}
                      onChange={(e) => setTaxSettings({ ...taxSettings, tax_rate: Number(e.target.value) || 0 })}
                      className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-black tabular-nums"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-bold text-slate-700 mb-1">Pembulatan Total Nota</label>
                    <select
                      value={taxSettings.rounding_mode}
                      onChange={(e) => setTaxSettings({ ...taxSettings, rounding_mode: Number(e.target.value) as any })}
                      className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold bg-white"
                    >
                      <option value={0}>Tanpa Pembulatan</option>
                      <option value={100}>Kelipatan Rp 100</option>
                      <option value={500}>Kelipatan Rp 500</option>
                      <option value={1000}>Kelipatan Rp 1.000</option>
                    </select>
                  </div>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                  <div className="p-3 bg-slate-50 rounded-2xl border border-slate-200/80 space-y-2">
                    <label className="block text-xs font-bold text-slate-800">
                      Istilah / Label Pembulatan di Nota &amp; Laporan
                    </label>
                    <input
                      type="text"
                      value={taxSettings.rounding_label || 'Pembulatan Kasir'}
                      onChange={(e) => setTaxSettings({ ...taxSettings, rounding_label: e.target.value })}
                      placeholder="Contoh: Infaq / Donasi Pelanggan"
                      className="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-bold focus:ring-2 focus:ring-[#0D9488] outline-none"
                    />
                    <div className="flex flex-wrap gap-1.5">
                      {['Pembulatan Kasir', 'Infaq / Donasi', 'Sedekah'].map((preset) => (
                        <button
                          key={preset}
                          type="button"
                          onClick={() => setTaxSettings({ ...taxSettings, rounding_label: preset })}
                          className="px-2 py-0.5 rounded-lg bg-white border border-slate-200 hover:border-[#0D9488] text-[10px] font-bold text-slate-600 hover:text-[#0F766E] cursor-pointer"
                        >
                          {preset}
                        </button>
                      ))}
                    </div>
                  </div>

                  <div className="p-3 bg-slate-50 rounded-2xl border border-slate-200/80 space-y-2">
                    <label className="block text-xs font-bold text-slate-800">
                      Arah Pembulatan
                    </label>
                    <select
                      value={taxSettings.rounding_direction || 'nearest'}
                      onChange={(e) =>
                        setTaxSettings({ ...taxSettings, rounding_direction: e.target.value as 'nearest' | 'ceil' })
                      }
                      className="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-bold outline-none"
                    >
                      <option value="nearest">Terdekat (Bisa + atau -)</option>
                      <option value="ceil">Selalu Bulat Ke Atas (Cocok untuk Donasi / Infaq)</option>
                    </select>
                    <p className="text-[10px] text-slate-500 leading-snug">
                      Nilai pembulatan tercatat di tiap nota dan direkap di Keuangan SAK EMKM.
                    </p>
                  </div>
                </div>

                <label className="flex items-center justify-between p-3 bg-slate-50 rounded-2xl border border-slate-200/80 cursor-pointer">
                  <div>
                    <span className="text-xs font-bold text-slate-800 block">Harga Jual Produk Sudah Termasuk Pajak (Tax-Inclusive)</span>
                    <span className="text-[11px] text-slate-500">Jika dicentang, PPN dipisahkan dari harga produk tanpa menambah tagihan pembeli.</span>
                  </div>
                  <input
                    type="checkbox"
                    checked={taxSettings.tax_inclusive}
                    onChange={(e) => setTaxSettings({ ...taxSettings, tax_inclusive: e.target.checked })}
                    className="w-4 h-4 rounded text-[#0D9488]"
                  />
                </label>

                <div className="flex justify-end">
                  <button
                    type="submit"
                    disabled={isSaving}
                    className="px-5 py-2.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-extrabold cursor-pointer disabled:opacity-60"
                  >
                    {isSaving ? 'Menyimpan...' : 'Simpan Pengaturan Pajak'}
                  </button>
                </div>
              </form>
            )}

            {/* TAB 6: LANGGANAN & KUOTA */}
            {activeTab === 'subscription' && <TenantSubscriptionTab />}
          </>
        )}
      </div>

      {/* Modal Tambah/Edit Cabang */}
      {branchModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-3xl shadow-2xl w-full max-w-md p-6 border border-slate-100">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
              <h3 className="text-base font-black text-slate-900">
                {editingBranch ? 'Edit Data Cabang' : 'Tambah Cabang Baru'}
              </h3>
              <button type="button" onClick={() => setBranchModalOpen(false)} className="text-slate-400 hover:text-slate-600 cursor-pointer">
                <X className="w-5 h-5" />
              </button>
            </div>
            <form onSubmit={handleSaveBranch} className="space-y-3 text-xs">
              <input
                type="text"
                required
                value={branchForm.name}
                onChange={(e) => setBranchForm({ ...branchForm, name: e.target.value })}
                placeholder="Nama Cabang (mis: Cabang Bandung Timur)"
                className="w-full px-3 py-2 border border-slate-300 rounded-xl outline-none focus:ring-2 focus:ring-[#0D9488]"
              />
              <div className="grid grid-cols-2 gap-2">
                <input
                  type="text"
                  value={branchForm.manager_name}
                  onChange={(e) => setBranchForm({ ...branchForm, manager_name: e.target.value })}
                  placeholder="Penanggung Jawab Cabang"
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl outline-none"
                />
                <input
                  type="tel"
                  value={branchForm.phone}
                  onChange={(e) => setBranchForm({ ...branchForm, phone: e.target.value })}
                  placeholder="No. Kontak Cabang"
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl tabular-nums outline-none"
                />
              </div>
              <textarea
                rows={2}
                value={branchForm.address}
                onChange={(e) => setBranchForm({ ...branchForm, address: e.target.value })}
                placeholder="Alamat Lengkap Cabang..."
                className="w-full px-3 py-2 border border-slate-300 rounded-xl outline-none resize-none"
              />
              <label className="flex items-center gap-2 cursor-pointer">
                <input
                  type="checkbox"
                  checked={branchForm.is_main_branch}
                  onChange={(e) => setBranchForm({ ...branchForm, is_main_branch: e.target.checked })}
                  className="w-4 h-4 rounded text-[#0D9488]"
                />
                <span className="font-semibold text-slate-700">Jadikan sebagai Cabang Utama</span>
              </label>
              <div className="flex justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" onClick={() => setBranchModalOpen(false)} className="px-4 py-2 border border-slate-200 rounded-xl font-bold text-slate-600 cursor-pointer">
                  Batal
                </button>
                <button type="submit" disabled={isSaving} className="px-4 py-2 bg-[#0D9488] text-white rounded-xl font-bold cursor-pointer">
                  {isSaving ? 'Menyimpan...' : 'Simpan Cabang'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Modal Tambah/Edit Karyawan */}
      {empModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-3xl shadow-2xl w-full max-w-md p-6 border border-slate-100">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
              <h3 className="text-base font-black text-slate-900">
                {editingEmp ? 'Edit Akun Karyawan' : 'Tambah Akun Karyawan'}
              </h3>
              <button type="button" onClick={() => setEmpModalOpen(false)} className="text-slate-400 hover:text-slate-600 cursor-pointer">
                <X className="w-5 h-5" />
              </button>
            </div>
            <form onSubmit={handleSaveEmployee} className="space-y-3 text-xs">
              <input
                type="text"
                required
                value={empForm.name}
                onChange={(e) => setEmpForm({ ...empForm, name: e.target.value })}
                placeholder="Nama Lengkap Karyawan"
                className="w-full px-3 py-2 border border-slate-300 rounded-xl outline-none focus:ring-2 focus:ring-[#0D9488]"
              />
              {!editingEmp && (
                <input
                  type="email"
                  required
                  value={empForm.email}
                  onChange={(e) => setEmpForm({ ...empForm, email: e.target.value })}
                  placeholder="Email Login (mis: kasir2@toko.id)"
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl outline-none"
                />
              )}
              <div className="grid grid-cols-2 gap-2">
                <input
                  type="tel"
                  value={empForm.phone}
                  onChange={(e) => setEmpForm({ ...empForm, phone: e.target.value })}
                  placeholder="No. HP / WA"
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl tabular-nums outline-none"
                />
                <select
                  value={empForm.role}
                  onChange={(e) => setEmpForm({ ...empForm, role: e.target.value as any })}
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl bg-white font-bold"
                >
                  <option value="cashier">Kasir</option>
                  <option value="supervisor">Supervisor</option>
                  <option value="admin">Admin Toko</option>
                  <option value="owner">Owner</option>
                </select>
              </div>
              <div className="grid grid-cols-2 gap-2">
                <select
                  value={empForm.branch_id}
                  onChange={(e) => setEmpForm({ ...empForm, branch_id: e.target.value })}
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl bg-white font-semibold"
                >
                  <option value="">Cabang Utama</option>
                  {branches.map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.name}
                    </option>
                  ))}
                </select>
                {editingEmp && (
                  <select
                    value={empForm.status}
                    onChange={(e) => setEmpForm({ ...empForm, status: e.target.value as any })}
                    className="w-full px-3 py-2 border border-slate-300 rounded-xl bg-white font-bold"
                  >
                    <option value="active">Aktif</option>
                    <option value="inactive">Nonaktif</option>
                  </select>
                )}
              </div>
              <input
                type="password"
                required={!editingEmp}
                minLength={6}
                value={empForm.password}
                onChange={(e) => setEmpForm({ ...empForm, password: e.target.value })}
                placeholder={editingEmp ? 'Password baru (kosongkan jika tidak ubah)' : 'Password minimal 6 karakter'}
                className="w-full px-3 py-2 border border-slate-300 rounded-xl outline-none"
              />
              <div className="flex justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" onClick={() => setEmpModalOpen(false)} className="px-4 py-2 border border-slate-200 rounded-xl font-bold text-slate-600 cursor-pointer">
                  Batal
                </button>
                <button type="submit" disabled={isSaving} className="px-4 py-2 bg-[#0D9488] text-white rounded-xl font-bold cursor-pointer">
                  {isSaving ? 'Menyimpan...' : 'Simpan Karyawan'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Modal Reset Password Karyawan */}
      {resetPwdEmp && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4">
          <div className="bg-white rounded-2xl border border-slate-200 shadow-2xl w-full max-w-md overflow-hidden">
            <div className="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
              <div className="flex items-center gap-2">
                <KeyRound className="w-4 h-4 text-amber-600" />
                <h3 className="text-sm font-black text-slate-900">Reset Kata Sandi Karyawan</h3>
              </div>
              <button
                type="button"
                onClick={() => setResetPwdEmp(null)}
                className="text-slate-400 hover:text-slate-600 cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
            <form onSubmit={handleResetEmployeePassword} className="p-5 space-y-3 text-xs">
              <div className="p-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-900">
                <p className="font-bold">{resetPwdEmp.name}</p>
                <p className="text-[11px] text-amber-700 mt-0.5">
                  {resetPwdEmp.email} · Seluruh sesi login aktif karyawan ini akan dicabut otomatis setelah reset.
                </p>
              </div>
              <div>
                <label className="block text-[11px] font-bold text-slate-700 mb-1">Kata Sandi Baru</label>
                <input
                  type="password"
                  required
                  minLength={6}
                  autoFocus
                  value={resetPwdForm.password}
                  onChange={(e) => setResetPwdForm({ ...resetPwdForm, password: e.target.value })}
                  placeholder="Minimal 6 karakter"
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl outline-none focus:ring-2 focus:ring-[#0D9488]"
                />
              </div>
              <div>
                <label className="block text-[11px] font-bold text-slate-700 mb-1">Konfirmasi Kata Sandi Baru</label>
                <input
                  type="password"
                  required
                  minLength={6}
                  value={resetPwdForm.password_confirmation}
                  onChange={(e) => setResetPwdForm({ ...resetPwdForm, password_confirmation: e.target.value })}
                  placeholder="Ulangi kata sandi baru"
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl outline-none focus:ring-2 focus:ring-[#0D9488]"
                />
              </div>
              <div className="flex justify-end gap-2 pt-3 border-t border-slate-100">
                <button
                  type="button"
                  onClick={() => setResetPwdEmp(null)}
                  className="px-4 py-2 border border-slate-200 rounded-xl font-bold text-slate-600 cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={isSaving}
                  className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl font-bold cursor-pointer"
                >
                  {isSaving ? 'Mereset...' : 'Reset Kata Sandi'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
};
