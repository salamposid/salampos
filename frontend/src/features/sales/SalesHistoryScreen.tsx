import React, { useState, useEffect } from 'react';
import { FormattedNumberInput } from '../../components/common/FormattedNumberInput';
import {
  Receipt,
  Search,
  Filter,
  Calendar,
  CreditCard,
  Printer,
  Share2,
  RotateCcw,
  Eye,
  CheckCircle2,
  XCircle,
  Clock,
  ChevronRight,
  TrendingUp,
  X,
  FileSpreadsheet,
  Download,
  AlertCircle,
  Copy,
  Check,
  Undo2,
  ArrowRight,
  FileText,
} from 'lucide-react';
import { apiClient } from '../../services/api/apiClient';
import { posService } from '../../services/api/posService';
import { useExperience } from '../../hooks/useExperience';
import { usePosStore } from '../../stores/usePosStore';
import { getCachedStoreSettings, getEffectiveStoreInfo, getEffectiveTaxConfig, storeSettingsService, type StoreBranch } from '../../services/api/storeSettingsService';
import { getEffectiveRecipientMode } from '../../utils/crmSettings';
import { getUserStorageKey } from '../../utils/ecosystem';
import { normalizeUserRole } from '../../utils/navigation';
import {
  generateReceiptImageBlob,
  formatWhatsAppReceiptText,
  extractCleanOrderNote,
  type ReceiptImagePayload,
} from '../../utils/receiptImageGenerator';
import { openDownloadableInvoiceA4 } from '../../utils/invoiceGenerator';
import { escapeHtml } from '../../utils/htmlEscape';
import { ExportReportModal } from '../reporting/ExportReportModal';

interface SaleHistoryItem {
  id: number;
  invoice_number: string;
  created_at: string;
  sale_date_iso?: string;
  customer_name: string;
  recipient_name?: string;
  recipient_phone?: string;
  recipient_notes?: string;
  order_note?: string;
  order_type?: string;
  user_id?: number;
  cashier_name: string;
  branch_id?: number;
  branch_name?: string;
  payment_method: string;
  payment_status: 'paid' | 'unpaid' | 'partially_paid' | 'refunded' | 'cancelled' | 'pending';
  subtotal: number;
  discount_amount: number;
  tax_amount: number;
  rounding_amount?: number;
  grand_total: number;
  paid_amount: number;
  change_amount: number;
  receipt_snapshot?: {
    store_name?: string;
    branch_name?: string;
    store_address?: string;
    store_phone?: string;
    slogan?: string;
    receipt_footer?: string;
    logo_path?: string | null;
    template_type?: string;
  } | null;
  receivable?: {
    receivable_number?: string;
    issue_date?: string;
    due_date?: string;
    remaining_amount?: number;
    status?: string;
  } | null;
  items: {
    id: number;
    product_name: string;
    variant_name?: string;
    quantity: number;
    unit_price: number;
    subtotal: number;
    note?: string;
  }[];
}

const toLocalDateStr = (d: Date): string => {
  const year = d.getFullYear();
  const month = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
};

export const SalesHistoryScreen: React.FC = () => {
  const { mode: experienceMode, hasFeature } = useExperience();
  const isSimpleMode = experienceMode === 'simple';
  const canWhatsappReceipt = hasFeature('pos.whatsapp_receipt');
  const activeBranchId = usePosStore((s) => s.activeBranchId);

  const currentUserRole = (() => {
    try {
      const raw = localStorage.getItem(getUserStorageKey());
      const parsed = raw ? JSON.parse(raw) : null;
      return normalizeUserRole(parsed?.role, parsed?.email);
    } catch {
      return 'cashier' as const;
    }
  })();
  const isSupervisorOrAbove = ['owner', 'admin', 'supervisor', 'super_admin'].includes(currentUserRole);
  const isOwnerOrSuperAdmin = currentUserRole === 'owner' || currentUserRole === 'super_admin';

  const [branches, setBranches] = useState<StoreBranch[]>(() => getCachedStoreSettings()?.branches || []);
  const [branchFilter, setBranchFilter] = useState<string>(() =>
    isOwnerOrSuperAdmin ? 'all' : activeBranchId > 0 ? String(activeBranchId) : 'all'
  );
  const [cashierFilter, setCashierFilter] = useState<string>('all');
  const [cashierOptions, setCashierOptions] = useState<Array<{ id: number; name: string }>>([]);

  const [activeTab, setActiveTab] = useState<'sales' | 'returns'>('sales');
  const [sales, setSales] = useState<SaleHistoryItem[]>([]);
  const [returnsList, setReturnsList] = useState<any[]>([]);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [datePreset, setDatePreset] = useState<'all' | 'today' | 'last7' | 'custom'>('all');
  const [startDate, setStartDate] = useState('');
  const [endDate, setEndDate] = useState('');
  const [paymentFilter, setPaymentFilter] = useState<string>('all');
  const [statusFilter, setStatusFilter] = useState<string>('all');
  const [selectedSale, setSelectedSale] = useState<SaleHistoryItem | null>(null);
  const [isDetailOpen, setIsDetailOpen] = useState(false);
  const [isLoading, setIsLoading] = useState(false);
  const [copiedInvoice, setCopiedInvoice] = useState<string | null>(null);
  const [notification, setNotification] = useState<string | null>(null);

  // Return Modal State
  const [isReturnModalOpen, setIsReturnModalOpen] = useState(false);
  const [isExportModalOpen, setIsExportModalOpen] = useState(false);
  const [returnLookupData, setReturnLookupData] = useState<any | null>(null);
  const [returnQuantities, setReturnQuantities] = useState<{ [saleItemId: number]: number }>({});
  const [returnReasons, setReturnReasons] = useState<{ [saleItemId: number]: string }>({});
  const [refundMethod, setRefundMethod] = useState<'cash' | 'bank_transfer' | 'store_credit'>('cash');
  const [generalReason, setGeneralReason] = useState<string>('Barang cacat / komplain pelanggan');
  const [isSubmittingReturn, setIsSubmittingReturn] = useState(false);

  useEffect(() => {
    if (isSimpleMode && activeTab === 'returns') {
      setActiveTab('sales');
    }
  }, [isSimpleMode, activeTab]);

  useEffect(() => {
    storeSettingsService
      .getAll()
      .then((res) => {
        if (Array.isArray(res?.branches)) {
          setBranches(res.branches);
        }
        if (isSupervisorOrAbove && Array.isArray(res?.employees)) {
          const opts = res.employees
            .filter((emp: any) => emp && emp.id && emp.name)
            .map((emp: any) => ({ id: Number(emp.id), name: String(emp.name) }));
          setCashierOptions((prev) => {
            const map = new Map<number, string>(prev.map((c) => [c.id, c.name]));
            opts.forEach((o: { id: number; name: string }) => map.set(o.id, o.name));
            return Array.from(map.entries()).map(([id, name]) => ({ id, name }));
          });
        }
      })
      .catch(() => {});
  }, [isSupervisorOrAbove]);

  const loadSales = async (searchTerm?: string) => {
    setLoadError(null);

    const params: Record<string, string> = {};
    if (branchFilter === 'all') {
      params.branch_id = 'all';
    } else if (branchFilter && Number(branchFilter) > 0) {
      params.branch_id = branchFilter;
    } else if (activeBranchId && activeBranchId > 0) {
      params.branch_id = String(activeBranchId);
    }
    if (isSupervisorOrAbove && cashierFilter !== 'all' && Number(cashierFilter) > 0) {
      params.cashier_id = cashierFilter;
    }
    if (searchTerm && searchTerm.trim() !== '') {
      params.search = searchTerm.trim();
    }

    if (datePreset === 'today') {
      const today = toLocalDateStr(new Date());
      params.start_date = today;
      params.end_date = today;
    } else if (datePreset === 'last7') {
      const end = new Date();
      const start = new Date(end.getFullYear(), end.getMonth(), end.getDate() - 6);
      params.start_date = toLocalDateStr(start);
      params.end_date = toLocalDateStr(end);
    } else if (datePreset === 'custom') {
      if (startDate && endDate && startDate > endDate) {
        setLoadError('Tanggal mulai tidak boleh lebih besar daripada tanggal akhir.');
        return;
      }
      if (startDate) params.start_date = startDate;
      if (endDate) params.end_date = endDate;
    }

    setIsLoading(true);
    try {
      // 1. Ambil riwayat penjualan dari API backend
      const res: any = await apiClient.get('/pos/history', { params });
      const rawList = Array.isArray(res?.data?.data)
        ? res.data.data
        : Array.isArray(res?.data)
        ? res.data
        : Array.isArray(res)
        ? res
        : [];

      const mapped: SaleHistoryItem[] = rawList.map((s: any) => ({
        id: s.id,
        invoice_number: s.invoice_number || `INV-${s.id}`,
        created_at: s.created_at
          ? new Date(s.created_at).toLocaleString('id-ID')
          : new Date().toLocaleString('id-ID'),
        sale_date_iso: s.sale_date || s.created_at || new Date().toISOString(),
        customer_name: s.customer?.name || 'Pelanggan Umum',
        recipient_name: s.recipient_name || undefined,
        recipient_phone: s.recipient?.phone || undefined,
        recipient_notes: s.recipient?.notes || undefined,
        order_note: extractCleanOrderNote(s.notes) || undefined,
        order_type: s.order_type || undefined,
        user_id: s.user_id ? Number(s.user_id) : undefined,
        cashier_name: s.cashier_name || s.user?.name || 'Kasir Utama',
        branch_id: s.branch_id ? Number(s.branch_id) : undefined,
        branch_name: s.branch_name || undefined,
        payment_method:
          s.payment_method_label ||
          (s.receivable
            ? 'Tempo / Piutang'
            : s.order_type === 'pos'
            ? 'Tunai'
            : s.order_type?.toUpperCase() || 'Tunai'),
        payment_status: (s.payment_status as any) || 'paid',
        subtotal: Number(s.subtotal ?? 0),
        discount_amount: Number(s.discount_amount ?? 0),
        tax_amount: Number(s.tax_amount ?? 0),
        rounding_amount: Number(s.rounding_amount ?? 0),
        grand_total: Number(s.grand_total ?? 0),
        paid_amount: Number(s.paid_amount ?? 0),
        change_amount: Number(s.change_amount ?? 0),
        receipt_snapshot: s.receipt_snapshot ?? null,
        receivable: s.receivable || null,
        items: (s.items || []).map((i: any) => ({
          id: i.id,
          product_name: i.product_name || `Produk #${i.product_variant_id}`,
          quantity: Number(i.quantity || 1),
          unit_price: Number(i.unit_price || 0),
          subtotal: Number(i.subtotal || 0),
          note: i.notes || i.note || undefined,
        })),
      }));
      setSales(mapped);
      if (isSupervisorOrAbove && mapped.length > 0) {
        setCashierOptions((prev) => {
          const map = new Map<number, string>(prev.map((c) => [c.id, c.name]));
          mapped.forEach((m) => {
            if (m.user_id && m.cashier_name && !map.has(m.user_id)) {
              map.set(m.user_id, m.cashier_name);
            }
          });
          return Array.from(map.entries()).map(([id, name]) => ({ id, name }));
        });
      }

      // 2. Ambil riwayat retur penjualan hanya jika bukan mode Simple
      if (!isSimpleMode) {
        const rets = await posService.getSalesReturns();
        setReturnsList(Array.isArray(rets) ? rets : []);
      }
    } catch (err: any) {
      setLoadError(err?.response?.data?.message || 'Gagal memuat riwayat transaksi dari server.');
      setSales([]);
    } finally {
      setIsLoading(false);
    }
  };

  useEffect(() => {
    const timer = window.setTimeout(() => {
      loadSales(search);
    }, search.trim() === '' ? 0 : 350);
    return () => window.clearTimeout(timer);
  }, [search, datePreset, startDate, endDate, activeBranchId, branchFilter, cashierFilter, isSimpleMode]);

  const handleOpenReturnModal = async (sale: SaleHistoryItem) => {
    setIsLoading(true);
    try {
      const data = await posService.lookupSaleForReturn(sale.invoice_number);
      if (data) {
        setReturnLookupData(data);
        // Inisialisasi kuantitas retur = 0 untuk tiap item
        const initialQtys: { [key: number]: number } = {};
        const initialReasons: { [key: number]: string } = {};
        data.items.forEach((item: any) => {
          initialQtys[item.sale_item_id] = 0;
          initialReasons[item.sale_item_id] = 'Barang rusak / salah kemasan';
        });
        setReturnQuantities(initialQtys);
        setReturnReasons(initialReasons);
        setIsReturnModalOpen(true);
      }
    } catch (err: any) {
      alert(err.message || 'Gagal memuat data faktur untuk retur');
    } finally {
      setIsLoading(false);
    }
  };

  const calculateTotalRefund = () => {
    if (!returnLookupData) return 0;
    let total = 0;
    returnLookupData.items.forEach((item: any) => {
      const qty = returnQuantities[item.sale_item_id] || 0;
      total += qty * item.unit_price;
    });
    return total;
  };

  const handleProcessReturn = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!returnLookupData) return;

    const itemsToSubmit: Array<{ sale_item_id: number; quantity: number; return_reason?: string }> = [];
    returnLookupData.items.forEach((item: any) => {
      const qty = returnQuantities[item.sale_item_id] || 0;
      if (qty > 0) {
        itemsToSubmit.push({
          sale_item_id: item.sale_item_id,
          quantity: qty,
          return_reason: returnReasons[item.sale_item_id] || generalReason,
        });
      }
    });

    if (itemsToSubmit.length === 0) {
      alert('Pilih minimal satu barang dengan kuantitas lebih dari 0 untuk diretur.');
      return;
    }

    setIsSubmittingReturn(true);
    try {
      const result = await posService.processReturn({
        sale_id: returnLookupData.sale_id,
        refund_method: refundMethod,
        reason: generalReason,
        items: itemsToSubmit,
      });

      setNotification(`Retur berhasil diproses! Dokumen: ${result.return_number}. Stok barang telah dikembalikan ke inventori.`);
      setIsReturnModalOpen(false);
      setIsDetailOpen(false);
      await loadSales();
      setTimeout(() => setNotification(null), 5000);
    } catch (err: any) {
      alert(err.message || 'Gagal memproses transaksi retur.');
    } finally {
      setIsSubmittingReturn(false);
    }
  };

  const filteredSales = sales.filter((s) => {
    const q = search.trim().toLowerCase();
    const matchesSearch =
      q === '' ||
      s.invoice_number.toLowerCase().includes(q) ||
      s.customer_name.toLowerCase().includes(q) ||
      (s.recipient_name || '').toLowerCase().includes(q) ||
      (s.recipient_phone || '').toLowerCase().includes(q) ||
      (s.recipient_notes || '').toLowerCase().includes(q) ||
      (s.order_note || '').toLowerCase().includes(q) ||
      (s.cashier_name || '').toLowerCase().includes(q) ||
      (s.payment_method || '').toLowerCase().includes(q) ||
      String(Math.round(s.grand_total)).includes(q) ||
      s.items.some((item) => (item.product_name || '').toLowerCase().includes(q));

    const matchesPayment =
      paymentFilter === 'all' ||
      s.payment_method.toLowerCase().includes(paymentFilter.toLowerCase());
    const matchesStatus = statusFilter === 'all' || s.payment_status === statusFilter;

    return matchesSearch && matchesPayment && matchesStatus;
  });

  const totalOmset = filteredSales.reduce((acc, s) => acc + s.grand_total, 0);
  const totalCount = filteredSales.length;

  const buildReceiptPayloadFromHistory = (sale: SaleHistoryItem, isReprint = true): ReceiptImagePayload => {
    const storeInfo = getEffectiveStoreInfo();
    const taxCfg = getEffectiveTaxConfig();
    const isTempo =
      Boolean(sale.receivable) ||
      sale.payment_status === 'unpaid' ||
      sale.payment_status === 'partially_paid';

    const snap = sale.receipt_snapshot;
    return {
      storeName: snap?.store_name || storeInfo.storeName,
      branchName: snap?.branch_name || storeInfo.branchName,
      slogan: snap ? (snap.slogan ?? '') : storeInfo.slogan,
      storeAddress: snap ? (snap.store_address ?? '') : storeInfo.storeAddress,
      storePhone: snap ? (snap.store_phone ?? '') : storeInfo.storePhone,
      receiptFooter: snap?.receipt_footer || storeInfo.receiptFooter,
      isReprint,
      invoice_number: sale.invoice_number,
      sale_date: sale.sale_date_iso || sale.created_at || new Date().toISOString(),
      cashier_name: sale.cashier_name,
      customer_name: sale.customer_name,
      recipient_name: getEffectiveRecipientMode() !== 'off' ? sale.recipient_name : undefined,
      recipient_phone: getEffectiveRecipientMode() !== 'off' ? sale.recipient_phone : undefined,
      recipient_notes: getEffectiveRecipientMode() !== 'off' ? sale.recipient_notes : undefined,
      order_note: sale.order_note,
      order_type: sale.order_type,
      payment_method: sale.payment_method,
      items: sale.items.map((i) => ({
        product_name: i.product_name,
        quantity: i.quantity,
        unit_price: i.unit_price,
        subtotal: i.subtotal,
      })),
      subtotal: sale.subtotal,
      discount: sale.discount_amount,
      tax: sale.tax_amount,
      tax_enabled: taxCfg.taxEnabled || Number(sale.tax_amount || 0) > 0,
      tax_label: taxCfg.taxLabel,
      rounding: sale.rounding_amount || 0,
      rounding_label: taxCfg.roundingLabel,
      grand_total: sale.grand_total,
      paid_amount: sale.paid_amount,
      change_amount: sale.change_amount,
      is_tempo: isTempo,
      tempo_debt_amount: Math.max(0, sale.grand_total - sale.paid_amount),
      receivable: sale.receivable || null,
    };
  };

  const handlePrintReceipt = (sale: SaleHistoryItem) => {
    const payload = buildReceiptPayloadFromHistory(sale, true);
    const recipientDisplay = [
      payload.recipient_name,
      payload.recipient_phone ? `(${payload.recipient_phone})` : '',
      payload.recipient_notes ? `- ${payload.recipient_notes}` : '',
    ]
      .filter(Boolean)
      .join(' ');
    const isTempo = Boolean(payload.is_tempo || payload.receivable);
    const remainingDebt = Number(
      payload.receivable?.remaining_amount ??
        payload.tempo_debt_amount ??
        Math.max(0, payload.grand_total - payload.paid_amount)
    );
    const printWindow = window.open('', '_blank', 'width=350,height=650');
    if (printWindow) {
      printWindow.document.write(`
        <html>
          <head>
            <title>Struk Cetak Ulang - ${escapeHtml(payload.invoice_number)}</title>
            <style>
              body { font-family: monospace; font-size: 11px; margin: 0; padding: 12px; width: 280px; color: #1e293b; }
              .center { text-align: center; }
              .divider { border-top: 1px dashed #cbd5e1; margin: 8px 0; }
              .row { display: flex; justify-content: space-between; gap: 8px; margin-bottom: 2px; }
              .bold { font-weight: bold; }
              .muted { color: #64748b; font-size: 10px; }
              .tempo-box { border: 1px solid #94a3b8; border-radius: 6px; padding: 6px; text-align: center; background: #fffbeb; margin-bottom: 8px; }
              .sig-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-top: 16px; text-align: center; font-size: 9px; color: #475569; }
              .sig-line { border-bottom: 1px solid #94a3b8; height: 28px; margin-bottom: 4px; }
            </style>
          </head>
          <body>
            <div class="center bold" style="font-size: 14px;">${escapeHtml(payload.storeName.toUpperCase())}</div>
            <div class="center muted">${escapeHtml(payload.branchName)}</div>
            ${payload.slogan ? `<div class="center muted" style="font-style: italic;">${escapeHtml(payload.slogan)}</div>` : ''}
            ${payload.storeAddress ? `<div class="center muted" style="font-size: 9px;">${escapeHtml(payload.storeAddress)}</div>` : ''}
            ${payload.storePhone ? `<div class="center muted" style="font-size: 9px;">Telp/WA: ${escapeHtml(payload.storePhone)}</div>` : ''}
            <div class="center muted" style="font-weight: bold; margin-top: 2px;">CETAK ULANG NOTA (REPRINT)</div>
            <div class="divider"></div>
            <div class="row"><span>No. Faktur:</span><span class="bold">${escapeHtml(payload.invoice_number)}</span></div>
            <div class="row"><span>Waktu:</span><span>${escapeHtml(new Date(payload.sale_date).toLocaleString('id-ID'))}</span></div>
            <div class="row"><span>Kasir:</span><span>${escapeHtml(payload.cashier_name)}</span></div>
            <div class="row"><span>Metode:</span><span class="bold">${escapeHtml(payload.payment_method)}</span></div>
            ${payload.customer_name && payload.customer_name !== 'Pelanggan Umum' ? `<div class="row"><span>Pelanggan:</span><span class="bold">${escapeHtml(payload.customer_name)}</span></div>` : ''}
            ${recipientDisplay ? `<div class="row" style="color:#115e59;"><span>Penerima:</span><span class="bold" style="text-align:right;">${escapeHtml(recipientDisplay)}</span></div>` : ''}
            ${payload.order_note ? `<div class="row muted"><span>Catatan:</span><span style="text-align:right;">${escapeHtml(payload.order_note)}</span></div>` : ''}
            <div class="divider"></div>
            ${payload.items
              .map(
                (item: any) => `
              <div class="bold">${escapeHtml(item.product_name)}</div>
              ${item.note || item.notes ? `<div class="muted" style="font-style:italic;font-size:10px;">Catatan: ${escapeHtml(item.note || item.notes)}</div>` : ''}
              <div class="row muted">
                <span>${escapeHtml(item.quantity)} ${escapeHtml(item.unit_name || 'Pcs')} x Rp ${item.unit_price.toLocaleString('id-ID')}</span>
                <span>Rp ${item.subtotal.toLocaleString('id-ID')}</span>
              </div>
            `
              )
              .join('')}
            <div class="divider"></div>
            <div class="row"><span>Subtotal:</span><span>Rp ${payload.subtotal.toLocaleString('id-ID')}</span></div>
            ${payload.discount && payload.discount > 0 ? `<div class="row" style="color:#dc2626;"><span>Diskon:</span><span>-Rp ${payload.discount.toLocaleString('id-ID')}</span></div>` : ''}
            ${
              payload.tax_enabled || Number(payload.tax || 0) > 0
                ? `<div class="row"><span>${escapeHtml(payload.tax_label || 'PPN')}:</span><span>Rp ${payload.tax.toLocaleString('id-ID')}</span></div>`
                : ''
            }
            ${
              payload.rounding && payload.rounding !== 0
                ? `<div class="row"><span>${escapeHtml(payload.rounding_label || 'Pembulatan')}:</span><span>${payload.rounding < 0 ? '-' : ''}Rp ${Math.abs(payload.rounding).toLocaleString('id-ID')}</span></div>`
                : ''
            }
            <div class="row bold" style="font-size: 13px; border-top: 1px solid #cbd5e1; padding-top: 4px; margin-top: 4px;"><span>GRAND TOTAL:</span><span>Rp ${payload.grand_total.toLocaleString('id-ID')}</span></div>
            <div class="row"><span>Bayar:</span><span>Rp ${payload.paid_amount.toLocaleString('id-ID')}</span></div>
            <div class="row"><span>Kembali:</span><span>Rp ${payload.change_amount.toLocaleString('id-ID')}</span></div>
            ${
              isTempo
                ? `
            <div class="divider"></div>
            <div class="tempo-box">
              <div class="bold">SURAT PENGAKUAN HUTANG (TEMPO)</div>
              <div class="bold" style="color:#92400e;">STATUS: ${payload.paid_amount > 0 ? 'BAYAR SEBAGIAN (DP)' : 'BELUM LUNAS'}</div>
            </div>
            <div class="row"><span>No. Surat Hutang:</span><span class="bold">${escapeHtml(payload.receivable?.receivable_number || '-')}</span></div>
            <div class="row"><span>Reseller / Debitur:</span><span class="bold">${escapeHtml(payload.customer_name || '-')}</span></div>
            <div class="row"><span>Jatuh Tempo:</span><span class="bold" style="color:#be123c;">${escapeHtml(
              payload.receivable?.due_date
                ? new Date(payload.receivable.due_date).toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' })
                : '-'
            )}</span></div>
            ${payload.paid_amount > 0 ? `<div class="row"><span>Uang Muka (DP):</span><span>Rp ${payload.paid_amount.toLocaleString('id-ID')}</span></div>` : ''}
            <div class="row bold" style="border-top:1px dashed #cbd5e1;padding-top:4px;margin-top:4px;"><span>SISA HUTANG:</span><span>Rp ${remainingDebt.toLocaleString('id-ID')}</span></div>
            <p style="font-size:9px;color:#475569;font-style:italic;margin:6px 0;">Barang diterima dalam kondisi baik. Penerima mengakui hutang dagang sebesar sisa tagihan di atas dan wajib melunasi paling lambat pada tanggal jatuh tempo.</p>
            <div class="sig-grid">
              <div><div class="sig-line"></div><span>Penerima / Reseller</span></div>
              <div><div class="sig-line"></div><span>Kasir / Penjual</span></div>
            </div>
            `
                : ''
            }
            <div class="divider"></div>
            <div class="center muted">${escapeHtml(payload.receiptFooter || 'Terima kasih telah berbelanja!')}</div>
            <div class="center" style="font-size: 9px; color: #94a3b8; margin-top: 4px;">Powered by SalamPOS</div>
          </body>
        </html>
      `);
      printWindow.document.close();
      printWindow.focus();
      printWindow.print();
      printWindow.close();
    }
  };

  const handleShareWhatsApp = (sale: SaleHistoryItem) => {
    const text = formatWhatsAppReceiptText(buildReceiptPayloadFromHistory(sale, true));
    if (navigator.clipboard?.writeText) {
      navigator.clipboard.writeText(text).catch(() => {});
    }
    const encoded = encodeURIComponent(text);
    window.open(`https://wa.me/?text=${encoded}`, '_blank', 'noopener,noreferrer');
    setNotification(`Teks struk ${sale.invoice_number} dibuka di WhatsApp dan disalin ke clipboard.`);
    setTimeout(() => setNotification(null), 3500);
  };

  const handleShareReceiptGeneric = async (sale: SaleHistoryItem) => {
    try {
      const payload = buildReceiptPayloadFromHistory(sale, true);
      const blob = await generateReceiptImageBlob(payload);
      const file = new File([blob], `struk-${sale.invoice_number}.png`, { type: 'image/png' });

      if (
        typeof navigator !== 'undefined' &&
        typeof navigator.share === 'function' &&
        typeof navigator.canShare === 'function' &&
        navigator.canShare({ files: [file] })
      ) {
        await navigator.share({
          files: [file],
          title: `Struk ${sale.invoice_number}`,
        });
        return;
      }

      if (typeof ClipboardItem !== 'undefined' && navigator.clipboard?.write) {
        await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
        setNotification(`Gambar struk ${sale.invoice_number} (.PNG) disalin dan siap dibagikan.`);
        setTimeout(() => setNotification(null), 3500);
        return;
      }

      await handleDownloadReceipt(sale);
    } catch (err: any) {
      if (err?.name !== 'AbortError') {
        await handleDownloadReceipt(sale);
      }
    }
  };

  const handleDownloadReceipt = async (sale: SaleHistoryItem) => {
    try {
      const blob = await generateReceiptImageBlob(buildReceiptPayloadFromHistory(sale, true));

      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `struk-${sale.invoice_number}.png`;
      a.click();
      URL.revokeObjectURL(url);
      setNotification(`Struk ${sale.invoice_number}.png berhasil diunduh.`);
      setTimeout(() => setNotification(null), 3500);
    } catch (err: any) {
      alert(err?.message || 'Gagal mengunduh gambar struk.');
    }
  };

  const handleDownloadInvoiceA4 = (sale: SaleHistoryItem) => {
    const { storeName, branchName, storeAddress, storePhone } = getEffectiveStoreInfo();

    openDownloadableInvoiceA4({
      storeName,
      branchName,
      storeAddress,
      storePhone,
      invoice_number: sale.invoice_number,
      sale_date: sale.sale_date_iso || new Date().toISOString(),
      cashier_name: sale.cashier_name,
      customer_name: sale.customer_name,
      recipient_name: getEffectiveRecipientMode() !== 'off' ? sale.recipient_name : undefined,
      recipient_phone: getEffectiveRecipientMode() !== 'off' ? sale.recipient_phone : undefined,
      recipient_notes: getEffectiveRecipientMode() !== 'off' ? sale.recipient_notes : undefined,
      order_note: sale.order_note,
      payment_method: sale.payment_method,
      payment_status: sale.payment_status,
      items: sale.items.map((i) => ({
        product_name: i.product_name,
        quantity: i.quantity,
        unit_price: i.unit_price,
        subtotal: i.subtotal,
      })),
      subtotal: sale.subtotal,
      discount: sale.discount_amount,
      tax: sale.tax_amount,
      tax_enabled: getEffectiveTaxConfig().taxEnabled || Number(sale.tax_amount || 0) > 0,
      tax_label: getEffectiveTaxConfig().taxLabel,
      rounding: sale.rounding_amount || 0,
      rounding_label: getEffectiveTaxConfig().roundingLabel,
      grand_total: sale.grand_total,
      paid_amount: sale.paid_amount,
      change_amount: sale.change_amount,
      is_tempo:
        Boolean(sale.receivable) ||
        sale.payment_status === 'unpaid' ||
        sale.payment_status === 'partially_paid',
      receivable: sale.receivable || null,
    });
  };

  const handleCopyInvoice = (inv: string) => {
    navigator.clipboard.writeText(inv);
    setCopiedInvoice(inv);
    setTimeout(() => setCopiedInvoice(null), 2000);
  };

  const renderStatusBadge = (status: SaleHistoryItem['payment_status']) => {
    if (status === 'paid') {
      return (
        <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-emerald-50 text-emerald-800 border border-emerald-200">
          Lunas
        </span>
      );
    }
    if (status === 'unpaid') {
      return (
        <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-amber-50 text-amber-800 border border-amber-200">
          Tempo
        </span>
      );
    }
    if (status === 'partially_paid') {
      return (
        <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-sky-50 text-sky-800 border border-sky-200">
          DP / Sebagian
        </span>
      );
    }
    if (status === 'cancelled') {
      return (
        <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-slate-100 text-slate-600 border border-slate-200">
          Dibatalkan
        </span>
      );
    }
    return (
      <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-rose-50 text-rose-800 border border-rose-200">
        Diretur
      </span>
    );
  };

  return (
    <div className="flex-1 flex flex-col h-full bg-slate-50 p-4 sm:p-6 lg:p-8 overflow-y-auto">
      <div className="max-w-7xl mx-auto w-full space-y-6">
        {/* Header */}
        <div className="flex flex-col sm:flex-row sm:items-center justify-between pb-4 border-b border-slate-200 gap-4">
          <div>
            <h1 className="text-xl sm:text-2xl font-black text-slate-900 tracking-tight flex items-center space-x-2">
              <Receipt className="w-6 h-6 text-[#0D9488]" />
              <span>{isSimpleMode ? 'Riwayat Transaksi' : 'Penjualan, Riwayat Faktur & Retur Barang'}</span>
            </h1>
            <p className="text-xs sm:text-sm text-slate-500 mt-1">
              {isSimpleMode
                ? 'Lihat daftar transaksi penjualan, rincian belanja, dan cetak ulang struk.'
                : 'Daftar seluruh nota penjualan kasir, retur barang otomatis dengan pengembalian stok, dan audit refund.'}
            </p>
          </div>

          <div className="flex items-center space-x-2">
            {!isSimpleMode && (
              <button
                onClick={() => setIsExportModalOpen(true)}
                className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold flex items-center space-x-1.5 shadow-xs transition-all cursor-pointer"
              >
                <Download className="w-3.5 h-3.5 text-white" />
                <span>Ekspor Excel/CSV</span>
              </button>
            )}

            <button
              onClick={() => loadSales(search)}
              className="px-4 py-2 bg-white border border-slate-200 hover:border-teal-400 rounded-xl text-xs font-bold text-slate-700 flex items-center space-x-1.5 shadow-xs transition-all cursor-pointer"
            >
              <Clock className={`w-3.5 h-3.5 text-teal-700 ${isLoading ? 'animate-spin' : ''}`} />
              <span>Segarkan Data</span>
            </button>
          </div>
        </div>

        {notification && (
          <div className="p-3 bg-teal-50 border border-teal-200 rounded-xl text-xs font-semibold text-teal-800 flex items-center space-x-2 animate-fade-in">
            <CheckCircle2 className="w-4 h-4 text-teal-600" />
            <span>{notification}</span>
          </div>
        )}

        {loadError && (
          <div className="p-3 bg-amber-50 border border-amber-200 rounded-xl text-xs font-semibold text-amber-800 flex items-center space-x-2">
            <AlertCircle className="w-4 h-4 text-amber-600 shrink-0" />
            <span>{loadError}</span>
          </div>
        )}

        {/* KPI Summary Cards */}
        <div className={`grid grid-cols-1 ${isSimpleMode ? 'sm:grid-cols-2' : 'sm:grid-cols-3'} gap-4`}>
          <div className="bg-white p-5 rounded-2xl border border-slate-200 shadow-xs flex items-center space-x-4">
            <div className="w-12 h-12 rounded-xl bg-teal-500/10 text-[#0D9488] flex items-center justify-center font-bold">
              <TrendingUp className="w-6 h-6" />
            </div>
            <div>
              <span className="text-[11px] font-bold text-slate-400 uppercase tracking-wider block">
                {isSimpleMode ? 'Total Penjualan' : 'Total Omset'}
              </span>
              <span className="text-lg sm:text-xl font-black text-slate-900 mt-0.5 block tabular-nums">
                Rp {totalOmset.toLocaleString('id-ID')}
              </span>
            </div>
          </div>

          <div className="bg-white p-5 rounded-2xl border border-slate-200 shadow-xs flex items-center space-x-4">
            <div className="w-12 h-12 rounded-xl bg-indigo-500/10 text-indigo-600 flex items-center justify-center font-bold">
              <Receipt className="w-6 h-6" />
            </div>
            <div>
              <span className="text-[11px] font-bold text-slate-400 uppercase tracking-wider block">Total Transaksi</span>
              <span className="text-lg sm:text-xl font-black text-slate-900 mt-0.5 block tabular-nums">
                {totalCount} Nota
              </span>
            </div>
          </div>

          {!isSimpleMode && (
            <div className="bg-white p-5 rounded-2xl border border-slate-200 shadow-xs flex items-center space-x-4">
              <div className="w-12 h-12 rounded-xl bg-rose-500/10 text-rose-600 flex items-center justify-center font-bold">
                <RotateCcw className="w-6 h-6" />
              </div>
              <div>
                <span className="text-[11px] font-bold text-slate-400 uppercase tracking-wider block">Dokumen Retur</span>
                <span className="text-lg sm:text-xl font-black text-rose-700 mt-0.5 block tabular-nums">
                  {returnsList.length} Berkas
                </span>
              </div>
            </div>
          )}
        </div>

        {/* Tab Switcher & Filter Toolbar */}
        <div className="bg-white p-4 rounded-2xl border border-slate-200 shadow-xs space-y-3">
          <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
            {!isSimpleMode && (
              <div className="flex bg-slate-100 p-1 rounded-xl border border-slate-200 self-start">
                <button
                  onClick={() => setActiveTab('sales')}
                  className={`px-4 py-2 text-xs font-bold rounded-lg transition-all flex items-center space-x-1.5 cursor-pointer ${
                    activeTab === 'sales'
                      ? 'bg-white text-teal-900 shadow-xs font-extrabold'
                      : 'text-slate-600 hover:text-slate-900'
                  }`}
                >
                  <Receipt className="w-3.5 h-3.5 text-teal-600" />
                  <span>Seluruh Faktur Penjualan</span>
                </button>
                <button
                  onClick={() => setActiveTab('returns')}
                  className={`px-4 py-2 text-xs font-bold rounded-lg transition-all flex items-center space-x-1.5 cursor-pointer ${
                    activeTab === 'returns'
                      ? 'bg-white text-teal-900 shadow-xs font-extrabold'
                      : 'text-slate-600 hover:text-slate-900'
                  }`}
                >
                  <RotateCcw className="w-3.5 h-3.5 text-rose-600" />
                  <span>Riwayat Retur & Refund</span>
                  {returnsList.length > 0 && (
                    <span className="px-1.5 py-0.2 bg-rose-500 text-white rounded-full text-[9px] font-bold">
                      {returnsList.length}
                    </span>
                  )}
                </button>
              </div>
            )}

            {activeTab === 'sales' && (
              <div className="flex flex-wrap items-center gap-2 flex-1 justify-between lg:justify-end">
                <div className="relative w-full sm:w-72">
                  <Search className="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                  <input
                    type="text"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder={
                      isSimpleMode
                        ? 'Cari nomor transaksi atau barang...'
                        : 'Cari nota, pelanggan, penerima, catatan, kasir, produk...'
                    }
                    className="w-full pl-8 pr-7 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-medium focus:ring-2 focus:ring-[#0D9488] focus:bg-white outline-none"
                  />
                  {search !== '' && (
                    <button
                      type="button"
                      onClick={() => setSearch('')}
                      aria-label="Hapus pencarian"
                      className="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700"
                    >
                      <X className="w-3.5 h-3.5" />
                    </button>
                  )}
                </div>

                <select
                  value={paymentFilter}
                  onChange={(e) => setPaymentFilter(e.target.value)}
                  className="px-3 py-2 border border-slate-200 rounded-xl text-xs font-bold bg-white text-slate-700 outline-none cursor-pointer"
                >
                  <option value="all">Semua Metode</option>
                  <option value="tunai">Tunai</option>
                  <option value="qris">QRIS</option>
                  <option value="transfer">Transfer</option>
                  <option value="tempo">Tempo / Piutang</option>
                </select>

                <select
                  value={statusFilter}
                  onChange={(e) => setStatusFilter(e.target.value)}
                  className="px-3 py-2 border border-slate-200 rounded-xl text-xs font-bold bg-white text-slate-700 outline-none cursor-pointer"
                >
                  <option value="all">Semua Status</option>
                  <option value="paid">Lunas</option>
                  <option value="unpaid">Tempo (Belum Lunas)</option>
                  <option value="partially_paid">Bayar Sebagian (DP)</option>
                  <option value="refunded">Diretur</option>
                </select>

                {isSupervisorOrAbove && (isOwnerOrSuperAdmin || branches.length > 1) && (
                  <select
                    value={branchFilter}
                    onChange={(e) => setBranchFilter(e.target.value)}
                    aria-label="Filter Cabang"
                    className="px-3 py-2 border border-slate-200 rounded-xl text-xs font-bold bg-white text-slate-700 outline-none cursor-pointer"
                  >
                    <option value="all">Semua Cabang</option>
                    {branches.map((b) => (
                      <option key={b.id} value={String(b.id)}>
                        {b.name}
                      </option>
                    ))}
                  </select>
                )}

                {isSupervisorOrAbove && (
                  <select
                    value={cashierFilter}
                    onChange={(e) => setCashierFilter(e.target.value)}
                    aria-label="Filter Kasir"
                    className="px-3 py-2 border border-slate-200 rounded-xl text-xs font-bold bg-white text-slate-700 outline-none cursor-pointer"
                  >
                    <option value="all">Semua Kasir / Pelaku</option>
                    {cashierOptions.map((c) => (
                      <option key={c.id} value={String(c.id)}>
                        {c.name}
                      </option>
                    ))}
                  </select>
                )}
              </div>
            )}
          </div>

          {/* Filter Tanggal (Semua, Hari Ini, 7 Hari Terakhir, Rentang Tanggal) */}
          {activeTab === 'sales' && (
            <div className="flex flex-wrap items-center gap-2 pt-2 border-t border-slate-100">
              <span className="text-[11px] font-bold text-slate-500 flex items-center gap-1 mr-1">
                <Calendar className="w-3.5 h-3.5 text-[#0D9488]" />
                <span>Periode:</span>
              </span>

              {(
                [
                  { id: 'all', label: 'Semua' },
                  { id: 'today', label: 'Hari Ini' },
                  { id: 'last7', label: '7 Hari Terakhir' },
                  { id: 'custom', label: 'Rentang Tanggal' },
                ] as const
              ).map((opt) => (
                <button
                  key={opt.id}
                  type="button"
                  onClick={() => {
                    setDatePreset(opt.id);
                    if (opt.id === 'custom' && !startDate && !endDate) {
                      const today = toLocalDateStr(new Date());
                      setStartDate(today);
                      setEndDate(today);
                    }
                  }}
                  className={`px-3 py-1.5 rounded-xl text-xs font-bold border transition-colors cursor-pointer ${
                    datePreset === opt.id
                      ? 'bg-[#0D9488] text-white border-[#0D9488] shadow-2xs'
                      : 'bg-slate-50 text-slate-700 border-slate-200 hover:border-teal-400'
                  }`}
                >
                  {opt.label}
                </button>
              ))}

              {datePreset === 'custom' && (
                <div className="flex flex-wrap items-center gap-2 ml-0 sm:ml-2">
                  <input
                    type="date"
                    aria-label="Tanggal Mulai"
                    value={startDate}
                    onChange={(e) => setStartDate(e.target.value)}
                    className="px-2.5 py-1.5 border border-slate-200 rounded-xl text-xs font-semibold text-slate-700 bg-white focus:ring-2 focus:ring-[#0D9488] outline-none tabular-nums"
                  />
                  <span className="text-xs text-slate-400 font-bold">s/d</span>
                  <input
                    type="date"
                    aria-label="Tanggal Akhir"
                    value={endDate}
                    onChange={(e) => setEndDate(e.target.value)}
                    className="px-2.5 py-1.5 border border-slate-200 rounded-xl text-xs font-semibold text-slate-700 bg-white focus:ring-2 focus:ring-[#0D9488] outline-none tabular-nums"
                  />
                </div>
              )}
            </div>
          )}
        </div>

        {/* Tab 1: Sales Invoices List (Mobile Cards + Desktop Table) */}
        {activeTab === 'sales' ? (
          <div className="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
            {/* Mobile Transaction Cards */}
            <div className="md:hidden divide-y divide-slate-100">
              {filteredSales.length === 0 ? (
                <div className="py-10 px-4 text-center text-xs text-slate-400">
                  Belum ada transaksi penjualan yang sesuai filter.
                </div>
              ) : (
                filteredSales.map((sale) => (
                  <div key={sale.id} className="p-4 space-y-2.5">
                    <div className="flex items-start justify-between gap-2">
                      <div className="min-w-0">
                        <div className="flex items-center space-x-1.5">
                          <span className="font-mono font-bold text-xs text-slate-900 truncate">
                            {sale.invoice_number}
                          </span>
                          <button
                            type="button"
                            onClick={() => handleCopyInvoice(sale.invoice_number)}
                            className="text-slate-400 hover:text-teal-600 p-0.5 cursor-pointer"
                            title="Salin No Nota"
                          >
                            {copiedInvoice === sale.invoice_number ? (
                              <Check className="w-3.5 h-3.5 text-teal-600" />
                            ) : (
                              <Copy className="w-3.5 h-3.5" />
                            )}
                          </button>
                        </div>
                        <p className="text-[11px] text-slate-500 mt-0.5 tabular-nums">{sale.created_at}</p>
                      </div>
                      {renderStatusBadge(sale.payment_status)}
                    </div>

                    <div className="flex items-center justify-between gap-2">
                      <div className="flex items-center gap-1.5 flex-wrap">
                        <span className="px-2 py-0.5 rounded-md font-extrabold text-[10px] bg-slate-100 text-slate-700">
                          {sale.payment_method}
                        </span>
                        {!isSimpleMode && (
                          <span className="text-[11px] font-semibold text-slate-600 truncate max-w-[140px]">
                            • {sale.customer_name}
                          </span>
                        )}
                        <span className="text-[11px] font-medium text-slate-500">
                          • Kasir: {sale.cashier_name}
                        </span>
                      </div>
                      <span className="text-sm font-black text-[#0D9488] tabular-nums">
                        Rp {sale.grand_total.toLocaleString('id-ID')}
                      </span>
                    </div>

                    <div className="flex items-center justify-end gap-2 pt-1">
                      <button
                        type="button"
                        onClick={() => {
                          setSelectedSale(sale);
                          setIsDetailOpen(true);
                        }}
                        className="min-h-[42px] px-3.5 py-2 bg-slate-100 hover:bg-teal-50 text-slate-700 hover:text-[#0F766E] rounded-xl text-xs font-bold flex items-center gap-1.5 cursor-pointer"
                      >
                        <Eye className="w-3.5 h-3.5" />
                        <span>Detail</span>
                      </button>
                      <button
                        type="button"
                        onClick={() => handlePrintReceipt(sale)}
                        className="min-h-[42px] px-3.5 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold flex items-center gap-1.5 cursor-pointer"
                      >
                        <Printer className="w-3.5 h-3.5" />
                        <span>Cetak Struk</span>
                      </button>
                    </div>
                  </div>
                ))
              )}
            </div>

            {/* Desktop Table */}
            <div className="hidden md:block overflow-x-auto">
              <table className="w-full text-left text-xs">
                <thead className="bg-slate-50 border-b border-slate-200 text-slate-600 font-extrabold uppercase tracking-wider">
                  <tr>
                    <th className="py-3.5 px-4">{isSimpleMode ? 'Nomor Transaksi' : 'Nomor Nota'}</th>
                    <th className="py-3.5 px-4">{isSimpleMode ? 'Tanggal & Waktu' : 'Tanggal & Jam'}</th>
                    <th className="py-3.5 px-4">Kasir / Pelaku</th>
                    {!isSimpleMode && <th className="py-3.5 px-4">Pelanggan</th>}
                    <th className="py-3.5 px-4">{isSimpleMode ? 'Metode Pembayaran' : 'Metode Bayar'}</th>
                    <th className="py-3.5 px-4 text-right">Total Transaksi</th>
                    <th className="py-3.5 px-4 text-center">Status</th>
                    <th className="py-3.5 px-4 text-center">Aksi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {filteredSales.length === 0 ? (
                    <tr>
                      <td colSpan={isSimpleMode ? 7 : 8} className="py-10 text-center text-slate-400">
                        Belum ada transaksi penjualan yang sesuai filter.
                      </td>
                    </tr>
                  ) : (
                  filteredSales.map((sale) => (
                    <tr key={sale.id} className="hover:bg-slate-50/70 transition-colors">
                      <td className="py-3.5 px-4 font-mono font-bold text-slate-900 flex items-center space-x-1.5">
                        <span>{sale.invoice_number}</span>
                        <button
                          onClick={() => handleCopyInvoice(sale.invoice_number)}
                          className="text-slate-400 hover:text-teal-600 p-0.5 cursor-pointer"
                          title="Salin No Nota"
                        >
                          {copiedInvoice === sale.invoice_number ? (
                            <Check className="w-3.5 h-3.5 text-teal-600" />
                          ) : (
                            <Copy className="w-3.5 h-3.5" />
                          )}
                        </button>
                      </td>
                      <td className="py-3.5 px-4 text-slate-500 font-medium tabular-nums">{sale.created_at}</td>
                      <td className="py-3.5 px-4">
                        <div className="font-semibold text-slate-800">{sale.cashier_name}</div>
                        {branchFilter === 'all' && sale.branch_name && (
                          <div className="text-[10px] text-slate-400 font-medium">{sale.branch_name}</div>
                        )}
                      </td>
                      {!isSimpleMode && (
                        <td className="py-3.5 px-4 font-bold text-slate-800">{sale.customer_name}</td>
                      )}
                      <td className="py-3.5 px-4">
                        <span className="px-2 py-0.5 rounded-md font-extrabold text-[10px] bg-slate-100 text-slate-700">
                          {sale.payment_method}
                        </span>
                      </td>
                      <td className="py-3.5 px-4 text-right font-black text-[#0D9488] tabular-nums">
                        Rp {sale.grand_total.toLocaleString('id-ID')}
                      </td>
                      <td className="py-3.5 px-4 text-center">
                        {renderStatusBadge(sale.payment_status)}
                      </td>
                      <td className="py-3.5 px-4 text-center">
                        <div className="flex items-center justify-center space-x-1.5">
                          <button
                            onClick={() => {
                              setSelectedSale(sale);
                              setIsDetailOpen(true);
                            }}
                            className="p-1.5 hover:bg-teal-50 rounded-lg text-slate-500 hover:text-[#0D9488] transition-colors cursor-pointer"
                            title="Lihat Rincian Nota"
                          >
                            <Eye className="w-4 h-4" />
                          </button>
                          <button
                            onClick={() => handlePrintReceipt(sale)}
                            className="p-1.5 hover:bg-teal-50 rounded-lg text-slate-500 hover:text-teal-700 transition-colors cursor-pointer"
                            title="Cetak Ulang Struk (Reprint)"
                          >
                            <Printer className="w-4 h-4" />
                          </button>
                          <button
                            onClick={() => handleDownloadReceipt(sale)}
                            className="p-1.5 hover:bg-sky-50 rounded-lg text-slate-500 hover:text-sky-700 transition-colors cursor-pointer"
                            title="Unduh Struk (.PNG)"
                          >
                            <Download className="w-4 h-4" />
                          </button>
                          {!isSimpleMode && (
                            <button
                              onClick={() => handleDownloadInvoiceA4(sale)}
                              className="p-1.5 hover:bg-indigo-50 rounded-lg text-slate-500 hover:text-indigo-700 transition-colors cursor-pointer"
                              title="Unduh / Cetak Faktur A4 (PDF)"
                            >
                              <FileText className="w-4 h-4" />
                            </button>
                          )}
                          {(isSimpleMode || canWhatsappReceipt) && (
                            <button
                              onClick={() =>
                                isSimpleMode ? handleShareReceiptGeneric(sale) : handleShareWhatsApp(sale)
                              }
                              className="p-1.5 hover:bg-emerald-50 rounded-lg text-slate-500 hover:text-emerald-700 transition-colors cursor-pointer"
                              title={isSimpleMode ? 'Bagikan Struk' : 'Kirim Struk ke WhatsApp'}
                              aria-label={isSimpleMode ? 'Bagikan Struk' : 'Kirim Struk ke WhatsApp'}
                            >
                              <Share2 className="w-4 h-4" />
                            </button>
                          )}
                          {!isSimpleMode && (
                            <button
                              onClick={() => handleOpenReturnModal(sale)}
                              className="p-1.5 hover:bg-rose-50 rounded-lg text-slate-500 hover:text-rose-600 transition-colors cursor-pointer"
                              title="Retur Transaksi Ini"
                            >
                              <RotateCcw className="w-4 h-4" />
                            </button>
                          )}
                        </div>
                      </td>
                    </tr>
                  ))
                  )}
                </tbody>
              </table>
            </div>
          </div>
        ) : (
          /* Tab 2: Sales Returns History (Mobile Card List + Tablet/Desktop Table) */
          <div className="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
            {/* Mobile Card List (< 768px) */}
            <div className="md:hidden divide-y divide-slate-100">
              {returnsList.length === 0 ? (
                <div className="py-10 text-center text-xs text-slate-400">
                  Belum ada transaksi retur barang.
                </div>
              ) : (
                returnsList.map((ret: any) => (
                  <div key={`m-ret-${ret.id}`} className="p-3.5 space-y-2">
                    <div className="flex items-start justify-between gap-2">
                      <div>
                        <p className="font-mono text-xs font-bold text-rose-700">{ret.return_number}</p>
                        <p className="font-mono text-[11px] text-slate-500">
                          Nota: {ret.sale?.invoice_number || '-'}
                        </p>
                      </div>
                      <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-emerald-50 text-emerald-800 border border-emerald-200">
                        {ret.status?.toUpperCase() || 'COMPLETED'}
                      </span>
                    </div>
                    <div className="flex items-center justify-between text-xs">
                      <span className="text-slate-500">
                        {ret.return_date ? new Date(ret.return_date).toLocaleDateString('id-ID') : '-'} •{' '}
                        {ret.processed_by?.name || ret.cashier_name || '-'}
                      </span>
                      <span className="font-black text-rose-600 tabular-nums">
                        Rp {Number(ret.total_refund_amount || 0).toLocaleString('id-ID')}
                      </span>
                    </div>
                    {ret.reason && (
                      <p className="text-[11px] text-slate-600 bg-slate-50 px-2.5 py-1.5 rounded-lg">
                        Alasan: {ret.reason}
                      </p>
                    )}
                  </div>
                ))
              )}
            </div>

            <div className="hidden md:block overflow-x-auto">
              <table className="w-full text-left text-xs">
                <thead className="bg-slate-50 border-b border-slate-200 text-slate-600 font-extrabold uppercase tracking-wider">
                  <tr>
                    <th className="py-3.5 px-4">No. Dokumen Retur</th>
                    <th className="py-3.5 px-4">No. Nota Asal</th>
                    <th className="py-3.5 px-4">Tanggal Retur</th>
                    <th className="py-3.5 px-4">Kasir / Pelaku</th>
                    <th className="py-3.5 px-4">Item Diretur</th>
                    <th className="py-3.5 px-4 text-right">Total Pengembalian Dana</th>
                    <th className="py-3.5 px-4">Alasan Retur</th>
                    <th className="py-3.5 px-4 text-center">Status</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {returnsList.length === 0 ? (
                    <tr>
                      <td colSpan={8} className="py-8 text-center text-slate-400">
                        Belum ada transaksi retur barang.
                      </td>
                    </tr>
                  ) : (
                    returnsList.map((ret: any) => (
                      <tr key={ret.id} className="hover:bg-slate-50/70 transition-colors">
                        <td className="py-3.5 px-4 font-mono font-bold text-rose-700">
                          {ret.return_number}
                        </td>
                        <td className="py-3.5 px-4 font-mono text-slate-700 font-bold">
                          {ret.sale?.invoice_number || '-'}
                        </td>
                        <td className="py-3.5 px-4 text-slate-500 font-medium">
                          {ret.return_date ? new Date(ret.return_date).toLocaleString('id-ID') : '-'}
                        </td>
                        <td className="py-3.5 px-4 text-slate-700 font-semibold">
                          {ret.processed_by?.name || ret.cashier_name || '-'}
                        </td>
                        <td className="py-3.5 px-4 text-slate-800">
                          {ret.items && ret.items.length > 0
                            ? ret.items.map((i: any, idx: number) => (
                                <div key={idx} className="tabular-nums">
                                  {i.variant?.product?.name || `Item #${i.sale_item_id}`}:{' '}
                                  <span className="font-bold text-rose-600">{Number(i.quantity)} Unit</span>
                                </div>
                              ))
                            : '-'}
                        </td>
                        <td className="py-3.5 px-4 text-right font-black text-rose-600 tabular-nums">
                          Rp {Number(ret.total_refund_amount || 0).toLocaleString('id-ID')}
                        </td>
                        <td className="py-3.5 px-4 text-slate-600 font-medium max-w-xs truncate">
                          {ret.reason || '-'}
                        </td>
                        <td className="py-3.5 px-4 text-center">
                          <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-emerald-50 text-emerald-800 border border-emerald-200">
                            {ret.status?.toUpperCase() || 'COMPLETED'}
                          </span>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>
        )}
      </div>

      {/* Modal 1: Invoice Detail Modal (Bottom Sheet on Mobile) */}
      {isDetailOpen && selectedSale && (
        <div className="fixed inset-0 z-50 flex items-end md:items-center justify-center bg-slate-900/60 backdrop-blur-xs p-0 md:p-4 animate-fade-in">
          <div className="bg-white rounded-t-3xl md:rounded-3xl shadow-2xl w-full max-w-md overflow-hidden flex flex-col max-h-[90dvh] md:max-h-[90vh]">
            <div className="px-6 py-4 border-b border-slate-100 flex items-center justify-between bg-slate-50">
              <div>
                <h3 className="text-base font-extrabold text-slate-900">
                  {isSimpleMode ? 'Detail Transaksi' : 'Rincian Faktur Penjualan'}
                </h3>
                <div className="flex items-center gap-2 mt-0.5">
                  <span className="font-mono text-xs font-bold text-teal-800">{selectedSale.invoice_number}</span>
                  {renderStatusBadge(selectedSale.payment_status)}
                </div>
              </div>
              <button
                onClick={() => setIsDetailOpen(false)}
                className="p-1 text-slate-400 hover:text-slate-600 rounded-lg cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="p-6 overflow-y-auto space-y-4 text-xs">
              <div className="grid grid-cols-2 gap-2 p-3 bg-slate-50 rounded-2xl border border-slate-100 text-slate-600">
                <div>Waktu: <span className="font-bold text-slate-800 tabular-nums">{selectedSale.created_at}</span></div>
                <div>Metode: <span className="font-bold text-slate-800">{selectedSale.payment_method}</span></div>
                <div>Kasir: <span className="font-bold text-slate-800">{selectedSale.cashier_name}</span></div>
                {(!isSimpleMode || selectedSale.customer_name !== 'Pelanggan Umum') && (
                  <div>Pelanggan: <span className="font-bold text-slate-800">{selectedSale.customer_name}</span></div>
                )}
                {getEffectiveRecipientMode() !== 'off' && selectedSale.recipient_name && (
                  <div className="col-span-2">
                    Penerima:{' '}
                    <span className="font-bold text-[#0F766E]">
                      {selectedSale.recipient_name}
                      {selectedSale.recipient_phone ? ` (${selectedSale.recipient_phone})` : ''}
                      {selectedSale.recipient_notes ? ` - ${selectedSale.recipient_notes}` : ''}
                    </span>
                  </div>
                )}
                {selectedSale.order_note && (
                  <div className="col-span-2">
                    Catatan: <span className="font-medium text-slate-800">{selectedSale.order_note}</span>
                  </div>
                )}
              </div>

              <div>
                <div className="font-bold text-slate-700 mb-2">Item Belanja:</div>
                <div className="divide-y divide-slate-100 border border-slate-100 rounded-xl overflow-hidden">
                  {selectedSale.items.map((item, idx) => (
                    <div key={idx} className="p-2.5 flex justify-between items-center bg-white">
                      <div>
                        <div className="font-bold text-slate-900">{item.product_name}</div>
                        {item.note && (
                          <div className="text-[11px] italic text-slate-500">Catatan: {item.note}</div>
                        )}
                        <div className="text-[11px] text-slate-500 tabular-nums">
                          {item.quantity} x Rp {item.unit_price.toLocaleString('id-ID')}
                        </div>
                      </div>
                      <div className="font-black text-slate-800 tabular-nums">
                        Rp {item.subtotal.toLocaleString('id-ID')}
                      </div>
                    </div>
                  ))}
                </div>
              </div>

              <div className="p-3 bg-slate-50 rounded-2xl border border-slate-100 space-y-1.5 tabular-nums">
                <div className="flex justify-between text-slate-600">
                  <span>Subtotal:</span>
                  <span>Rp {selectedSale.subtotal.toLocaleString('id-ID')}</span>
                </div>
                {selectedSale.discount_amount > 0 && (
                  <div className="flex justify-between text-rose-600 font-medium">
                    <span>Diskon:</span>
                    <span>-Rp {selectedSale.discount_amount.toLocaleString('id-ID')}</span>
                  </div>
                )}
                {(getEffectiveTaxConfig().taxEnabled || Number(selectedSale.tax_amount || 0) > 0) && (
                  <div className="flex justify-between text-slate-600">
                    <span>{getEffectiveTaxConfig().taxLabel}:</span>
                    <span>Rp {selectedSale.tax_amount.toLocaleString('id-ID')}</span>
                  </div>
                )}
                {Number(selectedSale.rounding_amount || 0) !== 0 && (
                  <div className="flex justify-between text-slate-600">
                    <span>{getEffectiveTaxConfig().roundingLabel}:</span>
                    <span>
                      {Number(selectedSale.rounding_amount) < 0 ? '-' : ''}Rp{' '}
                      {Math.abs(Number(selectedSale.rounding_amount)).toLocaleString('id-ID')}
                    </span>
                  </div>
                )}
                <div className="pt-2 border-t border-slate-200 flex justify-between font-black text-sm text-slate-900">
                  <span>TOTAL:</span>
                  <span className="text-[#0D9488]">Rp {selectedSale.grand_total.toLocaleString('id-ID')}</span>
                </div>
                <div className="flex justify-between text-slate-600 pt-1">
                  <span>Dibayar:</span>
                  <span className="font-bold">Rp {selectedSale.paid_amount.toLocaleString('id-ID')}</span>
                </div>
                {selectedSale.change_amount > 0 && (
                  <div className="flex justify-between text-slate-600">
                    <span>Kembali:</span>
                    <span>Rp {selectedSale.change_amount.toLocaleString('id-ID')}</span>
                  </div>
                )}
              </div>

              {(selectedSale.receivable ||
                selectedSale.payment_status === 'unpaid' ||
                selectedSale.payment_status === 'partially_paid') && (
                <div className="p-3 bg-amber-50 border border-amber-200 rounded-2xl space-y-1 text-amber-950 tabular-nums">
                  <div className="font-black text-[11px] uppercase tracking-wider text-amber-800">
                    Surat Pengakuan Hutang (Tempo)
                  </div>
                  <div className="flex justify-between">
                    <span>No. Surat:</span>
                    <span className="font-bold font-mono">
                      {selectedSale.receivable?.receivable_number || '-'}
                    </span>
                  </div>
                  <div className="flex justify-between">
                    <span>Jatuh Tempo:</span>
                    <span className="font-bold text-rose-700">
                      {selectedSale.receivable?.due_date
                        ? new Date(selectedSale.receivable.due_date).toLocaleDateString('id-ID')
                        : '-'}
                    </span>
                  </div>
                  <div className="flex justify-between font-black pt-1 border-t border-amber-200">
                    <span>Sisa Hutang:</span>
                    <span>
                      Rp{' '}
                      {Number(
                        selectedSale.receivable?.remaining_amount ??
                          Math.max(0, selectedSale.grand_total - selectedSale.paid_amount)
                      ).toLocaleString('id-ID')}
                    </span>
                  </div>
                </div>
              )}
            </div>

            <div className="p-4 border-t border-slate-100 bg-slate-50 space-y-2">
              <div className="grid grid-cols-5 gap-2">
                <button
                  type="button"
                  onClick={() => handlePrintReceipt(selectedSale)}
                  className="w-full min-h-[44px] py-2.5 px-1.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold flex items-center justify-center gap-1 shadow-xs transition-colors cursor-pointer"
                >
                  <Printer className="w-3.5 h-3.5 shrink-0" />
                  <span>Cetak</span>
                </button>
                <button
                  type="button"
                  onClick={() => handleDownloadReceipt(selectedSale)}
                  title="Unduh Gambar Struk (.PNG)"
                  aria-label="Unduh Gambar Struk (.PNG)"
                  className="w-full min-h-[44px] py-2.5 px-1.5 bg-sky-50 hover:bg-sky-100 text-sky-800 border border-sky-200 rounded-xl text-xs font-bold flex items-center justify-center gap-1 transition-colors cursor-pointer"
                >
                  <Download className="w-3.5 h-3.5 text-sky-700 shrink-0" />
                  <span>Unduh</span>
                </button>
                <button
                  type="button"
                  onClick={() => handleShareWhatsApp(selectedSale)}
                  title="Bagikan Teks Struk ke WhatsApp"
                  aria-label="Bagikan Teks Struk ke WhatsApp"
                  className="w-full min-h-[44px] py-2.5 px-1.5 bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 rounded-xl text-xs font-bold flex items-center justify-center gap-1 transition-colors cursor-pointer"
                >
                  <Share2 className="w-3.5 h-3.5 text-emerald-600 shrink-0" />
                  <span>Bagikan</span>
                </button>
                <button
                  type="button"
                  onClick={() => handleDownloadInvoiceA4(selectedSale)}
                  title="Unduh / Cetak Faktur A4 (PDF)"
                  aria-label="Unduh / Cetak Faktur A4 (PDF)"
                  className="w-full min-h-[44px] py-2.5 px-1.5 bg-indigo-50 hover:bg-indigo-100 text-indigo-800 border border-indigo-200 rounded-xl text-xs font-bold flex items-center justify-center gap-1 transition-colors cursor-pointer"
                >
                  <FileText className="w-3.5 h-3.5 text-indigo-600 shrink-0" />
                  <span>Faktur</span>
                </button>
                <button
                  type="button"
                  onClick={() => setSelectedSale(null)}
                  className="w-full min-h-[44px] py-2.5 px-1.5 bg-slate-200/70 hover:bg-slate-200 text-slate-700 rounded-xl text-xs font-bold flex items-center justify-center transition-colors cursor-pointer"
                >
                  Tutup
                </button>
              </div>
              {!isSimpleMode && (
                <button
                  type="button"
                  onClick={() => handleOpenReturnModal(selectedSale)}
                  className="w-full min-h-[40px] py-2 px-3 bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 rounded-xl text-xs font-bold flex items-center justify-center gap-1.5 transition-colors cursor-pointer"
                >
                  <RotateCcw className="w-3.5 h-3.5" />
                  <span>Ajukan Retur Transaksi</span>
                </button>
              )}
            </div>
          </div>
        </div>
      )}

      {/* Modal 2: Interactive Sales Return Modal */}
      {isReturnModalOpen && returnLookupData && (
        <div className="fixed inset-0 z-60 flex items-end md:items-center justify-center bg-slate-900/60 backdrop-blur-xs p-0 md:p-4 animate-fade-in">
          <div className="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden flex flex-col max-h-[92vh] border border-slate-100">
            <div className="px-6 py-4 border-b border-slate-100 flex items-center justify-between bg-rose-50/50">
              <div className="flex items-center space-x-2">
                <RotateCcw className="w-5 h-5 text-rose-600" />
                <div>
                  <h3 className="text-base font-extrabold text-slate-900">Proses Retur & Refund Penjualan</h3>
                  <span className="font-mono text-xs font-bold text-rose-700">{returnLookupData.invoice_number}</span>
                </div>
              </div>
              <button
                onClick={() => setIsReturnModalOpen(false)}
                className="p-1 text-slate-400 hover:text-slate-600 rounded-lg cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={handleProcessReturn} className="p-6 overflow-y-auto space-y-4 text-xs">
              <div className="p-3 bg-slate-50 rounded-2xl border border-slate-100 space-y-1">
                <div className="flex justify-between">
                  <span className="text-slate-500">Pelanggan:</span>
                  <span className="font-bold text-slate-800">{returnLookupData.customer_name}</span>
                </div>
                <div className="flex justify-between">
                  <span className="text-slate-500">Nilai Transaksi Asal:</span>
                  <span className="font-bold text-slate-800 tabular-nums">Rp {returnLookupData.grand_total.toLocaleString('id-ID')}</span>
                </div>
              </div>

              <div>
                <label className="block text-xs font-bold text-slate-700 mb-2">Pilih Item & Jumlah Kuantitas Retur</label>
                <div className="space-y-2.5">
                  {returnLookupData.items.map((item: any) => {
                    const currentQty = returnQuantities[item.sale_item_id] || 0;
                    return (
                      <div
                        key={item.sale_item_id}
                        className={`p-3 rounded-2xl border transition-all ${
                          currentQty > 0 ? 'border-rose-300 bg-rose-50/20' : 'border-slate-200 bg-white'
                        }`}
                      >
                        <div className="flex justify-between items-start">
                          <div>
                            <div className="font-bold text-slate-900">{item.product_name}</div>
                            <div className="text-[10px] text-slate-400 font-mono">
                              Beli: {item.purchased_qty} {item.unit_name} • Sudah diretur: {item.already_returned_qty}
                            </div>
                            <div className="text-xs font-bold text-[#0D9488] mt-0.5 tabular-nums">
                              Rp {item.unit_price.toLocaleString('id-ID')} / {item.unit_name}
                            </div>
                          </div>

                          <div className="flex items-center space-x-1">
                            <span className="text-[10px] text-slate-500 mr-1">Retur:</span>
                            <FormattedNumberInput
                              min={0}
                              max={item.max_returnable_qty}
                              value={currentQty}
                              onChange={(val) => {
                                const clamped = Math.min(item.max_returnable_qty, Math.max(0, val));
                                setReturnQuantities({
                                  ...returnQuantities,
                                  [item.sale_item_id]: clamped,
                                });
                              }}
                              className="w-16 px-2 py-1 border border-slate-300 rounded-lg text-center font-bold text-xs focus:ring-2 focus:ring-rose-500 outline-none tabular-nums"
                            />
                            <span className="text-[10px] font-bold text-slate-500">{item.unit_name}</span>
                          </div>
                        </div>

                        {currentQty > 0 && (
                          <div className="mt-2 pt-2 border-t border-dashed border-rose-200 flex justify-between items-center text-[11px]">
                            <span className="text-slate-500">Nilai Pengembalian:</span>
                            <span className="font-black text-rose-600 tabular-nums">
                              Rp {(currentQty * item.unit_price).toLocaleString('id-ID')}
                            </span>
                          </div>
                        )}
                      </div>
                    );
                  })}
                </div>
              </div>

              {/* Refund Method & Reason */}
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2">
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">Metode Pengembalian Dana</label>
                  <select
                    value={refundMethod}
                    onChange={(e: any) => setRefundMethod(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold text-slate-800 focus:ring-2 focus:ring-rose-500 bg-white outline-none cursor-pointer"
                  >
                    <option value="cash">Uang Tunai (Cash Refund)</option>
                    <option value="bank_transfer">Transfer Bank (BCA / Mandiri)</option>
                    <option value="store_credit">Kredit Toko (Store Credit / Saldo)</option>
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">Alasan Retur Barang</label>
                  <input
                    type="text"
                    required
                    value={generalReason}
                    onChange={(e) => setGeneralReason(e.target.value)}
                    placeholder="Contoh: Barang cacat pabrik"
                    className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-medium focus:ring-2 focus:ring-rose-500 outline-none"
                  />
                </div>
              </div>

              {/* Total Refund Summary */}
              <div className="p-4 bg-rose-50 rounded-2xl border border-rose-200 flex justify-between items-center tabular-nums">
                <div>
                  <span className="text-xs font-bold text-slate-700 block">Total Pengembalian Dana (Refund):</span>
                  <span className="text-[10px] text-slate-500">Stok fisik barang otomatis direstorasi ke kartu stok.</span>
                </div>
                <span className="text-lg font-black text-rose-700">
                  Rp {calculateTotalRefund().toLocaleString('id-ID')}
                </span>
              </div>

              {/* Actions */}
              <div className="flex items-center justify-end space-x-2 pt-3 border-t border-slate-100">
                <button
                  type="button"
                  onClick={() => setIsReturnModalOpen(false)}
                  className="px-4 py-2 border border-slate-200 text-slate-600 rounded-xl text-xs font-bold hover:bg-slate-50 cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={isSubmittingReturn || calculateTotalRefund() === 0}
                  className="px-4 py-2 bg-rose-600 hover:bg-rose-700 disabled:bg-slate-300 text-white rounded-xl text-xs font-bold shadow-md shadow-rose-900/20 cursor-pointer flex items-center space-x-1.5"
                >
                  <RotateCcw className="w-3.5 h-3.5" />
                  <span>{isSubmittingReturn ? 'Memproses Retur...' : 'Konfirmasi Retur & Restorasi Stok'}</span>
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Modal Ekspor Laporan Excel / CSV */}
      <ExportReportModal
        isOpen={isExportModalOpen}
        onClose={() => setIsExportModalOpen(false)}
        defaultType="sales"
      />
    </div>
  );
};
