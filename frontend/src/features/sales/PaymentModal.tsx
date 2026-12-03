import React, { useState, useEffect } from 'react';
import { usePosStore } from '../../stores/usePosStore';
import { getEffectiveTaxConfig } from '../../services/api/storeSettingsService';
import { posService } from '../../services/api/posService';
import { syncService } from '../../services/api/syncService';
import { calculatePointsEarned } from '../../utils/crmSettings';
import { FormattedNumberInput } from '../../components/common/FormattedNumberInput';
import {
  Banknote,
  CreditCard,
  QrCode,
  X,
  CheckCircle2,
  AlertCircle,
  Loader2,
  ArrowRight,
  WifiOff,
} from 'lucide-react';
import { v4 as uuidv4 } from 'uuid';

type PaymentType = 'cash' | 'transfer' | 'qris' | 'tempo';

export const PaymentModal: React.FC = () => {
  const {
    isPaymentModalOpen,
    setIsPaymentModalOpen,
    setIsReceiptModalOpen,
    cart,
    clearCart,
    setLastSale,
    activeShift,
    activeBranchId,
    getSubtotal,
    getTierDiscountAmount,
    getTaxAmount,
    getRoundingAmount,
    getGrandTotal,
    disableRounding,
    orderType,
    selectedTable,
    setSelectedTable,
    customerId,
    customerName,
    customerPhone,
    customerTier,
    customerPoints,
    recipientId,
    recipientName,
    recipientPhone,
    recipientNotes,
    recipientMode,
    orderNote,
    redeemedPoints,
    pointsDiscount,
  } = usePosStore();

  const [paymentMode, setPaymentMode] = useState<'single' | 'split'>('single');
  const [selectedMethod, setSelectedMethod] = useState<PaymentType>('cash');
  const [tenderAmount, setTenderAmount] = useState<number>(0);

  // Split Payment States
  const [splitMethod1, setSplitMethod1] = useState<PaymentType>('cash');
  const [splitAmount1, setSplitAmount1] = useState<number>(0);
  const [splitMethod2, setSplitMethod2] = useState<PaymentType>('qris');
  const [splitAmount2, setSplitAmount2] = useState<number>(0);

  const [isSubmitting, setIsSubmitting] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const grandTotal = getGrandTotal();

  // Reset tender & mode saat modal dibuka (nominal tunai kosong agar kasir mudah mengetik)
  useEffect(() => {
    if (isPaymentModalOpen) {
      setTenderAmount(0);
      setSelectedMethod('cash');
      setPaymentMode('single');
      setErrorMessage(null);
    }
  }, [isPaymentModalOpen]);

  if (!isPaymentModalOpen) return null;

  // Inisialisasi default split amounts saat beralih ke mode split
  const handleToggleSplit = (mode: 'single' | 'split') => {
    setPaymentMode(mode);
    if (mode === 'split') {
      const half = Math.floor(grandTotal / 2);
      setSplitAmount1(half);
      setSplitAmount2(grandTotal - half);
    }
  };

  const getMethodId = (type: PaymentType) => {
    return type === 'cash' ? 1 : type === 'transfer' ? 2 : type === 'qris' ? 3 : 4;
  };

  // Kalkulasi Single vs Split
  const totalPaid = paymentMode === 'single' ? tenderAmount : splitAmount1 + splitAmount2;
  const changeAmount = Math.max(0, totalPaid - grandTotal);
  const isExactOrMore = totalPaid >= grandTotal;

  const handleQuickCash = (amount: number) => {
    if (paymentMode === 'single') {
      setTenderAmount((prev) => prev + amount);
    } else {
      setSplitAmount1((prev) => prev + amount);
      setSplitAmount2(Math.max(0, grandTotal - (splitAmount1 + amount)));
    }
  };

  const handleExactCash = () => {
    if (paymentMode === 'single') {
      setTenderAmount(grandTotal);
    } else {
      setSplitAmount1(grandTotal - splitAmount2);
    }
  };

  const handleProcessPayment = async () => {
    if (recipientMode === 'required' && !recipientName.trim()) {
      setErrorMessage('Penerima barang wajib dipilih atau diisi sebelum menyelesaikan transaksi.');
      return;
    }

    const usesTempo =
      (paymentMode === 'single' && selectedMethod === 'tempo') ||
      (paymentMode === 'split' && (splitMethod1 === 'tempo' || splitMethod2 === 'tempo'));

    if (usesTempo && !customerId) {
      setErrorMessage('Pembayaran Tempo wajib memilih Pelanggan / Reseller terdaftar terlebih dahulu.');
      return;
    }

    if (paymentMode === 'single' && selectedMethod === 'cash' && tenderAmount < grandTotal) {
      setErrorMessage('Nominal uang tunai kurang dari total belanja.');
      return;
    }

    if (paymentMode === 'split' && splitAmount1 + splitAmount2 < grandTotal) {
      setErrorMessage('Total kombinasi pembayaran split masih kurang dari total belanja.');
      return;
    }

    setIsSubmitting(true);
    setErrorMessage(null);

    const offlineSaleId = uuidv4();
    const paymentsList =
      paymentMode === 'single'
        ? [
            {
              payment_method_id: getMethodId(selectedMethod),
              tender_amount: selectedMethod === 'cash' ? tenderAmount : grandTotal,
              is_tempo: selectedMethod === 'tempo',
            },
          ]
        : [
            {
              payment_method_id: getMethodId(splitMethod1),
              tender_amount: splitAmount1,
              is_tempo: splitMethod1 === 'tempo',
            },
            {
              payment_method_id: getMethodId(splitMethod2),
              tender_amount: splitAmount2,
              is_tempo: splitMethod2 === 'tempo',
            },
          ];

    const tierDiscount = getTierDiscountAmount();
    const cartSubtotal = Math.max(1, getSubtotal());

    const payload = {
      offline_sale_id: offlineSaleId,
      branch_id: activeBranchId || 1,
      warehouse_id: 1,
      cashier_shift_id: activeShift ? activeShift.id : undefined,
      customer_id: customerId || undefined,
      recipient_id: recipientMode !== 'off' ? recipientId || undefined : undefined,
      recipient_name: recipientMode !== 'off' ? recipientName || undefined : undefined,
      recipient_phone: recipientMode !== 'off' ? recipientPhone || undefined : undefined,
      recipient_notes: recipientMode !== 'off' ? recipientNotes || undefined : undefined,
      redeem_points: redeemedPoints > 0 ? redeemedPoints : undefined,
      order_type: orderType || 'pos',
      disable_rounding: disableRounding,
      table_id: selectedTable ? selectedTable.id : undefined,
      table_number: selectedTable ? selectedTable.table_number : undefined,
      items: cart.map((item) => ({
        product_variant_id: item.product_variant_id,
        quantity: item.quantity * (item.conversion_factor || 1),
        unit_price: Math.round(item.unit_price / (item.conversion_factor || 1)),
        discount_amount:
          item.discount_amount +
          (tierDiscount > 0 ? Math.round((tierDiscount * item.subtotal) / cartSubtotal) : 0),
      })),
      payments: paymentsList,
      notes: [
        selectedTable
          ? `Dine-In ${selectedTable.table_number} (${selectedTable.section}) - Tamu: ${customerName}`
          : paymentMode === 'single'
          ? `Transaksi POS - Metode: ${selectedMethod.toUpperCase()}`
          : `Transaksi POS - Split Payment (${splitMethod1.toUpperCase()} + ${splitMethod2.toUpperCase()})`,
        recipientName && recipientMode !== 'off'
          ? `Penerima: ${recipientName}${recipientPhone ? ` (${recipientPhone})` : ''}${recipientNotes ? ` - ${recipientNotes}` : ''}`
          : '',
        orderNote ? `Catatan: ${orderNote}` : '',
      ]
        .filter(Boolean)
        .join(' | '),
    };

    try {
      let invoiceNumber = `INV-${Date.now().toString().slice(-6)}`;
      let saleDate = new Date().toISOString();
      let receivableInfo: any = null;

      if (window.navigator.onLine) {
        try {
          const sale = await posService.checkout(payload);
          invoiceNumber = sale.invoice_number;
          saleDate = sale.sale_date || saleDate;
          if (sale?.receivable) {
            receivableInfo = sale.receivable;
          }
        } catch (onlineErr: any) {
          // Hanya jika murni kesalahan koneksi jaringan (bukan penolakan validasi server)
          const isNetworkFailure = !onlineErr.response || onlineErr.code === 'ERR_NETWORK' || !window.navigator.onLine;
          if (isNetworkFailure) {
            console.warn('[PaymentModal] Jaringan offline/terputus, menyimpan transaksi ke antrean lokal:', onlineErr);
            await syncService.queueOfflineSale(offlineSaleId, payload);
            invoiceNumber = `OFF-${offlineSaleId.slice(0, 8).toUpperCase()}`;
          } else {
            // Error dari server (misalnya: validasi gagal, shift belum buka, stok tidak cukup)
            const serverMsg = onlineErr.response?.data?.message || onlineErr.message || 'Transaksi checkout ditolak oleh server.';
            throw new Error(serverMsg);
          }
        }
      } else {
        await syncService.queueOfflineSale(offlineSaleId, payload);
        invoiceNumber = `OFF-${offlineSaleId.slice(0, 8).toUpperCase()}`;
      }

      const actualPaidAmount =
        paymentMode === 'single'
          ? selectedMethod === 'tempo'
            ? 0
            : selectedMethod === 'cash'
            ? tenderAmount
            : grandTotal
          : (splitMethod1 === 'tempo' ? 0 : splitAmount1) +
            (splitMethod2 === 'tempo' ? 0 : splitAmount2);
      const actualChangeAmount = Math.max(0, actualPaidAmount - grandTotal);
      const tempoDebtAmount = usesTempo ? Math.max(0, grandTotal - actualPaidAmount) : 0;

      // Simpan data sale untuk cetak struk
      setLastSale({
        invoice_number: invoiceNumber,
        sale_date: saleDate,
        items: cart,
        subtotal: getSubtotal(),
        tax: getTaxAmount(),
        tax_enabled: getEffectiveTaxConfig().taxEnabled,
        tax_label: getEffectiveTaxConfig().taxLabel,
        rounding: getRoundingAmount(),
        rounding_label: getEffectiveTaxConfig().roundingLabel,
        grand_total: grandTotal,
        paid_amount: actualPaidAmount,
        change_amount: actualChangeAmount,
        is_tempo: usesTempo,
        tempo_debt_amount: tempoDebtAmount,
        receivable: receivableInfo,
        recipient_name: recipientMode !== 'off' ? recipientName || undefined : undefined,
        recipient_phone: recipientMode !== 'off' ? recipientPhone || undefined : undefined,
        recipient_notes: recipientMode !== 'off' ? recipientNotes || undefined : undefined,
        order_note: orderNote || undefined,
        payment_method:
          paymentMode === 'single'
            ? selectedMethod.toUpperCase()
            : `SPLIT (${splitMethod1.toUpperCase()} Rp ${splitAmount1.toLocaleString('id-ID')} + ${splitMethod2.toUpperCase()} Rp ${splitAmount2.toLocaleString('id-ID')})`,
        cashier_name: 'Budi Santoso',
        customer_name: customerName,
        customer_phone: customerPhone || undefined,
        order_type: orderType,
        table_number: selectedTable ? selectedTable.table_number : undefined,
      });

      if (selectedTable) {
        setSelectedTable(null);
      }
      clearCart();
      setIsPaymentModalOpen(false);
      setIsReceiptModalOpen(true);
    } catch (err: any) {
      setErrorMessage(err.message || 'Gagal memproses pembayaran transaksi.');
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in">
      <div className="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden flex flex-col max-h-[90vh]">
        {/* Modal Header */}
        <div className="px-6 py-4 border-b border-slate-100 flex items-center justify-between bg-slate-50">
          <div>
            <h3 className="text-base font-extrabold text-slate-800">Pembayaran Kasir POS</h3>
            <p className="text-xs text-slate-500">Pilih metode bayar tunggal atau kombinasi (Split)</p>
          </div>
          <button
            onClick={() => setIsPaymentModalOpen(false)}
            className="w-8 h-8 rounded-full hover:bg-slate-200 text-slate-400 hover:text-slate-600 flex items-center justify-center transition-colors cursor-pointer"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        {/* Modal Body */}
        <div className="p-6 overflow-y-auto space-y-5">
          {/* Total Tagihan Banner */}
          <div className="bg-teal-50 border border-teal-200 rounded-2xl p-4 flex items-center justify-between">
            <div>
              <p className="text-xs font-semibold text-teal-800 uppercase tracking-wider">
                Total Tagihan Belanja
              </p>
              <h2 className="text-2xl font-black text-teal-900 mt-0.5">
                Rp {grandTotal.toLocaleString('id-ID')}
              </h2>
            </div>
            {!window.navigator.onLine && (
              <span className="flex items-center space-x-1 text-[11px] font-bold bg-amber-100 text-amber-800 px-2.5 py-1 rounded-full border border-amber-300">
                <WifiOff className="w-3.5 h-3.5" />
                <span>Mode Offline</span>
              </span>
            )}
          </div>

          {/* Mode Switcher: Single vs Split Payment */}
          <div className="flex bg-slate-100 p-1 rounded-2xl border border-slate-200">
            <button
              type="button"
              onClick={() => handleToggleSplit('single')}
              className={`flex-1 py-2 text-xs font-bold rounded-xl transition-all cursor-pointer ${
                paymentMode === 'single'
                  ? 'bg-white text-teal-900 shadow-xs'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              1 Metode Bayar
            </button>
            <button
              type="button"
              onClick={() => handleToggleSplit('split')}
              className={`flex-1 py-2 text-xs font-bold rounded-xl transition-all cursor-pointer flex items-center justify-center space-x-1.5 ${
                paymentMode === 'split'
                  ? 'bg-teal-600 text-white shadow-xs'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              <span>Split Payment (2 Metode)</span>
            </button>
          </div>

          {errorMessage && (
            <div className="p-3 bg-rose-50 border border-rose-200 rounded-xl flex items-center space-x-2 text-xs text-rose-700 animate-shake">
              <AlertCircle className="w-4 h-4 text-rose-500 shrink-0" />
              <span>{errorMessage}</span>
            </div>
          )}

          {/* 1. SINGLE PAYMENT MODE */}
          {paymentMode === 'single' ? (
            <div className="space-y-4">
              <div>
                <label className="text-xs font-bold text-slate-600 uppercase tracking-wider block mb-2">
                  Pilih Metode Pembayaran:
                </label>
                <div className="grid grid-cols-3 gap-2.5">
                  <button
                    type="button"
                    onClick={() => {
                      setSelectedMethod('cash');
                      setTenderAmount(0);
                    }}
                    className={`p-3 rounded-xl border flex flex-col items-center justify-center space-y-1.5 transition-all cursor-pointer ${
                      selectedMethod === 'cash'
                        ? 'border-teal-600 bg-teal-50 text-teal-800 font-bold shadow-xs'
                        : 'border-slate-200 hover:border-slate-300 text-slate-600'
                    }`}
                  >
                    <Banknote className="w-5 h-5 text-teal-600" />
                    <span className="text-xs">Uang Tunai</span>
                  </button>

                  <button
                    type="button"
                    onClick={() => {
                      setSelectedMethod('transfer');
                      setTenderAmount(grandTotal);
                    }}
                    className={`p-3 rounded-xl border flex flex-col items-center justify-center space-y-1.5 transition-all cursor-pointer ${
                      selectedMethod === 'transfer'
                        ? 'border-teal-600 bg-teal-50 text-teal-800 font-bold shadow-xs'
                        : 'border-slate-200 hover:border-slate-300 text-slate-600'
                    }`}
                  >
                    <CreditCard className="w-5 h-5 text-blue-600" />
                    <span className="text-xs">Transfer Bank</span>
                  </button>

                  <button
                    type="button"
                    onClick={() => {
                      setSelectedMethod('qris');
                      setTenderAmount(grandTotal);
                    }}
                    className={`p-3 rounded-xl border flex flex-col items-center justify-center space-y-1.5 transition-all cursor-pointer ${
                      selectedMethod === 'qris'
                        ? 'border-teal-600 bg-teal-50 text-teal-800 font-bold shadow-xs'
                        : 'border-slate-200 hover:border-slate-300 text-slate-600'
                    }`}
                  >
                    <QrCode className="w-5 h-5 text-purple-600" />
                    <span className="text-xs">QRIS Instan</span>
                  </button>
                </div>
              </div>

              {selectedMethod === 'cash' && (
                <div className="space-y-4">
                  <div>
                    <label className="text-xs font-semibold text-slate-700 block mb-1">
                      Nominal Uang Diterima (Rp)
                    </label>
                    <div className="relative">
                      <span className="absolute inset-y-0 left-0 pl-3.5 flex items-center text-slate-400 font-semibold text-sm">
                        Rp
                      </span>
                      <FormattedNumberInput
                        value={tenderAmount}
                        onChange={(val) => setTenderAmount(val)}
                        min={0}
                        placeholder="0"
                        className="w-full pl-10 pr-4 py-2.5 bg-slate-50 border border-slate-300 rounded-xl text-lg font-bold text-slate-800 focus:outline-none focus:ring-2 focus:ring-teal-500 focus:bg-white"
                        autoFocus
                      />
                    </div>
                  </div>

                  {/* Quick Cash Buttons */}
                  <div className="grid grid-cols-5 gap-1.5">
                    <button
                      type="button"
                      onClick={handleExactCash}
                      className="py-3 px-1.5 bg-slate-100 hover:bg-slate-200 active:bg-slate-300 text-slate-800 rounded-xl text-[11px] font-black transition-colors cursor-pointer min-h-[44px] flex items-center justify-center border border-slate-200 whitespace-nowrap"
                    >
                      Uang Pas
                    </button>
                    <button
                      type="button"
                      onClick={() => handleQuickCash(10000)}
                      className="py-3 px-1.5 bg-slate-100 hover:bg-slate-200 active:bg-slate-300 text-slate-800 rounded-xl text-[11px] font-black transition-colors cursor-pointer min-h-[44px] flex items-center justify-center border border-slate-200 tabular-nums whitespace-nowrap"
                    >
                      +10.000
                    </button>
                    <button
                      type="button"
                      onClick={() => handleQuickCash(20000)}
                      className="py-3 px-1.5 bg-slate-100 hover:bg-slate-200 active:bg-slate-300 text-slate-800 rounded-xl text-[11px] font-black transition-colors cursor-pointer min-h-[44px] flex items-center justify-center border border-slate-200 tabular-nums whitespace-nowrap"
                    >
                      +20.000
                    </button>
                    <button
                      type="button"
                      onClick={() => handleQuickCash(50000)}
                      className="py-3 px-1.5 bg-slate-100 hover:bg-slate-200 active:bg-slate-300 text-slate-800 rounded-xl text-[11px] font-black transition-colors cursor-pointer min-h-[44px] flex items-center justify-center border border-slate-200 tabular-nums whitespace-nowrap"
                    >
                      +50.000
                    </button>
                    <button
                      type="button"
                      onClick={() => handleQuickCash(100000)}
                      className="py-3 px-1.5 bg-slate-100 hover:bg-slate-200 active:bg-slate-300 text-slate-800 rounded-xl text-[11px] font-black transition-colors cursor-pointer min-h-[44px] flex items-center justify-center border border-slate-200 tabular-nums whitespace-nowrap"
                    >
                      +100.000
                    </button>
                  </div>
                </div>
              )}
            </div>
          ) : (
            /* 2. SPLIT PAYMENT MODE */
            <div className="space-y-4">
              <div className="p-3 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-900">
                <p className="font-bold">Mode Split Payment Aktif</p>
                <p className="mt-0.5 text-[11px] text-amber-800">
                  Kombinasikan dua metode bayar (misal: Tunai + QRIS atau Tunai + Transfer).
                </p>
              </div>

              {/* Bagian Pembayaran 1 */}
              <div className="p-4 bg-slate-50 border border-slate-200 rounded-2xl space-y-3">
                <div className="flex items-center justify-between">
                  <span className="text-xs font-black text-slate-700 uppercase tracking-wide">
                    1. Pembayaran Pertama
                  </span>
                  <select
                    value={splitMethod1}
                    onChange={(e) => setSplitMethod1(e.target.value as PaymentType)}
                    className="px-2.5 py-1 bg-white border border-slate-300 rounded-lg text-xs font-bold text-slate-800 focus:outline-none focus:ring-1 focus:ring-teal-500"
                  >
                    <option value="cash">Uang Tunai</option>
                    <option value="transfer">Transfer Bank BCA</option>
                    <option value="qris">QRIS Instan</option>
                  </select>
                </div>

                <div className="relative">
                  <span className="absolute inset-y-0 left-0 pl-3 flex items-center text-slate-400 font-bold text-xs">
                    Rp
                  </span>
                  <FormattedNumberInput
                    value={splitAmount1}
                    onChange={(val) => {
                      setSplitAmount1(val);
                      setSplitAmount2(Math.max(0, grandTotal - val));
                    }}
                    min={0}
                    placeholder="0"
                    className="w-full pl-9 pr-3 py-2 bg-white border border-slate-300 rounded-xl text-sm font-bold text-slate-900 focus:ring-2 focus:ring-teal-500 outline-none"
                  />
                </div>
              </div>

              {/* Bagian Pembayaran 2 */}
              <div className="p-4 bg-slate-50 border border-slate-200 rounded-2xl space-y-3">
                <div className="flex items-center justify-between">
                  <span className="text-xs font-black text-slate-700 uppercase tracking-wide">
                    2. Pembayaran Kedua
                  </span>
                  <select
                    value={splitMethod2}
                    onChange={(e) => setSplitMethod2(e.target.value as PaymentType)}
                    className="px-2.5 py-1 bg-white border border-slate-300 rounded-lg text-xs font-bold text-slate-800 focus:outline-none focus:ring-1 focus:ring-teal-500"
                  >
                    <option value="qris">QRIS Instan</option>
                    <option value="transfer">Transfer Bank BCA</option>
                    <option value="cash">Uang Tunai</option>
                    <option value="tempo">Tempo / Nota Piutang</option>
                  </select>
                </div>

                <div className="relative">
                  <span className="absolute inset-y-0 left-0 pl-3 flex items-center text-slate-400 font-bold text-xs">
                    Rp
                  </span>
                  <FormattedNumberInput
                    value={splitAmount2}
                    onChange={(val) => setSplitAmount2(val)}
                    min={0}
                    placeholder="0"
                    className="w-full pl-9 pr-3 py-2 bg-white border border-slate-300 rounded-xl text-sm font-bold text-slate-900 focus:ring-2 focus:ring-teal-500 outline-none"
                  />
                </div>
              </div>

              {/* Quick Split Buttons */}
              <div className="flex gap-2 text-xs">
                <button
                  type="button"
                  onClick={() => {
                    const half = Math.floor(grandTotal / 2);
                    setSplitAmount1(half);
                    setSplitAmount2(grandTotal - half);
                  }}
                  className="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-lg transition-colors cursor-pointer"
                >
                  Bagi Dua Rata (50:50)
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setSplitAmount1(grandTotal - splitAmount2);
                  }}
                  className="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-lg transition-colors cursor-pointer"
                >
                  Genapkan Sisa
                </button>
              </div>
            </div>
          )}

          {/* Status Kembalian & Selisih Box */}
          <div
            className={`p-3.5 rounded-2xl border flex items-center justify-between ${
              isExactOrMore
                ? 'bg-teal-50/70 border-teal-200 text-teal-900'
                : 'bg-rose-50/70 border-rose-200 text-rose-900'
            }`}
          >
            <div className="flex items-center space-x-2">
              <CheckCircle2
                className={`w-4 h-4 ${isExactOrMore ? 'text-teal-600' : 'text-rose-500'}`}
              />
              <span className="text-xs font-bold">
                {isExactOrMore ? 'Kembalian Pelanggan' : 'Uang Kurang'}
              </span>
            </div>
            <span className="text-base font-black">
              Rp {Math.abs(changeAmount).toLocaleString('id-ID')}
            </span>
          </div>
        </div>

        {/* Modal Footer */}
        <div className="p-4 bg-slate-50 border-t border-slate-100 flex items-center justify-end space-x-3">
          <button
            type="button"
            onClick={() => setIsPaymentModalOpen(false)}
            className="px-4 py-2 border border-slate-300 text-slate-700 hover:bg-slate-100 rounded-xl text-xs font-semibold transition-colors cursor-pointer"
          >
            Batal
          </button>

          <button
            type="button"
            onClick={handleProcessPayment}
            disabled={isSubmitting || !isExactOrMore}
            className="px-5 py-2.5 bg-teal-600 hover:bg-teal-700 disabled:opacity-50 text-white rounded-xl text-xs font-bold shadow-md shadow-teal-600/20 flex items-center space-x-2 transition-all cursor-pointer"
          >
            {isSubmitting ? (
              <>
                <Loader2 className="w-4 h-4 animate-spin" />
                <span>Memproses...</span>
              </>
            ) : (
              <>
                <span>Selesaikan Transaksi & Cetak</span>
                <ArrowRight className="w-4 h-4" />
              </>
            )}
          </button>
        </div>
      </div>
    </div>
  );
};
