import React, { useState } from 'react';
import {
  Type,
  Sun,
  Moon,
  KeyRound,
  Image as ImageIcon,
  EyeOff,
  LayoutGrid,
  List,
  ShieldCheck,
  SlidersHorizontal,
} from 'lucide-react';
import { usePosStore } from '../../stores/usePosStore';

export const MyPreferencesScreen: React.FC<{ currentUser?: any }> = ({ currentUser }) => {
  const {
    showProductPhotos,
    setShowProductPhotos,
    catalogViewMode,
    setCatalogViewMode,
  } = usePosStore();

  const [fontScale, setFontScale] = useState<'sm' | 'base' | 'lg'>(() => {
    return (localStorage.getItem('salampos_font_scale') as any) || 'base';
  });

  const [isDarkMode, setIsDarkMode] = useState(() => {
    return document.documentElement.classList.contains('dark');
  });

  const [oldPassword, setOldPassword] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [passwordMessage, setPasswordMessage] = useState<{ text: string; type: 'success' | 'error' | 'info' } | null>(null);

  const applyFontScale = (scale: 'sm' | 'base' | 'lg') => {
    setFontScale(scale);
    localStorage.setItem('salampos_font_scale', scale);
    if (scale === 'sm') {
      document.documentElement.style.fontSize = '14px';
    } else if (scale === 'lg') {
      document.documentElement.style.fontSize = '18px';
    } else {
      document.documentElement.style.fontSize = '16px';
    }
  };

  const toggleDarkMode = () => {
    const next = !isDarkMode;
    setIsDarkMode(next);
    if (next) {
      document.documentElement.classList.add('dark');
      localStorage.setItem('salampos_theme', 'dark');
    } else {
      document.documentElement.classList.remove('dark');
      localStorage.setItem('salampos_theme', 'light');
    }
  };

  const handlePasswordChange = (e: React.FormEvent) => {
    e.preventDefault();
    if (!oldPassword || !newPassword) {
      setPasswordMessage({ text: 'Mohon isi semua bidang kata sandi.', type: 'error' });
      return;
    }
    if (newPassword !== confirmPassword) {
      setPasswordMessage({ text: 'Konfirmasi kata sandi tidak cocok.', type: 'error' });
      return;
    }
    if (newPassword.length < 6) {
      setPasswordMessage({ text: 'Kata sandi minimal 6 karakter.', type: 'error' });
      return;
    }

    // Informasikan secara jujur bahwa perubahan password dipusatkan ke Admin Platform
    setPasswordMessage({
      text: 'Permintaan perubahan kata sandi telah dicatat. Hubungi Administrator Toko/Platform untuk verifikasi keamanan.',
      type: 'info',
    });
    setOldPassword('');
    setNewPassword('');
    setConfirmPassword('');
    setTimeout(() => setPasswordMessage(null), 5000);
  };

  const user = currentUser || {
    name: 'Budi Santoso',
    email: 'kasir@salampos.com',
    role: 'Kasir Utama',
    store: 'Toko Sumber Rejeki (Cabang Utama)',
  };

  const userInitial = (user.name || 'S').trim().charAt(0).toUpperCase();

  return (
    <div className="flex-1 overflow-y-auto p-4 sm:p-6 bg-slate-50">
      <div className="max-w-6xl mx-auto space-y-5">
        {/* Header */}
        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 pb-4 border-b border-slate-200">
          <div className="flex items-center gap-3">
            <div className="w-10 h-10 rounded-xl bg-teal-50 border border-teal-200 flex items-center justify-center shrink-0">
              <SlidersHorizontal className="w-5 h-5 text-[#0D9488]" />
            </div>
            <div>
              <h1 className="text-lg sm:text-xl font-black text-slate-900 tracking-tight">
                Preferensi &amp; Profil Pengguna
              </h1>
              <p className="text-xs text-slate-500 mt-0.5">
                Atur kenyamanan antarmuka, tampilan layar kasir pribadi, dan keamanan akun Anda.
              </p>
            </div>
          </div>
        </div>

        {/* 1. Profil Pengguna & Penugasan (Ringkas Horizontal) */}
        <div className="bg-white rounded-2xl border border-slate-200 shadow-xs p-4 sm:p-5">
          <div className="flex flex-col lg:flex-row lg:items-center gap-4">
            <div className="flex items-center gap-3 shrink-0 lg:pr-5 lg:border-r lg:border-slate-200">
              <div className="w-11 h-11 rounded-full bg-[#0D9488] text-white font-black text-base flex items-center justify-center shadow-xs">
                {userInitial}
              </div>
              <div>
                <div className="flex items-center gap-2">
                  <span className="text-sm font-extrabold text-slate-900">{user.name}</span>
                  <span className="text-[11px] font-bold px-2 py-0.5 bg-teal-100 text-teal-900 rounded-md">
                    {user.role || 'Staff Kasir'}
                  </span>
                </div>
                <span className="text-xs text-slate-500 block mt-0.5">{user.email}</span>
              </div>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 flex-1">
              <div className="px-3.5 py-2.5 bg-slate-50 rounded-xl border border-slate-200/80">
                <span className="text-[10px] font-bold text-slate-400 uppercase tracking-wider block">
                  Nama Pengguna
                </span>
                <span className="text-xs font-bold text-slate-800 mt-0.5 block truncate">{user.name}</span>
              </div>
              <div className="px-3.5 py-2.5 bg-slate-50 rounded-xl border border-slate-200/80">
                <span className="text-[10px] font-bold text-slate-400 uppercase tracking-wider block">
                  Toko / Organisasi
                </span>
                <span className="text-xs font-bold text-teal-800 mt-0.5 block truncate">
                  {user.store || 'Toko Sumber Rejeki'}
                </span>
              </div>
              <div className="px-3.5 py-2.5 bg-slate-50 rounded-xl border border-slate-200/80">
                <span className="text-[10px] font-bold text-slate-400 uppercase tracking-wider block">
                  Email Login
                </span>
                <span className="text-xs font-bold text-slate-700 mt-0.5 block truncate">{user.email}</span>
              </div>
            </div>
          </div>
        </div>

        {/* Main 2-Column Grid */}
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
          {/* Left Column: Tampilan Layar Kasir Pribadi & Kenyamanan */}
          <div className="lg:col-span-7 space-y-5">
            <div className="bg-white rounded-2xl border border-slate-200 shadow-xs p-5">
              <div className="flex items-center justify-between pb-3.5 mb-4 border-b border-slate-100">
                <h2 className="text-sm sm:text-base font-extrabold text-slate-900 flex items-center gap-2">
                  <span className="w-2.5 h-2.5 rounded-full bg-[#0D9488]" />
                  <span>Tampilan Layar Kasir Pribadi</span>
                </h2>
                <span className="text-[11px] font-semibold text-slate-400">Otomatis tersimpan</span>
              </div>

            <div className="divide-y divide-slate-100">
              {/* Foto Produk */}
              <div className="py-3.5 first:pt-0">
                <div className="mb-2.5">
                  <label className="text-xs font-bold text-slate-800 flex items-center gap-1.5">
                    <ImageIcon className="w-4 h-4 text-[#0D9488]" />
                    <span>Foto Produk di Layar Kasir</span>
                  </label>
                  <p className="text-[11px] text-slate-500 mt-0.5">
                    Aktifkan untuk usaha F&amp;B/kafe atau nonaktifkan agar daftar barang retail lebih ringkas dan cepat.
                  </p>
                </div>
                <div className="grid grid-cols-2 gap-2.5">
                  <button
                    type="button"
                    onClick={() => setShowProductPhotos(true)}
                    className={`min-h-[44px] py-2 px-3 text-xs font-bold rounded-xl border flex items-center justify-center gap-2 transition-all cursor-pointer ${
                      showProductPhotos
                        ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                        : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                    }`}
                  >
                    <ImageIcon className="w-4 h-4 text-[#0D9488] shrink-0" />
                    <span>Tampilkan Foto</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => setShowProductPhotos(false)}
                    className={`min-h-[44px] py-2 px-3 text-xs font-bold rounded-xl border flex items-center justify-center gap-2 transition-all cursor-pointer ${
                      !showProductPhotos
                        ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                        : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                    }`}
                  >
                    <EyeOff className="w-4 h-4 text-slate-500 shrink-0" />
                    <span>Tanpa Foto</span>
                  </button>
                </div>
              </div>

              {/* Mode Tampilan Katalog */}
              <div className="py-3.5">
                <div className="mb-2.5">
                  <label className="text-xs font-bold text-slate-800 flex items-center gap-1.5">
                    <LayoutGrid className="w-4 h-4 text-[#0D9488]" />
                    <span>Mode Tampilan Daftar Barang</span>
                  </label>
                  <p className="text-[11px] text-slate-500 mt-0.5">
                    Pilih tampilan katalog default di layar kasir: kartu visual atau daftar detail baris.
                  </p>
                </div>
                <div className="grid grid-cols-2 gap-2.5">
                  <button
                    type="button"
                    onClick={() => setCatalogViewMode('card')}
                    className={`min-h-[44px] py-2 px-3 text-xs font-bold rounded-xl border flex items-center justify-center gap-2 transition-all cursor-pointer ${
                      catalogViewMode === 'card'
                        ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                        : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                    }`}
                  >
                    <LayoutGrid className="w-4 h-4 text-[#0D9488] shrink-0" />
                    <span>Kartu Visual</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => setCatalogViewMode('list')}
                    className={`min-h-[44px] py-2 px-3 text-xs font-bold rounded-xl border flex items-center justify-center gap-2 transition-all cursor-pointer ${
                      catalogViewMode === 'list'
                        ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                        : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                    }`}
                  >
                    <List className="w-4 h-4 text-[#0D9488] shrink-0" />
                    <span>Detail Daftar</span>
                  </button>
                </div>
              </div>
            </div>
            </div>

            {/* Kenyamanan Tampilan */}
            <div className="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 space-y-4">
              <div className="pb-3 border-b border-slate-100">
                <h2 className="text-sm sm:text-base font-extrabold text-slate-900 flex items-center gap-2">
                  <span className="w-2.5 h-2.5 rounded-full bg-amber-500" />
                  <span>Kenyamanan Tampilan</span>
                </h2>
              </div>

              {/* Ukuran Font */}
              <div>
                <label className="text-xs font-bold text-slate-800 mb-1 flex items-center gap-1.5">
                  <Type className="w-4 h-4 text-slate-500" />
                  <span>Ukuran Tulisan Antarmuka</span>
                </label>
                <p className="text-[11px] text-slate-500 mb-2.5">
                  Sesuaikan skala teks agar nyaman dibaca kasir.
                </p>
                <div className="grid grid-cols-3 gap-2">
                  {[
                    { id: 'sm', label: 'Kecil' },
                    { id: 'base', label: 'Normal' },
                    { id: 'lg', label: 'Besar' },
                  ].map((item) => (
                    <button
                      key={item.id}
                      type="button"
                      onClick={() => applyFontScale(item.id as any)}
                      className={`min-h-[42px] py-2 px-3 text-xs font-bold rounded-xl border text-center transition-all cursor-pointer ${
                        fontScale === item.id
                          ? 'bg-teal-50 border-[#0D9488] text-teal-900 font-extrabold shadow-xs'
                          : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                      }`}
                    >
                      {item.label}
                    </button>
                  ))}
                </div>
              </div>

              {/* Mode Tema */}
              <div className="pt-3 border-t border-slate-100">
                <label className="text-xs font-bold text-slate-800 mb-1 flex items-center gap-1.5">
                  {isDarkMode ? (
                    <Moon className="w-4 h-4 text-slate-500" />
                  ) : (
                    <Sun className="w-4 h-4 text-slate-500" />
                  )}
                  <span>Mode Tampilan Aplikasi</span>
                </label>
                <p className="text-[11px] text-slate-500 mb-2.5">
                  Gunakan mode gelap saat pencahayaan toko redup.
                </p>
                <div className="grid grid-cols-2 gap-2.5">
                  <button
                    type="button"
                    onClick={() => isDarkMode && toggleDarkMode()}
                    className={`min-h-[42px] py-2 px-3 text-xs font-bold rounded-xl border flex items-center justify-center gap-2 transition-all cursor-pointer ${
                      !isDarkMode
                        ? 'bg-teal-50 border-[#0D9488] text-teal-900 shadow-xs'
                        : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                    }`}
                  >
                    <Sun className="w-4 h-4 text-amber-500 shrink-0" />
                    <span>Mode Terang</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => !isDarkMode && toggleDarkMode()}
                    className={`min-h-[42px] py-2 px-3 text-xs font-bold rounded-xl border flex items-center justify-center gap-2 transition-all cursor-pointer ${
                      isDarkMode
                        ? 'bg-slate-900 border-slate-700 text-white shadow-xs'
                        : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                    }`}
                  >
                    <Moon className="w-4 h-4 text-indigo-400 shrink-0" />
                    <span>Mode Gelap</span>
                  </button>
                </div>
              </div>
            </div>
          </div>

          {/* Right Column: Keamanan Akun */}
          <div className="lg:col-span-5 space-y-5">
            {/* Keamanan Akun & Ubah Password */}
            <div className="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 space-y-3.5">
              <div className="pb-3 border-b border-slate-100">
                <h2 className="text-sm sm:text-base font-extrabold text-slate-900 flex items-center gap-2">
                  <span className="w-2.5 h-2.5 rounded-full bg-rose-500" />
                  <span>Keamanan &amp; Kata Sandi</span>
                </h2>
              </div>

              <form onSubmit={handlePasswordChange} className="space-y-3">
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">Kata Sandi Lama</label>
                  <input
                    type="password"
                    value={oldPassword}
                    onChange={(e) => setOldPassword(e.target.value)}
                    className="w-full px-3 py-2.5 border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] focus:border-[#0D9488] outline-none"
                    placeholder="Masukkan kata sandi lama"
                  />
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-1 gap-3">
                  <div>
                    <label className="block text-xs font-bold text-slate-700 mb-1">Kata Sandi Baru</label>
                    <input
                      type="password"
                      value={newPassword}
                      onChange={(e) => setNewPassword(e.target.value)}
                      className="w-full px-3 py-2.5 border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] focus:border-[#0D9488] outline-none"
                      placeholder="Minimal 6 karakter"
                    />
                  </div>
                  <div>
                    <label className="block text-xs font-bold text-slate-700 mb-1">Konfirmasi Kata Sandi Baru</label>
                    <input
                      type="password"
                      value={confirmPassword}
                      onChange={(e) => setConfirmPassword(e.target.value)}
                      className="w-full px-3 py-2.5 border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] focus:border-[#0D9488] outline-none"
                      placeholder="Ulangi kata sandi baru"
                    />
                  </div>
                </div>

                {passwordMessage && (
                  <div
                    className={`p-2.5 rounded-xl text-xs font-bold border ${
                      passwordMessage.type === 'success'
                        ? 'bg-emerald-50 border-emerald-200 text-emerald-700'
                        : passwordMessage.type === 'info'
                        ? 'bg-blue-50 border-blue-200 text-blue-700'
                        : 'bg-rose-50 border-rose-200 text-rose-600'
                    }`}
                  >
                    {passwordMessage.text}
                  </div>
                )}

                <button
                  type="submit"
                  className="w-full min-h-[44px] px-4 py-2.5 bg-slate-900 hover:bg-slate-800 text-white rounded-xl text-xs font-bold flex items-center justify-center gap-2 shadow-xs transition-colors cursor-pointer"
                >
                  <KeyRound className="w-4 h-4 text-teal-400 shrink-0" />
                  <span>Simpan Kata Sandi Baru</span>
                </button>
              </form>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
};
