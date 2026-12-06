import React, { useMemo, useState } from 'react';
import { Check, Minus, Plus } from 'lucide-react';
import {
  ADDON_RATES,
  BILLING_TIERS,
  formatIdr,
  Locale,
  PLAN_SCHEMAS,
  TRANSLATIONS,
} from '../content/translations';

interface PricingSectionProps {
  locale: Locale;
  onSelectPlan: (planCode: 'trial' | 'starter' | 'pro') => void;
}

export const PricingSection: React.FC<PricingSectionProps> = ({ locale, onSelectPlan }) => {
  const t = TRANSLATIONS[locale].pricing;
  const [selectedMonths, setSelectedMonths] = useState<number>(12);
  const [calcPlanCode, setCalcPlanCode] = useState<'starter' | 'pro'>('starter');
  const [extraBranches, setExtraBranches] = useState(0);
  const [extraCashiers, setExtraCashiers] = useState(0);
  const [extraProductBlocks, setExtraProductBlocks] = useState(0);

  const activeTier = BILLING_TIERS.find((tier) => tier.months === selectedMonths) ?? BILLING_TIERS[0];

  const computeTieredPricing = (monthlyPrice: number) => {
    if (monthlyPrice === 0) {
      return { effectiveMonthly: 0, totalBilled: 0, saved: 0 };
    }
    const normalTotal = monthlyPrice * activeTier.months;
    const discountedTotal = Math.round(normalTotal * (1 - activeTier.discountPct / 100));
    const effectiveMonthly = Math.round(discountedTotal / activeTier.months);
    return {
      effectiveMonthly,
      totalBilled: discountedTotal,
      saved: normalTotal - discountedTotal,
    };
  };

  const addonMonthlyTotal =
    extraBranches * ADDON_RATES.branchMonthly +
    extraCashiers * ADDON_RATES.cashierMonthly +
    extraProductBlocks * ADDON_RATES.product500Monthly;

  const calculatorBasePlan = PLAN_SCHEMAS.find((p) => p.code === calcPlanCode) ?? PLAN_SCHEMAS[1];
  const calculatorMonthlyTotal = useMemo(() => {
    const baseEffective = computeTieredPricing(calculatorBasePlan.monthlyPrice).effectiveMonthly;
    return baseEffective + addonMonthlyTotal;
  }, [calculatorBasePlan, addonMonthlyTotal, activeTier]);

  return (
    <section id="paket" className="scroll-mt-20 border-t border-slate-200 bg-white py-16 sm:py-20">
      <div className="mx-auto max-w-6xl px-4 sm:px-6">
        <div className="flex flex-col gap-6 lg:flex-row lg:items-end lg:justify-between">
          <div className="max-w-2xl">
            <p className="text-xs font-bold uppercase tracking-wider text-[#0D9488]">{t.eyebrow}</p>
            <h2 className="mt-2 text-2xl font-extrabold tracking-tight text-slate-900 sm:text-3xl text-balance">
              {t.title}
            </h2>
            <p className="mt-3 text-sm leading-relaxed text-slate-600 sm:text-base">{t.subtitle}</p>
          </div>

          {/* Billing Cycle Selector matching SubscriptionPlansScreen.tsx */}
          <div className="inline-flex flex-wrap items-center gap-1 rounded-xl border border-slate-200 bg-[#F8FAFC] p-1 self-start">
            {BILLING_TIERS.map((tier) => {
              const active = tier.months === selectedMonths;
              return (
                <button
                  key={tier.months}
                  type="button"
                  onClick={() => setSelectedMonths(tier.months)}
                  className={`inline-flex min-h-[38px] items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-bold transition-colors cursor-pointer whitespace-nowrap shrink-0 ${
                    active
                      ? 'bg-[#0D9488] text-white'
                      : 'text-slate-600 hover:bg-white hover:text-slate-900'
                  }`}
                >
                  <span>{tier.label[locale]}</span>
                  {tier.discountPct > 0 && (
                    <span
                      className={`font-mono text-[11px] ${
                        active ? 'text-[#CCFBF1]' : 'text-[#0D9488]'
                      }`}
                    >
                      -{tier.discountPct}%
                    </span>
                  )}
                </button>
              );
            })}
          </div>
        </div>

        {/* 3 Official Plans */}
        <div className="mt-10 grid grid-cols-1 gap-6 lg:grid-cols-3">
          {PLAN_SCHEMAS.map((plan) => {
            const { effectiveMonthly, totalBilled, saved } = computeTieredPricing(plan.monthlyPrice);
            const isHighlighted = Boolean(plan.highlight);

            return (
              <div
                key={plan.code}
                className={`flex flex-col justify-between rounded-2xl border p-6 sm:p-7 ${
                  isHighlighted
                    ? 'border-[#0D9488] bg-[#F0FDFA]/50'
                    : 'border-slate-200 bg-white'
                }`}
              >
                <div>
                  <div className="flex items-center justify-between gap-2">
                    <h3 className="text-lg font-extrabold text-slate-900">{plan.name[locale]}</h3>
                    {isHighlighted && (
                      <span className="text-xs font-bold text-[#0D9488]">{t.popularTag}</span>
                    )}
                  </div>

                  <p className="mt-2 min-h-[42px] text-xs leading-relaxed text-slate-600 sm:text-sm">
                    {plan.tagline[locale]}
                  </p>

                  <div className="mt-5 border-y border-slate-200 py-5">
                    <div className="flex items-baseline gap-1.5">
                      <span className="text-3xl font-extrabold tracking-tight text-slate-900 tabular-nums">
                        {formatIdr(effectiveMonthly)}
                      </span>
                      <span className="text-xs font-medium text-slate-500">{t.perMonth}</span>
                    </div>

                    {plan.monthlyPrice > 0 ? (
                      <p className="mt-1.5 text-xs text-slate-600 tabular-nums">
                        {t.billedTotal}:{' '}
                        <strong className="text-slate-900">{formatIdr(totalBilled)}</strong>
                        {saved > 0 && (
                          <span className="ml-2 font-semibold text-[#0D9488]">
                            ({t.saveLabel} {formatIdr(saved)})
                          </span>
                        )}
                      </p>
                    ) : (
                      <p className="mt-1.5 text-xs font-medium text-[#0D9488]">
                        {locale === 'id'
                          ? 'Aktif langsung 14 hari · Tanpa kartu kredit'
                          : '14 days active immediately · No credit card'}
                      </p>
                    )}
                  </div>

                  {/* Quotas Summary */}
                  <div className="mt-4 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs font-semibold text-slate-700">
                    <span>{plan.limits.branches[locale]}</span>
                    <span aria-hidden="true" className="text-slate-300">
                      ·
                    </span>
                    <span>{plan.limits.cashiers[locale]}</span>
                    <span aria-hidden="true" className="text-slate-300">
                      ·
                    </span>
                    <span>{plan.limits.products[locale]}</span>
                  </div>

                  {/* Modules List */}
                  <ul className="mt-5 space-y-2.5">
                    {plan.modules[locale].map((feat) => (
                      <li key={feat} className="flex items-start gap-2.5 text-xs text-slate-700 sm:text-sm">
                        <Check className="mt-0.5 h-4 w-4 shrink-0 text-[#0D9488]" />
                        <span>{feat}</span>
                      </li>
                    ))}
                  </ul>
                </div>

                <button
                  type="button"
                  onClick={() => onSelectPlan(plan.code)}
                  className={`mt-7 inline-flex min-h-[46px] w-full items-center justify-center rounded-xl px-4 py-3 text-sm font-bold transition-colors cursor-pointer whitespace-nowrap ${
                    isHighlighted
                      ? 'bg-[#0D9488] text-white hover:bg-[#0F766E]'
                      : 'border border-slate-300 bg-white text-slate-900 hover:border-[#0D9488] hover:text-[#0D9488]'
                  }`}
                >
                  {plan.ctaLabel[locale]}
                </button>
              </div>
            );
          })}
        </div>

        {/* Flexible Add-On Calculator matching SubscriptionPlansScreen.tsx */}
        <div className="mt-10 rounded-2xl border border-slate-200 bg-[#F8FAFC] p-6 sm:p-8">
          <div className="grid grid-cols-1 items-center gap-8 lg:grid-cols-12">
            <div className="lg:col-span-7">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                  <h3 className="text-lg font-extrabold text-slate-900">{t.addonTitle}</h3>
                  <p className="mt-1 text-xs text-slate-600 sm:text-sm">{t.addonSubtitle}</p>
                </div>

                <div className="inline-flex rounded-lg border border-slate-200 bg-white p-1">
                  {(['starter', 'pro'] as const).map((code) => (
                    <button
                      key={code}
                      type="button"
                      onClick={() => setCalcPlanCode(code)}
                      className={`rounded-md px-3 py-1.5 text-xs font-bold transition-colors cursor-pointer whitespace-nowrap ${
                        calcPlanCode === code
                          ? 'bg-[#0D9488] text-white'
                          : 'text-slate-600 hover:text-slate-900'
                      }`}
                    >
                      {code === 'starter' ? 'Starter' : 'Pro Bisnis'}
                    </button>
                  ))}
                </div>
              </div>

              <div className="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-3">
                {[
                  {
                    label: t.addonBranch,
                    rate: ADDON_RATES.branchMonthly,
                    val: extraBranches,
                    setter: setExtraBranches,
                  },
                  {
                    label: t.addonCashier,
                    rate: ADDON_RATES.cashierMonthly,
                    val: extraCashiers,
                    setter: setExtraCashiers,
                  },
                  {
                    label: t.addonProduct,
                    rate: ADDON_RATES.product500Monthly,
                    val: extraProductBlocks,
                    setter: setExtraProductBlocks,
                  },
                ].map((addon) => (
                  <div
                    key={addon.label}
                    className="flex flex-col justify-between rounded-xl border border-slate-200 bg-white p-3.5"
                  >
                    <div>
                      <p className="text-xs font-bold text-slate-900">{addon.label}</p>
                      <p className="mt-0.5 text-xs text-slate-500 tabular-nums">
                        +{formatIdr(addon.rate)}
                        {t.perMonth}
                      </p>
                    </div>
                    <div className="mt-3 flex items-center justify-between">
                      <button
                        type="button"
                        aria-label={`Decrease ${addon.label}`}
                        onClick={() => addon.setter((v) => Math.max(0, v - 1))}
                        className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 cursor-pointer"
                      >
                        <Minus className="h-3.5 w-3.5" />
                      </button>
                      <span className="font-mono text-sm font-bold text-slate-900 tabular-nums">
                        {addon.val}
                      </span>
                      <button
                        type="button"
                        aria-label={`Increase ${addon.label}`}
                        onClick={() => addon.setter((v) => Math.min(20, v + 1))}
                        className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 cursor-pointer"
                      >
                        <Plus className="h-3.5 w-3.5" />
                      </button>
                    </div>
                  </div>
                ))}
              </div>
            </div>

            <div className="flex flex-col justify-between rounded-xl border border-slate-200 bg-white p-6 lg:col-span-5">
              <div>
                <p className="text-xs font-semibold text-slate-500">{t.estimatedMonthly}</p>
                <p className="mt-2 text-3xl font-extrabold text-[#0D9488] tabular-nums">
                  {formatIdr(calculatorMonthlyTotal)}
                  <span className="ml-1 text-xs font-medium text-slate-500">{t.perMonth}</span>
                </p>
                <p className="mt-1.5 text-xs text-slate-600">
                  {t.basedOnPlan} <strong>{calculatorBasePlan.name[locale]}</strong> ({activeTier.label[locale]})
                </p>
              </div>

              <button
                type="button"
                onClick={() => onSelectPlan(calcPlanCode)}
                className="mt-5 inline-flex min-h-[44px] w-full items-center justify-center rounded-xl bg-[#0D9488] px-4 py-2.5 text-sm font-bold text-white transition-colors hover:bg-[#0F766E] cursor-pointer whitespace-nowrap"
              >
                {t.proceedToLogin}
              </button>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
};
