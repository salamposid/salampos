import React, { useEffect, useState } from 'react';
import { ArrowRight, Briefcase, Building2, Sparkles, Store } from 'lucide-react';
import { Navbar } from './components/Navbar';
import { PosSimulator } from './components/PosSimulator';
import { CapabilitiesSection } from './components/CapabilitiesSection';
import { ExperienceModesSection } from './components/ExperienceModesSection';
import { PricingSection } from './components/PricingSection';
import { FaqAndCtaSection } from './components/FaqAndCtaSection';
import { LoginView } from './components/LoginView';
import { Footer } from './components/Footer';
import { EXPERIENCE_MODES, Locale, TRANSLATIONS } from './content/translations';
import heroUmkmImg from './assets/images/hero_umkm_cashier_1796525858196.jpg';

export default function App() {
  const [locale, setLocale] = useState<Locale>('id');
  const [view, setView] = useState<'landing' | 'login'>(() =>
    typeof window !== 'undefined' && window.location.hash === '#/login' ? 'login' : 'landing'
  );
  const [selectedPlanCode, setSelectedPlanCode] = useState<'trial' | 'starter' | 'pro' | null>(
    null
  );
  const [selectedMode, setSelectedMode] = useState<'simple' | 'business' | 'professional'>(
    'business'
  );
  const [heroImageFailed, setHeroImageFailed] = useState(false);

  useEffect(() => {
    document.documentElement.lang = locale;
  }, [locale]);

  useEffect(() => {
    const syncFromHash = () => {
      if (window.location.hash === '#/login') {
        setView('login');
      } else if (window.location.hash === '' || window.location.hash === '#top') {
        setView('landing');
      }
    };
    window.addEventListener('hashchange', syncFromHash);
    return () => window.removeEventListener('hashchange', syncFromHash);
  }, []);

  const openLogin = (planCode: 'trial' | 'starter' | 'pro' | null = null) => {
    if (planCode) {
      setSelectedPlanCode(planCode);
    }
    setView('login');
    window.location.hash = '#/login';
    window.scrollTo({ top: 0, behavior: 'smooth' });
  };

  const backHome = () => {
    setView('landing');
    if (window.location.hash === '#/login') {
      window.location.hash = '#top';
    }
    window.scrollTo({ top: 0, behavior: 'smooth' });
  };

  const tHero = TRANSLATIONS[locale].hero;

  return (
    <div id="top" className="min-h-screen bg-[#F8FAFC] text-slate-900">
      <Navbar
        locale={locale}
        onOpenLogin={() => openLogin(null)}
        isLoginView={view === 'login'}
        onBackHome={backHome}
      />

      {view === 'login' ? (
        <LoginView
          locale={locale}
          selectedPlanCode={selectedPlanCode}
          onBackHome={backHome}
          onToggleLocale={setLocale}
        />
      ) : (
        <main>
          {/* HERO SECTION */}
          <section className="border-b border-slate-200 bg-white py-10 sm:py-16">
            <div className="mx-auto max-w-6xl px-4 sm:px-6">
              {/* Language & Context Utility Row (kept outside <header> per Top Bar Contract) */}
              <div className="mb-8 flex flex-wrap items-center justify-between gap-4 border-b border-slate-100 pb-4">
                <p className="text-xs font-semibold text-[#0F766E]">{tHero.eyebrow}</p>

                <div
                  role="group"
                  aria-label="Language switcher"
                  className="inline-flex rounded-lg border border-slate-200 bg-[#F8FAFC] p-1"
                >
                  {(
                    [
                      { code: 'id', label: 'Indonesia' },
                      { code: 'en', label: 'English' },
                    ] as const
                  ).map((lang) => (
                    <button
                      key={lang.code}
                      type="button"
                      onClick={() => setLocale(lang.code)}
                      className={`rounded-md px-3 py-1 text-xs font-bold transition-colors cursor-pointer whitespace-nowrap ${
                        locale === lang.code
                          ? 'bg-[#0D9488] text-white'
                          : 'text-slate-600 hover:text-slate-900'
                      }`}
                    >
                      {lang.label}
                    </button>
                  ))}
                </div>
              </div>

              <div className="grid grid-cols-1 items-stretch gap-10 lg:grid-cols-12 lg:gap-12">
                <div className="flex flex-col justify-center lg:col-span-6">
                  <h1 className="text-3xl font-extrabold leading-[1.14] tracking-tight text-slate-900 sm:text-5xl text-balance">
                    {tHero.headline}
                  </h1>
                  <p className="mt-5 max-w-xl text-base leading-relaxed text-slate-600">
                    {tHero.subheadline}
                  </p>

                  <div className="mt-8 flex flex-wrap items-center gap-3.5">
                    <button
                      type="button"
                      onClick={() => openLogin(null)}
                      className="inline-flex min-h-[48px] items-center justify-center gap-2 rounded-xl bg-[#0D9488] px-6 py-3 text-sm font-bold text-white transition-colors duration-150 hover:bg-[#0F766E] active:scale-[0.99] cursor-pointer whitespace-nowrap shrink-0 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0D9488] focus-visible:ring-offset-2"
                    >
                      <span>{tHero.primaryCta}</span>
                      <ArrowRight className="h-4 w-4" />
                    </button>

                    <a
                      href="#simulasi"
                      className="inline-flex min-h-[48px] items-center justify-center rounded-xl border border-slate-300 bg-white px-5 py-3 text-sm font-semibold text-slate-800 transition-colors hover:border-[#0D9488] hover:text-[#0D9488] whitespace-nowrap shrink-0"
                    >
                      {tHero.secondaryCta}
                    </a>
                  </div>

                  <p className="mt-6 text-xs font-medium text-slate-500">{tHero.trustLine}</p>
                </div>

                <div className="lg:col-span-6">
                  {heroImageFailed ? (
                    <div className="flex aspect-[16/10] h-full w-full flex-col items-center justify-center rounded-2xl border border-slate-200 bg-gradient-to-br from-[#F0FDFA] via-white to-slate-100 p-8 text-center">
                      <Store className="h-10 w-10 text-[#0D9488]" />
                      <p className="mt-3 text-base font-extrabold text-slate-900">SalamPOS</p>
                    </div>
                  ) : (
                    <div className="aspect-[16/10] h-full w-full overflow-hidden rounded-2xl border border-slate-200 bg-slate-100">
                      <img
                        src={heroUmkmImg}
                        alt={
                          locale === 'id'
                            ? 'Pemilik usaha UMKM melayani pelanggan menggunakan tablet kasir SalamPOS dan printer struk thermal'
                            : 'SME store owner serving a customer using SalamPOS tablet checkout and thermal printer'
                        }
                        referrerPolicy="no-referrer"
                        onError={() => setHeroImageFailed(true)}
                        className="h-full w-full object-cover"
                      />
                    </div>
                  )}
                </div>
              </div>

              {/* 3 Mode Tampilan (Simple, Business, Professional) on the First Screen */}
              <div className="mt-10 border-t border-slate-200 pt-7">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                  <p className="text-xs font-bold uppercase tracking-wider text-slate-500">
                    {locale === 'id'
                      ? '3 Mode Tampilan Sesuai Skala Usaha'
                      : '3 Display Modes for Every Business Scale'}
                  </p>
                  <a
                    href="#mode"
                    className="text-xs font-semibold text-[#0D9488] hover:text-[#0F766E] whitespace-nowrap"
                  >
                    {locale === 'id' ? 'Lihat rincian modul →' : 'View module breakdown →'}
                  </a>
                </div>

                <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                  {EXPERIENCE_MODES.map((mode) => {
                    const isSelected = selectedMode === mode.code;
                    const Icon =
                      mode.code === 'simple'
                        ? Sparkles
                        : mode.code === 'business'
                          ? Briefcase
                          : Building2;

                    return (
                      <button
                        key={mode.code}
                        type="button"
                        onClick={() => setSelectedMode(mode.code)}
                        className={`flex flex-col justify-between rounded-xl border p-4 text-left transition-colors duration-150 cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0D9488] ${
                          isSelected
                            ? 'border-[#0D9488] bg-[#F0FDFA]/70'
                            : 'border-slate-200 bg-[#F8FAFC]/60 hover:border-slate-300 hover:bg-white'
                        }`}
                      >
                        <div>
                          <div className="flex items-center justify-between gap-2">
                            <span className="inline-flex items-center gap-2 text-sm font-extrabold text-slate-900">
                              <Icon className="h-4 w-4 shrink-0 text-[#0D9488]" />
                              <span>{mode.title[locale]}</span>
                            </span>
                            {isSelected && (
                              <span className="text-[11px] font-bold text-[#0D9488]">
                                {locale === 'id' ? 'Dipilih' : 'Selected'}
                              </span>
                            )}
                          </div>
                          <p className="mt-1.5 text-xs font-medium text-slate-700">
                            {mode.audience[locale]}
                          </p>
                        </div>

                        <p className="mt-3 border-t border-slate-200/80 pt-2.5 text-[11px] leading-relaxed text-slate-500">
                          {mode.summary[locale]}
                        </p>
                      </button>
                    );
                  })}
                </div>
              </div>
            </div>
          </section>

          {/* INTERACTIVE PRODUCT-LED SIMULATOR (OPTION B) */}
          <PosSimulator locale={locale} />

          {/* OPERATIONAL PILLARS */}
          <CapabilitiesSection locale={locale} />

          {/* EXPERIENCE MODES */}
          <ExperienceModesSection
            locale={locale}
            selectedCode={selectedMode}
            onSelectCode={setSelectedMode}
          />

          {/* PRICING & ADD-ON CALCULATOR */}
          <PricingSection locale={locale} onSelectPlan={(code) => openLogin(code)} />

          {/* FAQ & CLOSING CTA */}
          <FaqAndCtaSection locale={locale} onOpenLogin={() => openLogin(null)} />
        </main>
      )}

      <Footer
        locale={locale}
        onToggleLocale={setLocale}
        onOpenLogin={() => openLogin(null)}
        onBackHome={backHome}
      />
    </div>
  );
}
