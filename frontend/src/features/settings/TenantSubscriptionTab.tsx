import React, { useEffect, useState } from 'react';
import { apiClient } from '../../services/api/apiClient';
import {
  AlertTriangle,
  ArrowLeft,
  Check,
  CheckCircle2,
  Clock,
  CreditCard,
  Minus,
  Plus,
  Sparkles,
  Upload,
  X,
  Zap,
} from 'lucide-react';

interface BillingTier {
  months: number;
  label: string;
  normal_price: number;
  final_price: number;
  savings_amount: number;
  savings_percent: number;
}

interface AvailablePlan {
  id: number;
  code: string;
  name: string;
  description: string;
  price_monthly: number;
  max_branches: number;
  max_cashiers: number;
  max_products: number;
  grace_period_days: number;
  billing_tiers: BillingTier[];
  module_names: string[];
}

interface TenantInvoice {
  id: number;
  invoice_number: string;
  plan_name: string;
  duration_months: number;
  total_payable: number;
  unique_code: number;
  payment_mode: 'manual_transfer' | 'qris' | 'payment_gateway';
  payment_channel: string | null;
  status: string;
  due_date: string | null;
  rejection_reason: string | null;
}

interface PublicPaymentConfig {
  manual_transfer_enabled: boolean;
  manual_banks: Array<{ bank_name: string; account_number: string; account_holder: string }>;
  qris_enabled: boolean;
  qris_merchant_name: string;
  qris_nmid: string;
  qris_notes: string;
  has_qris_image: boolean;
  qris_image_url: string | null;
  gateway_enabled: boolean;
  gateway_provider: string;
}

interface AddonPricing {
  branch_monthly: number;
  cashier_monthly: number;
  product_500_monthly: number;
  is_active: boolean;
}

interface EntitlementDetail {
  lifecycle_state: 'trial' | 'active' | 'grace_period' | 'suspended';
  grace_period_days: number;
  grace_until: string | null;
  days_remaining: number | null;
  plan: {
    id: number;
    code: string;
    name: string;
    billing_cycle: string;
    status: string;
    start_date: string | null;
    end_date: string | null;
  } | null;
  quotas: {
    max_branches: number;
    used_branches: number;
    addon_extra_branches: number;
    max_cashiers: number;
    used_cashiers: number;
    addon_extra_cashiers: number;
    max_products: number;
    used_products: number;
    addon_extra_products: number;
  };
  modules: Record<string, boolean>;
}

const MODULE_LABELS: Record<string, string> = {
  pos_sales: 'Kasir POS & Penjualan',
  catalog: 'Master Katalog Produk',
  inventory: 'Stok & Gudang FIFO',
  crm: 'CRM & Loyalitas Pelanggan',
  finance_sak: 'Akuntansi SAK EMKM',
  procurement: 'Pengadaan & PO Supplier',
  omnichannel: 'Webstore & Omnichannel',
  tax: 'Pajak & Pembulatan',
  reporting: 'Executive BI & Ekspor',
};

export const TenantSubscriptionTab: React.FC = () => {
  const [info, setInfo] = useState<EntitlementDetail | null>(null);
  const [plans, setPlans] = useState<AvailablePlan[]>([]);
  const [invoices, setInvoices] = useState<TenantInvoice[]>([]);
  const [payConfig, setPayConfig] = useState<PublicPaymentConfig | null>(null);
  const [addonPricing, setAddonPricing] = useState<AddonPricing>({
    branch_monthly: 50000,
    cashier_monthly: 25000,
    product_500_monthly: 20000,
    is_active: true,
  });
  const [loading, setLoading] = useState(true);
  const [feedback, setFeedback] = useState<string | null>(null);

  // Full-view Upgrade / Renewal Showcase Mode
  const [showShowcase, setShowShowcase] = useState(false);
  const [selectedPlanId, setSelectedPlanId] = useState<number | null>(null);
  const [selectedMonths, setSelectedMonths] = useState<number>(12);
  const [addonBranches, setAddonBranches] = useState(0);
  const [addonCashiers, setAddonCashiers] = useState(0);
  const [addonProductPacks, setAddonProductPacks] = useState(0);
  const [paymentMode, setPaymentMode] = useState<'manual_transfer' | 'qris' | 'payment_gateway'>('manual_transfer');
  const [notes, setNotes] = useState('');
  const [submitting, setSubmitting] = useState(false);

  // Modal Upload Bukti Transfer Manual
  const [payModalInv, setPayModalInv] = useState<TenantInvoice | null>(null);
  const [senderName, setSenderName] = useState('');
  const [senderBank, setSenderBank] = useState('');
  const [proofFile, setProofFile] = useState<File | null>(null);
  const [uploading, setUploading] = useState(false);

  const loadData = async () => {
    setLoading(true);
    try {
      const [entRes, planRes, invRes]: any = await Promise.all([
        apiClient.get('/saas/entitlements'),
        apiClient.get('/saas/subscription-plans'),
        apiClient.get('/saas/invoices'),
      ]);
      const entData = entRes?.data?.lifecycle_state ? entRes.data : entRes?.data?.data;
      const planList: AvailablePlan[] = Array.isArray(planRes?.data) ? planRes.data : (planRes?.data?.data ?? []);
      const invPayload = invRes?.data?.invoices ? invRes.data : invRes?.data?.data;

      if (entData) setInfo(entData);
      setPlans(planList);
      setInvoices(invPayload?.invoices ?? []);
      setPayConfig(invPayload?.payment_config ?? null);
      if (invPayload?.addon_pricing) setAddonPricing(invPayload.addon_pricing);

      if (planList.length > 0 && selectedPlanId === null) {
        const paidPlans = planList.filter((p) => p.price_monthly > 0);
        const defaultPlan = paidPlans[0] ?? planList[0];
        setSelectedPlanId(defaultPlan.id);
        const has12 = defaultPlan.billing_tiers?.some((t) => t.months === 12);
        setSelectedMonths(has12 ? 12 : (defaultPlan.billing_tiers?.[0]?.months ?? 1));
      }
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadData();
  }, []);

  const handleCheckout = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!selectedPlanId) return;
    setSubmitting(true);
    setFeedback(null);
    try {
      const res: any = await apiClient.post('/saas/invoices', {
        subscription_plan_id: selectedPlanId,
        duration_months: selectedMonths,
        payment_mode: paymentMode,
        addon_branches: addonBranches,
        addon_cashiers: addonCashiers,
        addon_product_packs: addonProductPacks,
        notes: notes.trim() || undefined,
      });
      const createdInv = res?.data?.invoice_number ? res.data : res?.data?.data;
      setShowShowcase(false);
      setNotes('');
      await loadData();
      if (createdInv && (createdInv.payment_mode === 'manual_transfer' || createdInv.payment_mode === 'qris')) {
        setPayModalInv(createdInv);
      } else {
        setFeedback('Invoice tagihan berhasil diterbitkan.');
        setTimeout(() => setFeedback(null), 5000);
      }
    } finally {
      setSubmitting(false);
    }
  };

  const handleUploadProof = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!payModalInv || !senderName.trim() || !senderBank.trim()) return;
    setUploading(true);
    try {
      const formData = new FormData();
      formData.append('sender_name', senderName.trim());
      formData.append('sender_bank', senderBank.trim());
      if (proofFile) {
        formData.append('proof', proofFile);
      }
      await apiClient.post(`/saas/invoices/${payModalInv.id}/upload-proof`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });
      setPayModalInv(null);
      setSenderName('');
      setSenderBank('');
      setProofFile(null);
      setFeedback('Konfirmasi transfer berhasil dikirim. Menunggu verifikasi Tim Finance SalamPOS.');
      await loadData();
      setTimeout(() => setFeedback(null), 5000);
    } finally {
      setUploading(false);
    }
  };

  if (loading || !info) {
    return (
      <div className="bg-white rounded-3xl border border-slate-200 p-10 text-center text-xs text-slate-400">
        Memuat informasi paket langganan &amp; kuota toko...
      </div>
    );
  }

  const q = info.quotas;
  const selectablePlans = plans.filter((p) => p.price_monthly > 0 || plans.length === 1);
  const selectedPlan = selectablePlans.find((p) => p.id === selectedPlanId) ?? selectablePlans[0] ?? null;

  // All unique active duration months across plans for the top duration pill bar
  const availableDurations: BillingTier[] = selectedPlan?.billing_tiers?.length
    ? selectedPlan.billing_tiers
    : [{ months: 1, label: '1 Bulan', normal_price: 0, final_price: 0, savings_amount: 0, savings_percent: 0 }];

  const activeTier =
    availableDurations.find((t) => t.months === selectedMonths) ?? availableDurations[0];

  const addonMonthly =
    addonBranches * addonPricing.branch_monthly +
    addonCashiers * addonPricing.cashier_monthly +
    addonProductPacks * addonPricing.product_500_monthly;
  const addonTotal = Math.round(addonMonthly * activeTier.months);
  const grandTotal = Math.round((activeTier?.final_price ?? 0) + addonTotal);

  // Policy 3: Downgrade Warning Check
  const downgradeWarnings: string[] = [];
  if (selectedPlan) {
    const effBranches = selectedPlan.max_branches + addonBranches;
    const effCashiers = selectedPlan.max_cashiers + addonCashiers;
    const effProducts = selectedPlan.max_products > 0 ? selectedPlan.max_products + addonProductPacks * 500 : 0;

    if (effBranches < q.used_branches) {
      downgradeWarnings.push(
        `Toko Anda memiliki ${q.used_branches} cabang aktif, sedangkan pilihan ini hanya memuat ${effBranches} cabang. Tambahkan Add-On +${q.used_branches - effBranches} Cabang atau pilih paket lebih tinggi.`
      );
    }
    if (effCashiers < q.used_cashiers) {
      downgradeWarnings.push(
        `Toko Anda memiliki ${q.used_cashiers} kasir/operator aktif, sedangkan pilihan ini hanya memuat ${effCashiers} kasir. Tambahkan Add-On +${q.used_cashiers - effCashiers} Kasir atau pilih paket lebih tinggi.`
      );
    }
    if (effProducts > 0 && effProducts < q.used_products) {
      downgradeWarnings.push(
        `Katalog Anda memiliki ${q.used_products.toLocaleString('id-ID')} produk, melebihi batas ${effProducts.toLocaleString('id-ID')} produk. Tambahkan Add-On Produk atau pilih paket lebih tinggi.`
      );
    }
  }

  // Policy 2 (Option A): Estimated New End Date
  const isRenewalSamePlan =
    selectedPlan &&
    info.plan?.id === selectedPlan.id &&
    info.lifecycle_state === 'active' &&
    info.plan?.end_date &&
    new Date(info.plan.end_date) > new Date();
  const baseDate = isRenewalSamePlan && info.plan?.end_date ? new Date(info.plan.end_date) : new Date();
  const estimatedEndDate = new Date(baseDate);
  estimatedEndDate.setMonth(estimatedEndDate.getMonth() + (activeTier?.months ?? 1));

  // =========================================================================
  // VIEW B: FULL-VIEW ETALASE PERPANJANGAN & UPGRADE PAKET
  // =========================================================================
  if (showShowcase) {
    return (
      <div className="space-y-6 animate-fade-in">
        {/* Top Bar */}
        <div className="bg-gradient-to-r from-[#115E59] via-[#0F766E] to-[#0D9488] text-white rounded-3xl p-6 shadow-md space-y-3">
          <button
            type="button"
            onClick={() => setShowShowcase(false)}
            className="inline-flex items-center space-x-1.5 text-xs font-bold text-teal-100 hover:text-white cursor-pointer"
          >
            <ArrowLeft className="w-3.5 h-3.5" />
            <span>Kembali ke Ringkasan Langganan</span>
          </button>

          <div className="flex flex-col md:flex-row md:items-end justify-between gap-4">
            <div>
              <h2 className="text-xl sm:text-2xl font-black tracking-tight">
                Kembangkan Sistem Toko Anda Bersama SalamPOS
              </h2>
              <p className="text-xs text-teal-100 mt-1 max-w-2xl">
                Pilih paket yang paling sesuai dengan pertumbuhan cabang &amp; tim kasir Anda. Hemat lebih banyak dengan komitmen jangka panjang.
              </p>
            </div>
            <div className="bg-white/10 border border-white/20 rounded-2xl px-4 py-2.5 text-xs tabular-nums">
              <p className="text-[10px] uppercase tracking-wider text-teal-200 font-bold">Pemakaian Toko Saat Ini</p>
              <p className="font-bold mt-0.5">
                Cabang: {q.used_branches}/{q.max_branches} · Kasir: {q.used_cashiers}/{q.max_cashiers} · Produk:{' '}
                {q.used_products.toLocaleString('id-ID')}/{q.max_products > 0 ? q.max_products.toLocaleString('id-ID') : '∞'}
              </p>
            </div>
          </div>
        </div>

        {/* Duration Anchoring Pill Bar */}
        <div className="bg-white p-4 rounded-2xl border border-slate-200 shadow-xs flex flex-wrap items-center justify-between gap-3">
          <span className="text-xs font-bold text-slate-700">Pilih Periode Berlangganan:</span>
          <div className="flex flex-wrap gap-2">
            {availableDurations.map((tier) => {
              const active = tier.months === activeTier.months;
              return (
                <button
                  key={tier.months}
                  type="button"
                  onClick={() => setSelectedMonths(tier.months)}
                  className={`px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer flex items-center space-x-1.5 ${
                    active
                      ? 'bg-[#0D9488] text-white shadow-xs'
                      : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                  }`}
                >
                  <span>{tier.label}</span>
                  {tier.savings_percent > 0 && (
                    <span
                      className={`px-1.5 py-0.5 rounded-full text-[10px] font-black ${
                        active ? 'bg-teal-300 text-teal-950' : 'bg-emerald-100 text-emerald-800'
                      }`}
                    >
                      Hemat {tier.savings_percent}%
                    </span>
                  )}
                </button>
              );
            })}
          </div>
        </div>

        {/* Pricing Cards Grid */}
        <div className="grid grid-cols-1 md:grid-cols-3 gap-5">
          {selectablePlans.map((plan, idx) => {
            const isSelected = selectedPlan?.id === plan.id;
            const isCurrent = info.plan?.id === plan.id;
            const isRecommended = !isCurrent && idx === Math.min(1, selectablePlans.length - 1);
            const tier =
              plan.billing_tiers?.find((t) => t.months === activeTier.months) ?? plan.billing_tiers?.[0];
            const effectiveMonthly = tier ? Math.round(tier.final_price / tier.months) : plan.price_monthly;

            return (
              <div
                key={plan.id}
                onClick={() => setSelectedPlanId(plan.id)}
                className={`bg-white rounded-3xl border p-6 flex flex-col justify-between transition-all cursor-pointer relative ${
                  isSelected
                    ? 'border-[#0D9488] ring-2 ring-teal-500/25 shadow-lg'
                    : 'border-slate-200 hover:border-teal-300 shadow-xs'
                }`}
              >
                {isRecommended && (
                  <span className="absolute -top-3 left-1/2 -translate-x-1/2 px-3 py-1 bg-[#0D9488] text-white rounded-full text-[10px] font-black uppercase tracking-wider flex items-center space-x-1">
                    <Sparkles className="w-3 h-3" />
                    <span>Rekomendasi Naik Kelas</span>
                  </span>
                )}
                {isCurrent && (
                  <span className="absolute -top-3 right-4 px-2.5 py-1 bg-slate-800 text-white rounded-full text-[10px] font-bold">
                    Paket Saat Ini
                  </span>
                )}

                <div>
                  <h3 className="text-lg font-black text-slate-800">{plan.name}</h3>
                  <p className="text-xs text-slate-500 mt-1 min-h-[32px]">{plan.description}</p>

                  <div className="mt-4 pt-4 border-t border-slate-100 tabular-nums">
                    {tier && tier.savings_amount > 0 && (
                      <p className="text-xs text-slate-400 line-through">
                        Rp {Math.round(tier.normal_price).toLocaleString('id-ID')}
                      </p>
                    )}
                    <div className="flex items-baseline space-x-1">
                      <span className="text-2xl font-black text-slate-900">
                        Rp {Math.round(effectiveMonthly).toLocaleString('id-ID')}
                      </span>
                      <span className="text-xs text-slate-400 font-semibold">/ bulan</span>
                    </div>
                    {tier && tier.months > 1 && (
                      <p className="text-[11px] font-bold text-teal-800 mt-1">
                        Total {tier.label}: Rp {Math.round(tier.final_price).toLocaleString('id-ID')}
                        {tier.savings_amount > 0 && (
                          <span className="ml-1.5 text-emerald-700">
                            (Hemat Rp {Math.round(tier.savings_amount).toLocaleString('id-ID')})
                          </span>
                        )}
                      </p>
                    )}
                  </div>

                  <div className="mt-4 p-3 bg-slate-50 rounded-2xl grid grid-cols-3 gap-2 text-center border border-slate-100 text-xs tabular-nums">
                    <div>
                      <p className="text-[10px] text-slate-400 font-bold uppercase">Cabang</p>
                      <p className="font-black text-slate-800">{plan.max_branches}</p>
                    </div>
                    <div className="border-x border-slate-200">
                      <p className="text-[10px] text-slate-400 font-bold uppercase">Kasir</p>
                      <p className="font-black text-slate-800">{plan.max_cashiers}</p>
                    </div>
                    <div>
                      <p className="text-[10px] text-slate-400 font-bold uppercase">Produk</p>
                      <p className="font-black text-slate-800">
                        {plan.max_products > 0 ? plan.max_products.toLocaleString('id-ID') : '∞'}
                      </p>
                    </div>
                  </div>

                  <ul className="mt-4 space-y-2 text-xs text-slate-600">
                    {plan.module_names.map((m, i) => (
                      <li key={i} className="flex items-start space-x-2">
                        <Check className="w-4 h-4 text-[#0D9488] shrink-0 mt-0.5" />
                        <span>{m}</span>
                      </li>
                    ))}
                  </ul>
                </div>

                <button
                  type="button"
                  onClick={() => setSelectedPlanId(plan.id)}
                  className={`mt-6 w-full py-2.5 rounded-xl text-xs font-bold transition-all cursor-pointer ${
                    isSelected
                      ? 'bg-[#0D9488] text-white shadow-xs'
                      : 'bg-slate-100 text-slate-700 hover:bg-slate-200'
                  }`}
                >
                  {isSelected ? '✓ Paket Dipilih' : isCurrent ? 'Perpanjang Paket Ini' : 'Pilih Paket Ini'}
                </button>
              </div>
            );
          })}
        </div>

        {/* Interactive Add-On Stepper Catalog */}
        <div className="bg-white rounded-3xl border border-slate-200 shadow-xs p-6 space-y-4">
          <div className="flex items-center space-x-2">
            <Zap className="w-4 h-4 text-amber-500" />
            <h3 className="text-sm font-black text-slate-800">Tambahkan Add-On Kuota (Opsional)</h3>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs">
            {[
              {
                label: '+1 Cabang Tambahan',
                price: addonPricing.branch_monthly,
                qty: addonBranches,
                setQty: setAddonBranches,
              },
              {
                label: '+1 Kasir / Operator',
                price: addonPricing.cashier_monthly,
                qty: addonCashiers,
                setQty: setAddonCashiers,
              },
              {
                label: '+500 Produk / SKU',
                price: addonPricing.product_500_monthly,
                qty: addonProductPacks,
                setQty: setAddonProductPacks,
              },
            ].map((item) => (
              <div
                key={item.label}
                className={`p-4 rounded-2xl border flex items-center justify-between transition-all ${
                  item.qty > 0 ? 'bg-teal-50/50 border-teal-400' : 'bg-slate-50 border-slate-200'
                }`}
              >
                <div>
                  <p className="font-bold text-slate-800">{item.label}</p>
                  <p className="text-[11px] font-bold text-teal-700 tabular-nums mt-0.5">
                    Rp {Math.round(item.price).toLocaleString('id-ID')} / bln
                  </p>
                </div>
                <div className="flex items-center space-x-2">
                  <button
                    type="button"
                    onClick={() => item.setQty(Math.max(0, item.qty - 1))}
                    className="w-7 h-7 rounded-lg bg-white border border-slate-300 flex items-center justify-center hover:bg-slate-100 cursor-pointer"
                  >
                    <Minus className="w-3.5 h-3.5" />
                  </button>
                  <span className="w-6 text-center font-black tabular-nums">{item.qty}</span>
                  <button
                    type="button"
                    onClick={() => item.setQty(item.qty + 1)}
                    className="w-7 h-7 rounded-lg bg-[#0D9488] text-white flex items-center justify-center hover:bg-[#0F766E] cursor-pointer"
                  >
                    <Plus className="w-3.5 h-3.5" />
                  </button>
                </div>
              </div>
            ))}
          </div>
        </div>

        {/* Policy 3: Downgrade Warning Alert */}
        {downgradeWarnings.length > 0 && (
          <div className="p-4 bg-amber-50 border border-amber-300 rounded-2xl text-xs text-amber-900 space-y-1.5">
            <div className="flex items-center space-x-2 font-black">
              <AlertTriangle className="w-4 h-4 text-amber-600 shrink-0" />
              <span>Perhatian Penyesuaian Kuota (Downgrade):</span>
            </div>
            <ul className="list-disc pl-6 space-y-1">
              {downgradeWarnings.map((w, i) => (
                <li key={i}>{w}</li>
              ))}
            </ul>
          </div>
        )}

        {/* Sticky Checkout Summary */}
        <form
          onSubmit={handleCheckout}
          className="bg-white rounded-3xl border-2 border-[#0D9488] shadow-md p-6 grid grid-cols-1 lg:grid-cols-12 gap-5 items-center text-xs"
        >
          <div className="lg:col-span-5 space-y-1.5">
            <p className="text-[10px] font-bold uppercase tracking-wider text-teal-700">Ringkasan Pesanan Anda</p>
            <p className="text-base font-black text-slate-900">
              {selectedPlan?.name || '-'} · {activeTier?.label}
            </p>
            {(addonBranches > 0 || addonCashiers > 0 || addonProductPacks > 0) && (
              <p className="text-[11px] text-teal-800 font-semibold">
                Add-On: {addonBranches > 0 ? `+${addonBranches} Cabang ` : ''}
                {addonCashiers > 0 ? `+${addonCashiers} Kasir ` : ''}
                {addonProductPacks > 0 ? `+${addonProductPacks * 500} Produk` : ''}
                {' '}(Rp {addonTotal.toLocaleString('id-ID')})
              </p>
            )}
            <p className="text-[11px] text-slate-500 tabular-nums">
              {isRenewalSamePlan
                ? `Perpanjangan diakumulasi — Aktif s/d: ${estimatedEndDate.toLocaleDateString('id-ID')}`
                : `Upgrade aktif segera setelah lunas — Berlaku s/d: ${estimatedEndDate.toLocaleDateString('id-ID')}`}
            </p>
          </div>

          <div className="lg:col-span-4 space-y-2">
            <div>
              <label className="block text-[10px] font-bold text-slate-500 mb-1">Metode Pembayaran</label>
              <select
                value={paymentMode}
                onChange={(e) => setPaymentMode(e.target.value as any)}
                className="w-full px-3 py-2 border border-slate-200 rounded-xl font-bold bg-slate-50"
              >
                {payConfig?.manual_transfer_enabled !== false && (
                  <option value="manual_transfer">Transfer Bank Manual (Verifikasi Admin)</option>
                )}
                {payConfig?.qris_enabled && (
                  <option value="qris">QRIS (Scan M-Banking &amp; Semua E-Wallet)</option>
                )}
                {payConfig?.gateway_enabled && (
                  <option value="payment_gateway">Otomatis ({payConfig.gateway_provider.toUpperCase()})</option>
                )}
              </select>
            </div>
            <input
              type="text"
              value={notes}
              onChange={(e) => setNotes(e.target.value)}
              placeholder="Catatan tambahan (opsional)"
              className="w-full px-3 py-1.5 border border-slate-200 rounded-xl text-[11px]"
            />
          </div>

          <div className="lg:col-span-3 text-right space-y-2">
            <div className="tabular-nums">
              <p className="text-[10px] uppercase font-bold text-slate-400">Total Pembayaran</p>
              <p className="text-2xl font-black text-teal-900">
                Rp {grandTotal.toLocaleString('id-ID')}
              </p>
            </div>
            <button
              type="submit"
              disabled={submitting || !selectedPlan}
              className="w-full py-3 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl font-black text-xs shadow-sm cursor-pointer disabled:opacity-50"
            >
              {submitting ? 'Menerbitkan Invoice...' : 'Terbitkan Invoice & Bayar'}
            </button>
          </div>
        </form>
      </div>
    );
  }

  // =========================================================================
  // VIEW A: RINGKASAN LANGGANAN & KUOTA (READ-ONLY)
  // =========================================================================
  const stateBadge = () => {
    switch (info.lifecycle_state) {
      case 'active':
        return { label: 'Aktif Berbayar', cls: 'bg-emerald-50 text-emerald-700 border-emerald-200' };
      case 'trial':
        return { label: 'Uji Coba (Trial)', cls: 'bg-teal-50 text-teal-800 border-teal-200' };
      case 'grace_period':
        return { label: 'Masa Tenggang (Grace Period)', cls: 'bg-amber-50 text-amber-800 border-amber-200' };
      default:
        return { label: 'Ditangguhkan', cls: 'bg-rose-50 text-rose-700 border-rose-200' };
    }
  };
  const badge = stateBadge();

  const renderQuotaBar = (label: string, used: number, max: number, extra: number) => {
    const isUnlimited = max <= 0;
    const pct = isUnlimited ? 25 : Math.min(100, Math.round((used / max) * 100));
    const isFull = !isUnlimited && used >= max;
    return (
      <div className="p-4 bg-slate-50 rounded-2xl border border-slate-200 space-y-2">
        <div className="flex items-center justify-between text-xs">
          <span className="font-bold text-slate-700">{label}</span>
          <span className={`font-black tabular-nums ${isFull ? 'text-rose-700' : 'text-slate-900'}`}>
            {used.toLocaleString('id-ID')} / {isUnlimited ? '∞' : max.toLocaleString('id-ID')}
          </span>
        </div>
        <div className="w-full h-2 bg-slate-200 rounded-full overflow-hidden">
          <div className={`h-full rounded-full ${isFull ? 'bg-rose-500' : 'bg-[#0D9488]'}`} style={{ width: `${pct}%` }} />
        </div>
        {extra > 0 && (
          <p className="text-[10px] font-semibold text-teal-700">
            Termasuk Add-On +{extra.toLocaleString('id-ID')} kuota tambahan
          </p>
        )}
      </div>
    );
  };

  return (
    <div className="space-y-6">
      {feedback && (
        <div className="p-3.5 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-2xl text-xs font-bold flex items-center space-x-2">
          <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" />
          <span>{feedback}</span>
        </div>
      )}

      {/* Ringkasan Paket Tersimpan (Read-Only) */}
      <div className="bg-white rounded-3xl border border-slate-200 shadow-xs p-6 space-y-5">
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-slate-100 pb-4">
          <div>
            <div className="flex items-center space-x-2">
              <CreditCard className="w-5 h-5 text-[#0D9488]" />
              <h2 className="text-base font-black text-slate-900">
                {info.plan?.name || 'Paket Standar Toko'}
              </h2>
              <span className={`px-2.5 py-0.5 rounded-full text-[10px] font-bold border ${badge.cls}`}>
                {badge.label}
              </span>
            </div>
            <p className="text-xs text-slate-500 mt-1 flex items-center space-x-2 tabular-nums">
              <Clock className="w-3.5 h-3.5 text-slate-400" />
              <span>
                {info.plan?.end_date
                  ? `Berlaku sampai: ${new Date(info.plan.end_date).toLocaleDateString('id-ID')} (${info.days_remaining ?? 0} hari tersisa · Grace Period ${info.grace_period_days} hari)`
                  : 'Aktif tanpa batas tanggal berakhir'}
              </span>
            </p>
          </div>

          <button
            type="button"
            onClick={() => setShowShowcase(true)}
            className="px-4 py-2.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold flex items-center space-x-1.5 shadow-xs cursor-pointer w-fit"
          >
            <Sparkles className="w-4 h-4" />
            <span>Perpanjang / Upgrade Paket</span>
          </button>
        </div>

        {/* Pemakaian Kuota */}
        <div>
          <h3 className="text-xs font-bold uppercase tracking-wider text-slate-400 mb-3">
            Pemakaian Kuota Paket Saat Ini
          </h3>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
            {renderQuotaBar('Cabang / Outlet', q.used_branches, q.max_branches, q.addon_extra_branches)}
            {renderQuotaBar('Kasir & Operator', q.used_cashiers, q.max_cashiers, q.addon_extra_cashiers)}
            {renderQuotaBar('Produk / SKU', q.used_products, q.max_products, q.addon_extra_products)}
          </div>
        </div>

        {/* Modul Aktif */}
        <div>
          <h3 className="text-xs font-bold uppercase tracking-wider text-slate-400 mb-3">
            Modul Fitur yang Aktif di Toko Anda
          </h3>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5 text-xs">
            {Object.entries(info.modules).map(([code, enabled]) => (
              <div
                key={code}
                className={`px-3 py-2 rounded-xl border flex items-center justify-between ${
                  enabled
                    ? 'bg-teal-50/50 border-teal-200 text-teal-900'
                    : 'bg-slate-50 border-slate-200 text-slate-400'
                }`}
              >
                <span className="font-semibold">{MODULE_LABELS[code] || code}</span>
                <span className={`text-[10px] font-bold ${enabled ? 'text-emerald-700' : 'text-slate-400'}`}>
                  {enabled ? 'Aktif' : 'Terkunci'}
                </span>
              </div>
            ))}
          </div>
        </div>
      </div>

      {/* Daftar Invoice Tagihan Toko */}
      <div className="bg-white rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
        <div className="p-5 border-b border-slate-100">
          <h3 className="text-sm font-black text-slate-900">Tagihan &amp; Riwayat Pembayaran Langganan</h3>
          <p className="text-xs text-slate-500 mt-0.5">
            Daftar invoice perpanjangan atau upgrade paket toko Anda.
          </p>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="bg-slate-50 border-b border-slate-200 text-[11px] font-bold text-slate-500 uppercase">
                <th className="py-3 px-4">No. Invoice</th>
                <th className="py-3 px-4">Paket</th>
                <th className="py-3 px-4 text-right">Total Bayar</th>
                <th className="py-3 px-4 text-center">Status</th>
                <th className="py-3 px-4 text-right">Aksi</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {invoices.length === 0 ? (
                <tr>
                  <td colSpan={5} className="py-6 text-center text-slate-400">
                    Belum ada invoice tagihan.
                  </td>
                </tr>
              ) : (
                invoices.map((inv) => (
                  <tr key={inv.id}>
                    <td className="py-3 px-4 font-mono font-bold text-teal-800">{inv.invoice_number}</td>
                    <td className="py-3 px-4">
                      <p className="font-bold text-slate-800">{inv.plan_name}</p>
                      <p className="text-[10px] text-slate-400">{inv.duration_months} Bulan</p>
                    </td>
                    <td className="py-3 px-4 text-right font-black tabular-nums">
                      Rp {Math.round(inv.total_payable).toLocaleString('id-ID')}
                    </td>
                    <td className="py-3 px-4 text-center">
                      <span
                        className={`px-2.5 py-0.5 rounded-full text-[10px] font-bold border ${
                          inv.status === 'paid'
                            ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                            : inv.status === 'pending_verification'
                            ? 'bg-indigo-50 text-indigo-800 border-indigo-200'
                            : inv.status === 'rejected'
                            ? 'bg-rose-50 text-rose-700 border-rose-200'
                            : 'bg-amber-50 text-amber-800 border-amber-200'
                        }`}
                      >
                        {inv.status === 'paid'
                          ? 'Lunas'
                          : inv.status === 'pending_verification'
                          ? 'Menunggu Verifikasi'
                          : inv.status === 'rejected'
                          ? 'Ditolak'
                          : 'Belum Bayar'}
                      </span>
                    </td>
                    <td className="py-3 px-4 text-right">
                      {(inv.status === 'unpaid' || inv.status === 'rejected') && (
                        <button
                          type="button"
                          onClick={() => setPayModalInv(inv)}
                          className="px-3 py-1.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-[11px] font-bold cursor-pointer"
                        >
                          Bayar / Upload Bukti
                        </button>
                      )}
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      </div>

      {/* Modal Upload Bukti Transfer Manual */}
      {payModalInv && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4">
          <div className="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden border border-slate-200">
            <div className="p-4 border-b border-slate-100 flex items-center justify-between">
              <h3 className="font-bold text-sm text-slate-800">Pembayaran {payModalInv.invoice_number}</h3>
              <button type="button" onClick={() => setPayModalInv(null)} className="p-1 text-slate-400 cursor-pointer">
                <X className="w-4 h-4" />
              </button>
            </div>
            <form onSubmit={handleUploadProof} className="p-5 space-y-4 text-xs">
              {payModalInv.payment_mode === 'qris' ? (
                <div className="p-3.5 bg-teal-50 border border-teal-200 rounded-xl space-y-2.5 text-center">
                  <p className="text-[11px] text-teal-900 font-semibold">
                    Scan Kode QRIS &amp; Bayar Tepat Hingga 3 Digit Terakhir:
                  </p>
                  <p className="text-xl font-black text-teal-950 tabular-nums">
                    Rp {Math.round(payModalInv.total_payable).toLocaleString('id-ID')}
                  </p>
                  <div className="bg-white p-3 rounded-xl border border-teal-100 inline-block mx-auto">
                    <p className="font-bold text-slate-800">{payConfig?.qris_merchant_name || 'SalamPOS Official'}</p>
                    {payConfig?.qris_nmid && (
                      <p className="text-[10px] font-mono text-slate-500 mb-2">NMID: {payConfig.qris_nmid}</p>
                    )}
                    {payConfig?.has_qris_image && payConfig?.qris_image_url ? (
                      <img
                        src={payConfig.qris_image_url}
                        alt="Kode QRIS SalamPOS"
                        className="w-44 h-44 object-contain mx-auto rounded-lg"
                      />
                    ) : (
                      <p className="text-[11px] text-amber-700 py-4 px-2">
                        Gambar QRIS belum diunggah oleh admin platform. Silakan gunakan transfer bank manual jika tersedia.
                      </p>
                    )}
                  </div>
                  {payConfig?.qris_notes && (
                    <p className="text-[10px] text-teal-800">{payConfig.qris_notes}</p>
                  )}
                </div>
              ) : (
                <div className="p-3.5 bg-teal-50 border border-teal-200 rounded-xl space-y-2">
                  <p className="text-[11px] text-teal-900 font-semibold">Transfer Tepat Hingga 3 Digit Terakhir:</p>
                  <p className="text-xl font-black text-teal-950 tabular-nums">
                    Rp {Math.round(payModalInv.total_payable).toLocaleString('id-ID')}
                  </p>
                  {payConfig?.manual_banks?.map((b, i) => (
                    <div key={i} className="text-[11px] text-slate-700 bg-white p-2 rounded-lg border border-teal-100">
                      <strong>{b.bank_name}</strong>: <span className="font-mono font-bold">{b.account_number}</span> (a.n. {b.account_holder})
                    </div>
                  ))}
                </div>
              )}

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block font-bold text-slate-700 mb-1">Nama Pengirim</label>
                  <input
                    type="text"
                    required
                    value={senderName}
                    onChange={(e) => setSenderName(e.target.value)}
                    placeholder="Nama di rekening / akun"
                    className="w-full px-3 py-2 border border-slate-200 rounded-xl"
                  />
                </div>
                <div>
                  <label className="block font-bold text-slate-700 mb-1">
                    {payModalInv.payment_mode === 'qris' ? 'E-Wallet / Bank Pembayar' : 'Bank Pengirim'}
                  </label>
                  <input
                    type="text"
                    required
                    value={senderBank}
                    onChange={(e) => setSenderBank(e.target.value)}
                    placeholder={payModalInv.payment_mode === 'qris' ? 'GoPay / OVO / BCA Mobile' : 'BCA / Mandiri / BRI'}
                    className="w-full px-3 py-2 border border-slate-200 rounded-xl"
                  />
                </div>
              </div>

              <div>
                <label className="block font-bold text-slate-700 mb-1">Unggah Bukti Transfer (JPG/PNG/PDF)</label>
                <label className="flex items-center justify-center space-x-2 p-3 border-2 border-dashed border-slate-300 rounded-xl cursor-pointer hover:border-teal-500">
                  <Upload className="w-4 h-4 text-slate-400" />
                  <span className="text-slate-600 font-semibold">
                    {proofFile ? proofFile.name : 'Pilih file bukti transfer (opsional)'}
                  </span>
                  <input
                    type="file"
                    accept=".jpg,.jpeg,.png,.pdf"
                    onChange={(e) => setProofFile(e.target.files?.[0] || null)}
                    className="hidden"
                  />
                </label>
              </div>

              <div className="flex justify-end space-x-2 pt-2">
                <button
                  type="button"
                  onClick={() => setPayModalInv(null)}
                  className="px-4 py-2 bg-slate-100 text-slate-700 rounded-xl font-bold cursor-pointer"
                >
                  Tutup
                </button>
                <button
                  type="submit"
                  disabled={uploading}
                  className="px-4 py-2 bg-[#0D9488] text-white rounded-xl font-bold cursor-pointer disabled:opacity-50"
                >
                  {uploading ? 'Mengirim...' : 'Kirim Konfirmasi Transfer'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
};
