import React, { useState } from 'react';
import { apiClient } from '../../services/api/apiClient';
import { catalogService } from '../../services/api/catalogService';
import { usePosStore } from '../../stores/usePosStore';
import { usePlatformStore } from '../../stores/usePlatformStore';
import {
  Store,
  User,
  Mail,
  Phone,
  Lock,
  MapPin,
  CheckCircle2,
  ArrowRight,
  ArrowLeft,
  Sparkles,
  Loader2,
  X,
  Zap,
  AlertCircle,
} from 'lucide-react';

interface NewTenantOnboardingModalProps {
  isOpen: boolean;
  onClose: () => void;
  onComplete: (tenantData: any) => void;
}

export const NewTenantOnboardingModal: React.FC<NewTenantOnboardingModalProps> = ({
  isOpen,
  onClose,
  onComplete,
}) => {
  const [step, setStep] = useState<1 | 2 | 3 | 4>(1);
  const [isSubmitting, setIsSubmitting] = useState(false);

  // Step 1: Owner
  const [ownerName, setOwnerName] = useState('');
  const [email, setEmail] = useState('');
  const [phone, setPhone] = useState('');
  const [password, setPassword] = useState('');

  // Step 2: Store Profile
  const [storeName, setStoreName] = useState('');
  const [businessType, setBusinessType] = useState('retail');
  const [city, setCity] = useState('Jakarta');

  // Step 3: Plan
  const [selectedPlan, setSelectedPlan] = useState<'trial' | 'starter' | 'pro'>('trial');
  const [errorMsg, setErrorMsg] = useState<string | null>(null);
  const [registeredResult, setRegisteredResult] = useState<any | null>(null);

  if (!isOpen) return null;

  const handleNextStep1 = (e: React.FormEvent) => {
    e.preventDefault();
    if (!ownerName.trim() || !email.trim() || password.length < 8) return;
    setErrorMsg(null);
    setStep(2);
  };

  const handleNextStep2 = (e: React.FormEvent) => {
    e.preventDefault();
    if (!storeName.trim()) return;
    setErrorMsg(null);
    setStep(3);
  };

  const handleFinishOnboarding = async () => {
    setIsSubmitting(true);
    setErrorMsg(null);
    setRegisteredResult(null);
    setStep(4);

    try {
      const deviceId = localStorage.getItem('salampos_device_id') || 'pos_web_onboarding';
      const response: any = await apiClient.post('/auth/register-tenant', {
        owner_name: ownerName.trim(),
        email: email.trim(),
        phone: phone.trim() || undefined,
        password,
        store_name: storeName.trim(),
        business_type: businessType,
        city: city.trim() || undefined,
        plan_code: selectedPlan,
        device_identifier: deviceId,
      });

      const { token, user, role, roles, tenant, branch } = response.data;
      const resolvedRole = role || user?.role || 'owner';
      const userPayload = {
        ...user,
        role: resolvedRole,
        roles: Array.isArray(roles) ? roles : [resolvedRole],
        store: tenant?.name || storeName.trim(),
        tenant,
        branch,
      };

      localStorage.setItem('salampos_token', token);
      localStorage.setItem('salampos_user', JSON.stringify(userPayload));
      localStorage.removeItem('salampos_cached_customers');
      localStorage.removeItem('salampos_store_settings');
      localStorage.removeItem('salampos_crm_settings');
      await catalogService.clearCache();
      usePosStore.getState().clearCart();
      usePosStore.getState().setCachedCustomers([]);

      if (businessType === 'fnb') {
        usePosStore.getState().setEnableFnbMode(true);
      } else {
        usePosStore.getState().setEnableFnbMode(false);
      }
      if (branch?.id) {
        usePosStore.getState().setActiveBranch(branch.id, branch.name);
      }
      usePlatformStore.getState().setAppContext('tenant');

      setRegisteredResult({
        userPayload,
        tenant,
        branch,
      });
    } catch (err: any) {
      setErrorMsg(err?.message || 'Gagal mendaftarkan toko. Periksa kembali data Anda.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleLaunchStore = () => {
    if (!registeredResult?.userPayload) return;
    onComplete(registeredResult.userPayload);
    onClose();
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/75 backdrop-blur-xs p-4 animate-fade-in overflow-y-auto">
      <div className="bg-white rounded-3xl shadow-2xl w-full max-w-xl overflow-hidden border border-slate-100 flex flex-col my-8">
        {/* Modal Header */}
        <div className="bg-[#115E59] text-white p-6 relative">
          <button
            onClick={onClose}
            className="absolute top-4 right-4 p-1.5 rounded-full hover:bg-white/20 text-white/80 hover:text-white transition-colors"
          >
            <X className="w-5 h-5" />
          </button>

          <div className="flex items-center space-x-3 mb-2">
            <div className="w-10 h-10 rounded-xl bg-teal-400 text-[#115E59] flex items-center justify-center font-black text-xl shadow-md">
              S
            </div>
            <div>
              <h2 className="text-lg font-black tracking-tight">SalamPOS Cloud Onboarding</h2>
              <p className="text-xs text-teal-100">
                Pendaftaran Organisasi Baru & Setup Toko Otomatis
              </p>
            </div>
          </div>

          {/* Stepper Progress Indicator */}
          <div className="grid grid-cols-4 gap-2 mt-4 pt-4 border-t border-teal-700/60 text-center text-[10px] font-bold">
            <div className={step >= 1 ? 'text-teal-200' : 'text-teal-400/40'}>
              <div className={`h-1.5 rounded-full mb-1 ${step >= 1 ? 'bg-teal-300' : 'bg-teal-800'}`} />
              <span>1. Akun Pemilik</span>
            </div>
            <div className={step >= 2 ? 'text-teal-200' : 'text-teal-400/40'}>
              <div className={`h-1.5 rounded-full mb-1 ${step >= 2 ? 'bg-teal-300' : 'bg-teal-800'}`} />
              <span>2. Profil Usaha</span>
            </div>
            <div className={step >= 3 ? 'text-teal-200' : 'text-teal-400/40'}>
              <div className={`h-1.5 rounded-full mb-1 ${step >= 3 ? 'bg-teal-300' : 'bg-teal-800'}`} />
              <span>3. Paket Langganan</span>
            </div>
            <div className={step >= 4 ? 'text-teal-200' : 'text-teal-400/40'}>
              <div className={`h-1.5 rounded-full mb-1 ${step >= 4 ? 'bg-teal-300' : 'bg-teal-800'}`} />
              <span>4. Toko Siap</span>
            </div>
          </div>
        </div>

        {/* Modal Body */}
        <div className="p-6">
          {/* STEP 1: Owner Information */}
          {step === 1 && (
            <form onSubmit={handleNextStep1} className="space-y-4 text-xs">
              <div>
                <h3 className="font-extrabold text-sm text-slate-800">
                  Langkah 1: Informasi Pemilik Akun Toko
                </h3>
                <p className="text-slate-500 text-[11px] mt-0.5">
                  Akun ini akan menjadi Pemilik Utama (Owner) dengan hak akses penuh ke seluruh modul.
                </p>
              </div>

              <div>
                <label className="block font-bold text-slate-700 mb-1">Nama Lengkap Pemilik</label>
                <div className="relative">
                  <User className="w-4 h-4 text-slate-400 absolute left-3.5 top-3 pointer-events-none" />
                  <input
                    type="text"
                    required
                    value={ownerName}
                    onChange={(e) => setOwnerName(e.target.value)}
                    placeholder="Contoh: Budi Santoso"
                    className="w-full pl-10 pr-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-teal-500 focus:bg-white outline-none"
                    autoFocus
                  />
                </div>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="block font-bold text-slate-700 mb-1">Email Bisnis</label>
                  <div className="relative">
                    <Mail className="w-4 h-4 text-slate-400 absolute left-3.5 top-3 pointer-events-none" />
                    <input
                      type="email"
                      required
                      value={email}
                      onChange={(e) => setEmail(e.target.value)}
                      placeholder="owner@toko.id"
                      className="w-full pl-10 pr-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-teal-500 focus:bg-white outline-none"
                    />
                  </div>
                </div>

                <div>
                  <label className="block font-bold text-slate-700 mb-1">Nomor WhatsApp / HP</label>
                  <div className="relative">
                    <Phone className="w-4 h-4 text-slate-400 absolute left-3.5 top-3 pointer-events-none" />
                    <input
                      type="tel"
                      value={phone}
                      onChange={(e) => setPhone(e.target.value)}
                      placeholder="0812xxxxxxxx"
                      className="w-full pl-10 pr-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-teal-500 focus:bg-white outline-none"
                    />
                  </div>
                </div>
              </div>

              <div>
                <label className="block font-bold text-slate-700 mb-1">Kata Sandi Utama</label>
                <div className="relative">
                  <Lock className="w-4 h-4 text-slate-400 absolute left-3.5 top-3 pointer-events-none" />
                  <input
                    type="password"
                    required
                    minLength={8}
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    placeholder="Minimal 8 karakter"
                    className="w-full pl-10 pr-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-teal-500 focus:bg-white outline-none"
                  />
                </div>
              </div>

              <div className="pt-2 flex justify-end">
                <button
                  type="submit"
                  className="px-5 py-2.5 bg-teal-600 hover:bg-teal-700 text-white font-bold rounded-xl shadow-md shadow-teal-600/20 flex items-center space-x-2 transition-all"
                >
                  <span>Lanjut: Profil Usaha</span>
                  <ArrowRight className="w-4 h-4" />
                </button>
              </div>
            </form>
          )}

          {/* STEP 2: Store Profile & Business Characteristics */}
          {step === 2 && (
            <form onSubmit={handleNextStep2} className="space-y-4 text-xs">
              <div>
                <h3 className="font-extrabold text-sm text-slate-800">
                  Langkah 2: Profil & Karakteristik Usaha
                </h3>
                <p className="text-slate-500 text-[11px] mt-0.5">
                  Sistem akan otomatis menyesuaikan alur kasir dan satuan standar sesuai karakteristik bisnis Anda.
                </p>
              </div>

              <div>
                <label className="block font-bold text-slate-700 mb-1">Nama Toko / Usaha</label>
                <div className="relative">
                  <Store className="w-4 h-4 text-slate-400 absolute left-3.5 top-3 pointer-events-none" />
                  <input
                    type="text"
                    required
                    value={storeName}
                    onChange={(e) => setStoreName(e.target.value)}
                    placeholder="Contoh: Toko Berkah Mandiri"
                    className="w-full pl-10 pr-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-teal-500 focus:bg-white outline-none"
                    autoFocus
                  />
                </div>
              </div>

              <div>
                <label className="block font-bold text-slate-700 mb-1.5">
                  Jenis Karakteristik Usaha:
                </label>
                <div className="grid grid-cols-2 gap-2">
                  {[
                    { id: 'retail', label: 'Retail / Minimarket', desc: 'Scan barcode cepat, multi-tier pricing' },
                    { id: 'fnb', label: 'F&B / Kafe & Resto', desc: 'Dapur, pesanan meja, pajak PB1' },
                    { id: 'pharmacy', label: 'Apotek & Farmasi', desc: 'Batch expired, resep obat' },
                    { id: 'wholesale', label: 'Grosir / Sembako', desc: 'Satuan karton/dus, limit tempo' },
                  ].map((cat) => (
                    <button
                      key={cat.id}
                      type="button"
                      onClick={() => setBusinessType(cat.id)}
                      className={`p-3 rounded-xl border text-left transition-all ${
                        businessType === cat.id
                          ? 'border-teal-600 bg-teal-50/70 text-teal-900 shadow-xs'
                          : 'border-slate-200 hover:border-slate-300 bg-white text-slate-600'
                      }`}
                    >
                      <p className="font-bold text-xs">{cat.label}</p>
                      <p className="text-[10px] text-slate-500 mt-0.5 leading-snug">{cat.desc}</p>
                    </button>
                  ))}
                </div>
              </div>

              <div>
                <label className="block font-bold text-slate-700 mb-1">Kota / Lokasi Cabang Utama</label>
                <div className="relative">
                  <MapPin className="w-4 h-4 text-slate-400 absolute left-3.5 top-3 pointer-events-none" />
                  <input
                    type="text"
                    value={city}
                    onChange={(e) => setCity(e.target.value)}
                    placeholder="Kota outlet utama"
                    className="w-full pl-10 pr-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-teal-500 focus:bg-white outline-none"
                  />
                </div>
              </div>

              <div className="pt-2 flex justify-between items-center">
                <button
                  type="button"
                  onClick={() => setStep(1)}
                  className="px-4 py-2 text-slate-600 hover:text-slate-800 font-bold flex items-center space-x-1"
                >
                  <ArrowLeft className="w-4 h-4" />
                  <span>Kembali</span>
                </button>
                <button
                  type="submit"
                  className="px-5 py-2.5 bg-teal-600 hover:bg-teal-700 text-white font-bold rounded-xl shadow-md shadow-teal-600/20 flex items-center space-x-2 transition-all"
                >
                  <span>Lanjut: Pilih Paket</span>
                  <ArrowRight className="w-4 h-4" />
                </button>
              </div>
            </form>
          )}

          {/* STEP 3: Plan Selection */}
          {step === 3 && (
            <div className="space-y-4 text-xs">
              <div>
                <h3 className="font-extrabold text-sm text-slate-800">
                  Langkah 3: Pilih Paket Berlangganan
                </h3>
                <p className="text-slate-500 text-[11px] mt-0.5">
                  Anda dapat mencoba gratis 14 hari penuh tanpa kartu kredit, atau langsung mengaktifkan paket resmi.
                </p>
              </div>

              <div className="space-y-2.5">
                {/* Option 1: Free Trial */}
                <div
                  onClick={() => setSelectedPlan('trial')}
                  className={`p-3.5 rounded-2xl border cursor-pointer transition-all flex items-center justify-between ${
                    selectedPlan === 'trial'
                      ? 'border-teal-600 bg-teal-50/60 ring-2 ring-teal-500/20'
                      : 'border-slate-200 hover:border-slate-300'
                  }`}
                >
                  <div className="flex items-center space-x-3">
                    <div className="p-2 rounded-xl bg-teal-100 text-teal-800">
                      <Sparkles className="w-5 h-5" />
                    </div>
                    <div>
                      <p className="font-black text-slate-800 text-xs">Uji Coba Gratis 14 Hari (Free Trial)</p>
                      <p className="text-[11px] text-slate-500">
                        Akses fitur lengkap Pro tanpa biaya dan tanpa kartu kredit.
                      </p>
                    </div>
                  </div>
                  <span className="font-black text-teal-800 text-sm">Gratis</span>
                </div>

                {/* Option 2: Starter */}
                <div
                  onClick={() => setSelectedPlan('starter')}
                  className={`p-3.5 rounded-2xl border cursor-pointer transition-all flex items-center justify-between ${
                    selectedPlan === 'starter'
                      ? 'border-teal-600 bg-teal-50/60 ring-2 ring-teal-500/20'
                      : 'border-slate-200 hover:border-slate-300'
                  }`}
                >
                  <div className="flex items-center space-x-3">
                    <div className="p-2 rounded-xl bg-slate-100 text-slate-700">
                      <Store className="w-5 h-5" />
                    </div>
                    <div>
                      <p className="font-black text-slate-800 text-xs">Paket Starter</p>
                      <p className="text-[11px] text-slate-500">
                        1 Cabang Toko, 2 Kasir, POS Kasir Cepat.
                      </p>
                    </div>
                  </div>
                  <span className="font-black text-slate-900 text-xs">Rp 150.000/bln</span>
                </div>

                {/* Option 3: Pro */}
                <div
                  onClick={() => setSelectedPlan('pro')}
                  className={`p-3.5 rounded-2xl border cursor-pointer transition-all flex items-center justify-between ${
                    selectedPlan === 'pro'
                      ? 'border-teal-600 bg-teal-50/60 ring-2 ring-teal-500/20'
                      : 'border-slate-200 hover:border-slate-300'
                  }`}
                >
                  <div className="flex items-center space-x-3">
                    <div className="p-2 rounded-xl bg-indigo-100 text-indigo-700">
                      <Zap className="w-5 h-5" />
                    </div>
                    <div>
                      <p className="font-black text-slate-800 text-xs">Paket Pro Bisnis</p>
                      <p className="text-[11px] text-slate-500">
                        Hingga 3 Cabang, Multi-gudang, CRM & Limit Tempo.
                      </p>
                    </div>
                  </div>
                  <span className="font-black text-indigo-900 text-xs">Rp 250.000/bln</span>
                </div>
              </div>

              <div className="pt-2 flex justify-between items-center">
                <button
                  type="button"
                  onClick={() => setStep(2)}
                  className="px-4 py-2 text-slate-600 hover:text-slate-800 font-bold flex items-center space-x-1"
                >
                  <ArrowLeft className="w-4 h-4" />
                  <span>Kembali</span>
                </button>
                <button
                  type="button"
                  onClick={handleFinishOnboarding}
                  className="px-6 py-2.5 bg-teal-600 hover:bg-teal-700 text-white font-bold rounded-xl shadow-md shadow-teal-600/20 flex items-center space-x-2 transition-all"
                >
                  <span>Selesaikan & Luncurkan Toko</span>
                  <CheckCircle2 className="w-4 h-4" />
                </button>
              </div>
            </div>
          )}

          {/* STEP 4: Initializing & Launching */}
          {step === 4 && (
            <div className="py-6 text-center space-y-4">
              {isSubmitting ? (
                <>
                  <div className="w-14 h-14 bg-teal-50 text-teal-600 rounded-full flex items-center justify-center mx-auto animate-pulse">
                    <Loader2 className="w-8 h-8 animate-spin" />
                  </div>
                  <div>
                    <h3 className="text-base font-black text-slate-800">
                      Menyiapkan Database Toko Anda...
                    </h3>
                    <p className="text-xs text-slate-500 mt-1 max-w-sm mx-auto">
                      Membuat akun pemilik, cabang utama, gudang, metode pembayaran, serta standar akuntansi toko Anda.
                    </p>
                  </div>
                </>
              ) : errorMsg ? (
                <>
                  <div className="w-14 h-14 bg-rose-100 text-rose-600 rounded-2xl flex items-center justify-center mx-auto">
                    <AlertCircle className="w-8 h-8" />
                  </div>
                  <div>
                    <h3 className="text-base font-black text-slate-900">Pendaftaran Toko Gagal</h3>
                    <p className="text-xs text-rose-700 bg-rose-50 border border-rose-200 rounded-xl p-3 mt-2 max-w-sm mx-auto">
                      {errorMsg}
                    </p>
                  </div>
                  <div className="flex justify-center gap-2 pt-2">
                    <button
                      type="button"
                      onClick={() => setStep(1)}
                      className="px-4 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs rounded-xl cursor-pointer"
                    >
                      Perbaiki Data Pemilik
                    </button>
                    <button
                      type="button"
                      onClick={() => setStep(3)}
                      className="px-4 py-2.5 bg-[#0D9488] hover:bg-[#0F766E] text-white font-bold text-xs rounded-xl cursor-pointer"
                    >
                      Kembali ke Pilihan Paket
                    </button>
                  </div>
                </>
              ) : (
                <>
                  <div className="w-16 h-16 bg-emerald-100 text-emerald-600 rounded-3xl flex items-center justify-center mx-auto shadow-md">
                    <CheckCircle2 className="w-10 h-10" />
                  </div>
                  <div>
                    <h3 className="text-lg font-black text-slate-900">
                      Selamat Datang di SalamPOS!
                    </h3>
                    <p className="text-xs text-slate-600 mt-1">
                      Toko <strong>{registeredResult?.tenant?.name || storeName}</strong> telah berhasil dibuat dan siap melayani transaksi kasir.
                    </p>
                    {registeredResult?.tenant?.business_code && (
                      <div className="mt-3 inline-flex flex-wrap items-center justify-center gap-2 px-3 py-1.5 bg-teal-50 border border-teal-200 rounded-xl text-[11px] text-teal-900">
                        <span>Kode Bisnis: <strong>{registeredResult.tenant.business_code}</strong></span>
                        <span>•</span>
                        <span>{registeredResult.branch?.name || 'Cabang Utama'}</span>
                      </div>
                    )}
                  </div>

                  <button
                    type="button"
                    onClick={handleLaunchStore}
                    className="w-full mt-4 py-3 bg-[#0D9488] hover:bg-[#0F766E] text-white font-black text-xs rounded-xl shadow-lg shadow-teal-900/15 transition-all uppercase tracking-wider cursor-pointer"
                  >
                    Buka Dashboard Toko Saya Sekarang &rarr;
                  </button>
                </>
              )}
            </div>
          )}
        </div>
      </div>
    </div>
  );
};
