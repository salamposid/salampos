import React, { useState, useEffect } from 'react';
import { FormattedNumberInput } from '../../components/common/FormattedNumberInput';
import { PurchaseReturnPanel } from './PurchaseReturnPanel';
import {
  Truck,
  Plus,
  RefreshCw,
  Search,
  CheckCircle2,
  Clock,
  AlertCircle,
  Building2,
  FileText,
  Boxes,
  DollarSign,
  Calendar,
  X,
  ChevronRight,
  ShieldCheck,
  PackageCheck,
  Hash,
  Phone,
  Mail,
  MapPin,
  Trash2,
  Receipt,
  Pencil,
  Eye,
  Power,
  ShoppingBag,
} from 'lucide-react';
import {
  procurementService,
  type SupplierItem,
  type PurchaseOrderRecord,
  type GoodsReceiptRecord,
  type SupplierInvoiceRecord,
} from '../../services/api/procurementService';
import { inventoryService } from '../../services/api/inventoryService';
import { catalogService } from '../../services/api/catalogService';
import { QuickPurchaseModal } from './QuickPurchaseModal';
import { QuickPurchaseHistorySection } from './QuickPurchaseHistorySection';
import { useExperience } from '../../hooks/useExperience';
import {
  QuickCreateProductModal,
  type CreatedQuickProductOption,
} from '../catalog/QuickCreateProductModal';

export const ProcurementScreen: React.FC = () => {
  const { hasFeature } = useExperience();
  const canPo = hasFeature('procurement.purchase_order');
  const canGrn = hasFeature('procurement.goods_receipt');
  const canSuppliers = hasFeature('procurement.suppliers');
  const canInvoices = hasFeature('procurement.supplier_invoice');

  const [activeTab, setActiveTab] = useState<'orders' | 'receipts' | 'returns' | 'quickPurchases' | 'suppliers' | 'invoices'>(() =>
    hasFeature('procurement.purchase_order') ? 'orders' : 'quickPurchases'
  );
  const [quickPurchaseRefreshKey, setQuickPurchaseRefreshKey] = useState(0);
  const [isLoading, setIsLoading] = useState(false);
  const [notification, setNotification] = useState<string | null>(null);

  // Data lists
  const [orders, setOrders] = useState<PurchaseOrderRecord[]>([]);
  const [receipts, setReceipts] = useState<GoodsReceiptRecord[]>([]);
  const [suppliers, setSuppliers] = useState<SupplierItem[]>([]);
  const [invoices, setInvoices] = useState<SupplierInvoiceRecord[]>([]);
  const [warehouses, setWarehouses] = useState<any[]>([]);
  const [catalogVariants, setCatalogVariants] = useState<any[]>([]);
  const [isQuickCreateProductOpen, setIsQuickCreateProductOpen] = useState(false);

  // Search & Filters
  const [searchQuery, setSearchQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState<string>('all');

  // Modals
  const [isPoModalOpen, setIsPoModalOpen] = useState(false);
  const [isQuickPurchaseOpen, setIsQuickPurchaseOpen] = useState(false);
  const [isReceiptModalOpen, setIsReceiptModalOpen] = useState(false);
  const [isSupplierModalOpen, setIsSupplierModalOpen] = useState(false);
  const [isInvoiceModalOpen, setIsInvoiceModalOpen] = useState(false);
  const [selectedPoForReceipt, setSelectedPoForReceipt] = useState<PurchaseOrderRecord | null>(null);

  // New Invoice Form
  const [invSupplierId, setInvSupplierId] = useState<number | ''>('');
  const [invPoId, setInvPoId] = useState<number | ''>('');
  const [invSupplierInvoiceNumber, setInvSupplierInvoiceNumber] = useState('');
  const [invInvoiceDate, setInvInvoiceDate] = useState<string>(new Date().toISOString().split('T')[0]);
  const [invDueDate, setInvDueDate] = useState<string>('');
  const [invDiscountAmount, setInvDiscountAmount] = useState<number>(0);
  const [invTaxAmount, setInvTaxAmount] = useState<number>(0);
  const [invNotes, setInvNotes] = useState('');
  const [invItems, setInvItems] = useState<
    Array<{
      product_variant_id: number;
      product_name: string;
      quantity: number;
      unit_price: number;
      discount_amount: number;
      tax_rate: number;
    }>
  >([]);

  // New PO Form
  const [newPoSupplierId, setNewPoSupplierId] = useState<number | ''>('');
  const [newPoExpectedDate, setNewPoExpectedDate] = useState<string>('');
  const [newPoNotes, setNewPoNotes] = useState<string>('');
  const [newPoItems, setNewPoItems] = useState<
    Array<{
      product_variant_id: number;
      product_name: string;
      unit_name: string;
      ordered_qty: number;
      unit_price: number;
    }>
  >([]);

  // New Goods Receipt Form
  const [grWarehouseId, setGrWarehouseId] = useState<number>(1);
  const [grDeliveryOrderNumber, setGrDeliveryOrderNumber] = useState<string>('');
  const [grLandedCost, setGrLandedCost] = useState<number>(0);
  const [grNotes, setGrNotes] = useState<string>('');
  const [grItems, setGrItems] = useState<
    Array<{
      purchase_order_item_id: number;
      product_name: string;
      ordered_qty: number;
      already_received_qty: number;
      received_qty: number;
      rejected_qty: number;
      unit_cost: number;
    }>
  >([]);

  // New / Edit Supplier Form & Detail Modal
  const [editingSupplier, setEditingSupplier] = useState<SupplierItem | null>(null);
  const [supplierName, setSupplierName] = useState('');
  const [supplierCompany, setSupplierCompany] = useState('');
  const [supplierPhone, setSupplierPhone] = useState('');
  const [supplierEmail, setSupplierEmail] = useState('');
  const [supplierAddress, setSupplierAddress] = useState('');
  const [supplierPaymentTerms, setSupplierPaymentTerms] = useState<number>(30);
  const [supplierCreditLimit, setSupplierCreditLimit] = useState<number>(10000000);
  const [isSupplierDetailOpen, setIsSupplierDetailOpen] = useState(false);
  const [isLoadingSupplierDetail, setIsLoadingSupplierDetail] = useState(false);
  const [supplierDetail, setSupplierDetail] = useState<{
    supplier: SupplierItem;
    summary: {
      total_orders: number;
      total_ordered_amount: number;
      total_invoices: number;
      outstanding_amount: number;
      can_hard_delete: boolean;
    };
    recent_orders: Array<{ id: number; po_number: string; po_date: string; total_amount: number; status: string }>;
    recent_invoices: Array<{
      id: number;
      invoice_number: string;
      supplier_invoice_number: string;
      invoice_date: string;
      due_date: string;
      total_amount: number;
      outstanding_amount: number;
      status: string;
    }>;
  } | null>(null);

  const loadData = async () => {
    setIsLoading(true);
    try {
      // 1. Load Suppliers (hanya jika memiliki fitur supplier/PO)
      if (canSuppliers || canPo) {
        const suppData = await procurementService.getSuppliers(undefined, true);
        setSuppliers(suppData);
      } else {
        setSuppliers([]);
      }

      // 2. Load POs
      if (canPo || canGrn || canInvoices) {
        const poData = await procurementService.getPurchaseOrders();
        setOrders(poData);
      } else {
        setOrders([]);
      }

      // 3. Load Receipts
      if (canGrn) {
        const receiptData = await procurementService.getGoodsReceipts();
        setReceipts(receiptData);
      } else {
        setReceipts([]);
      }

      // 4. Load Warehouses & Catalog (hanya jika fitur PO atau GRN aktif)
      if (canPo || canGrn) {
        const whData = await inventoryService.getWarehouses();
        if (whData && whData.length > 0) {
          setWarehouses(whData);
          setGrWarehouseId(whData[0].id);
        }

        const prods = await catalogService.getPosProducts();
        setCatalogVariants(prods);
      }

      // 5. Load Invoices
      if (canInvoices) {
        const invData = await procurementService.getSupplierInvoices();
        setInvoices(invData);
      } else {
        setInvoices([]);
      }
    } catch (err: any) {
      console.warn('Gagal memuat data procurement:', err);
    } finally {
      setIsLoading(false);
    }
  };

  useEffect(() => {
    const allowed: Array<'orders' | 'receipts' | 'returns' | 'quickPurchases' | 'suppliers' | 'invoices'> = [];
    if (canPo) allowed.push('orders');
    if (canGrn) {
      allowed.push('receipts');
      allowed.push('returns');
    }
    if (canInvoices) allowed.push('invoices');
    if (canSuppliers) allowed.push('suppliers');
    allowed.push('quickPurchases');

    if (!allowed.includes(activeTab)) {
      setActiveTab(allowed[0]);
    }
  }, [activeTab, canPo, canGrn, canInvoices, canSuppliers]);

  useEffect(() => {
    loadData();
  }, [canPo, canGrn, canInvoices, canSuppliers]);

  const showNotification = (msg: string) => {
    setNotification(msg);
    setTimeout(() => setNotification(null), 4000);
  };

  const handleSelectPoForInvoice = (poId: number | '') => {
    setInvPoId(poId);
    if (!poId) return;

    const po = orders.find((o) => o.id === Number(poId));
    if (po) {
      if (!invSupplierId) setInvSupplierId(po.supplier_id);
      if (po.supplier?.payment_terms_days) {
        const d = new Date(invInvoiceDate);
        d.setDate(d.getDate() + Number(po.supplier.payment_terms_days));
        setInvDueDate(d.toISOString().split('T')[0]);
      }
      const mapped = (po.items || []).map((pi) => ({
        product_variant_id: pi.product_variant_id,
        product_name: formatPoVariantName(pi),
        quantity: Number(pi.ordered_qty || 1),
        unit_price: Number(pi.unit_price || 0),
        discount_amount: 0,
        tax_rate: 11,
      }));
      setInvItems(mapped);
    }
  };

  const handleCreateInvoice = async () => {
    if (!invSupplierId) {
      alert('Pilih pemasok / supplier terlebih dahulu.');
      return;
    }
    if (!invSupplierInvoiceNumber.trim()) {
      alert('Nomor faktur asli dari supplier wajib diisi.');
      return;
    }
    if (!invDueDate) {
      alert('Tanggal jatuh tempo wajib diisi.');
      return;
    }
    if (invItems.length === 0) {
      alert('Tambahkan minimal 1 item barang yang ditagihkan.');
      return;
    }

    try {
      setIsLoading(true);
      await procurementService.createSupplierInvoice({
        supplier_id: Number(invSupplierId),
        purchase_order_id: invPoId ? Number(invPoId) : undefined,
        supplier_invoice_number: invSupplierInvoiceNumber,
        invoice_date: invInvoiceDate,
        due_date: invDueDate,
        discount_amount: invDiscountAmount,
        tax_amount: invTaxAmount,
        notes: invNotes,
        items: invItems.map((item) => ({
          product_variant_id: item.product_variant_id,
          quantity: item.quantity,
          unit_price: item.unit_price,
          discount_amount: item.discount_amount,
          tax_rate: item.tax_rate,
        })),
      });

      showNotification(`Faktur tagihan ${invSupplierInvoiceNumber} berhasil dicatat dan utang usaha diterbitkan.`);
      setIsInvoiceModalOpen(false);
      await loadData();
    } catch (err: any) {
      alert(err.message || 'Gagal menyimpan faktur tagihan supplier.');
    } finally {
      setIsLoading(false);
    }
  };

  // Helper formatting rupiah
  const formatRupiah = (val: number) => {
    return 'Rp ' + Number(val || 0).toLocaleString('id-ID');
  };

  const formatDateId = (val?: string | null) => {
    if (!val) return '';
    const d = new Date(val);
    if (Number.isNaN(d.getTime())) return val;
    return d.toLocaleDateString('id-ID', {
      day: '2-digit',
      month: 'short',
      year: 'numeric',
    });
  };

  const getVariantId = (item: any): number => Number(item?.product_variant_id || item?.id || 0);

  const getVariantDisplayName = (item: any): string => {
    if (!item) return 'Produk';
    if (item.product_name) {
      return item.variant_name && item.variant_name !== 'Default'
        ? `${item.product_name} (${item.variant_name})`
        : item.product_name;
    }
    return item.name || item.variant_name || item.sku || `Produk #${getVariantId(item)}`;
  };

  const formatPoVariantName = (item: any): string => {
    const pName = item?.variant?.product?.name || item?.variant?.product?.product_name;
    const vName = item?.variant?.variant_name;
    if (pName && vName && vName !== 'Default') return `${pName} (${vName})`;
    if (pName) return pName;
    const fromCatalog = catalogVariants.find((cv) => getVariantId(cv) === Number(item?.product_variant_id));
    if (fromCatalog) return getVariantDisplayName(fromCatalog);
    return vName || `Produk #${item?.product_variant_id || ''}`;
  };

  // Open Receive Goods Modal
  const handleOpenReceiptModal = (po: PurchaseOrderRecord) => {
    setSelectedPoForReceipt(po);
    setGrDeliveryOrderNumber(`DO-${po.po_number.replace('PO-', '')}`);
    setGrLandedCost(0);
    setGrNotes('');

    // Prepopulate GR items from PO items
    const initialItems = (po.items || []).map((item) => {
      const ordered = Number(item.ordered_qty || 0);
      const prevReceived = Number(item.received_qty || 0);
      const remaining = Math.max(0, ordered - prevReceived);

      return {
        purchase_order_item_id: item.id || 0,
        product_name: formatPoVariantName(item),
        ordered_qty: ordered,
        already_received_qty: prevReceived,
        received_qty: remaining, // default menerima seluruh sisa
        rejected_qty: 0,
        unit_cost: Number(item.unit_price || 0),
      };
    });

    setGrItems(initialItems);
    setIsReceiptModalOpen(true);
  };

  // Submit Goods Receipt
  const handleProcessGoodsReceipt = async () => {
    if (!selectedPoForReceipt) return;

    if (!grWarehouseId) {
      alert('Silakan pilih gudang penerimaan.');
      return;
    }

    const validItems = grItems.filter((i) => i.received_qty > 0);
    if (validItems.length === 0) {
      alert('Harap masukkan minimal satu item yang diterima fisik.');
      return;
    }

    try {
      setIsLoading(true);
      await procurementService.receiveGoods({
        purchase_order_id: selectedPoForReceipt.id,
        warehouse_id: grWarehouseId,
        delivery_order_number: grDeliveryOrderNumber,
        landed_cost: grLandedCost,
        notes: grNotes,
        items: validItems.map((i) => ({
          purchase_order_item_id: i.purchase_order_item_id,
          received_qty: i.received_qty,
          rejected_qty: i.rejected_qty,
          unit_cost: i.unit_cost,
        })),
      });

      showNotification(`Sukses! Barang fisik berhasil diterima ke gudang dan stok otomatis bertambah.`);
      setIsReceiptModalOpen(false);
      setSelectedPoForReceipt(null);
      loadData();
    } catch (err: any) {
      alert(`Gagal memproses penerimaan barang: ${err.message}`);
    } finally {
      setIsLoading(false);
    }
  };

  // Add Item to New PO
  const handleAddPoItem = (variantId: number) => {
    const found = catalogVariants.find((v) => getVariantId(v) === variantId);
    if (!found) return;

    const resolvedId = getVariantId(found);
    // Check if already in list
    const existing = newPoItems.find((item) => item.product_variant_id === resolvedId);
    if (existing) {
      setNewPoItems(
        newPoItems.map((item) =>
          item.product_variant_id === resolvedId
            ? { ...item, ordered_qty: item.ordered_qty + 1 }
            : item
        )
      );
    } else {
      setNewPoItems([
        ...newPoItems,
        {
          product_variant_id: resolvedId,
          product_name: getVariantDisplayName(found),
          unit_name: found.unit_symbol || found.unit || 'Pcs',
          ordered_qty: 10,
          unit_price: Number(found.cost_price || found.price * 0.75 || 10000),
        },
      ]);
    }
  };

  // Submit New PO
  const handleCreatePo = async () => {
    if (!newPoSupplierId) {
      alert('Silakan pilih rekanan supplier.');
      return;
    }
    if (newPoItems.length === 0) {
      alert('Harap tambahkan minimal 1 item barang yang dipesan.');
      return;
    }

    try {
      setIsLoading(true);
      await procurementService.createPurchaseOrder({
        supplier_id: Number(newPoSupplierId),
        expected_delivery_date: newPoExpectedDate || undefined,
        notes: newPoNotes || undefined,
        items: newPoItems.map((item) => ({
          product_variant_id: item.product_variant_id,
          ordered_qty: item.ordered_qty,
          unit_price: item.unit_price,
        })),
      });

      showNotification('Purchase Order (PO) berhasil diterbitkan dengan status Disetujui!');
      setIsPoModalOpen(false);
      setNewPoItems([]);
      setNewPoNotes('');
      setNewPoExpectedDate('');
      loadData();
    } catch (err: any) {
      alert(`Gagal membuat PO: ${err.message}`);
    } finally {
      setIsLoading(false);
    }
  };

  const activeSuppliers = suppliers.filter((s) => s.is_active);

  const handleOpenCreateSupplierModal = () => {
    setEditingSupplier(null);
    setSupplierName('');
    setSupplierCompany('');
    setSupplierPhone('');
    setSupplierEmail('');
    setSupplierAddress('');
    setSupplierPaymentTerms(30);
    setSupplierCreditLimit(10000000);
    setIsSupplierModalOpen(true);
  };

  const handleOpenEditSupplierModal = (supplier: SupplierItem) => {
    setEditingSupplier(supplier);
    setSupplierName(supplier.name || '');
    setSupplierCompany(supplier.company_name || '');
    setSupplierPhone(supplier.phone || '');
    setSupplierEmail(supplier.email || '');
    setSupplierAddress(supplier.address || '');
    setSupplierPaymentTerms(Number(supplier.payment_terms_days || 0));
    setSupplierCreditLimit(Number(supplier.credit_limit || 0));
    setIsSupplierModalOpen(true);
  };

  // Submit New or Updated Supplier
  const handleSaveSupplier = async () => {
    if (!supplierName.trim()) {
      alert('Nama pemasok wajib diisi.');
      return;
    }

    try {
      setIsLoading(true);
      const payload = {
        name: supplierName.trim(),
        company_name: supplierCompany.trim() || undefined,
        phone: supplierPhone.trim() || undefined,
        email: supplierEmail.trim() || undefined,
        address: supplierAddress.trim() || undefined,
        payment_terms_days: supplierPaymentTerms,
        credit_limit: supplierCreditLimit,
      };

      if (editingSupplier) {
        await procurementService.updateSupplier(editingSupplier.id, payload);
        showNotification(`Data supplier "${supplierName}" berhasil diperbarui.`);
      } else {
        await procurementService.createSupplier(payload);
        showNotification(`Supplier "${supplierName}" berhasil didaftarkan.`);
      }

      setIsSupplierModalOpen(false);
      setEditingSupplier(null);
      loadData();
    } catch (err: any) {
      const msg = err?.response?.data?.detail || err?.response?.data?.message || err.message;
      alert(`Gagal menyimpan supplier: ${msg}`);
    } finally {
      setIsLoading(false);
    }
  };

  const handleToggleSupplierStatus = async (supplier: SupplierItem) => {
    const actionLabel = supplier.is_active ? 'menonaktifkan' : 'mengaktifkan kembali';
    if (!window.confirm(`Yakin ingin ${actionLabel} supplier "${supplier.name}"?`)) return;

    try {
      setIsLoading(true);
      await procurementService.toggleSupplierStatus(supplier.id);
      showNotification(
        supplier.is_active
          ? `Supplier "${supplier.name}" berhasil dinonaktifkan.`
          : `Supplier "${supplier.name}" berhasil diaktifkan kembali.`
      );
      await loadData();
    } catch (err: any) {
      alert(err?.response?.data?.detail || err?.message || 'Gagal mengubah status supplier.');
    } finally {
      setIsLoading(false);
    }
  };

  const handleDeleteSupplier = async (supplier: SupplierItem) => {
    if (
      !window.confirm(
        `Hapus permanen (Hard Delete) supplier "${supplier.name}"?\n\nCatatan: Hanya supplier yang belum pernah memiliki transaksi (PO/GRN/Faktur) yang dapat dihapus permanen.`
      )
    ) {
      return;
    }

    try {
      setIsLoading(true);
      await procurementService.deleteSupplier(supplier.id);
      showNotification(`Supplier "${supplier.name}" berhasil dihapus permanen.`);
      setIsSupplierDetailOpen(false);
      await loadData();
    } catch (err: any) {
      const msg = err?.response?.data?.detail || err?.response?.data?.message || err.message;
      alert(msg || 'Gagal menghapus supplier.');
    } finally {
      setIsLoading(false);
    }
  };

  const handleOpenSupplierDetail = async (supplier: SupplierItem) => {
    setIsSupplierDetailOpen(true);
    setIsLoadingSupplierDetail(true);
    setSupplierDetail(null);
    try {
      const detail = await procurementService.getSupplierDetail(supplier.id);
      setSupplierDetail(detail);
    } catch (err: any) {
      alert(err?.response?.data?.detail || err?.message || 'Gagal memuat riwayat supplier.');
      setIsSupplierDetailOpen(false);
    } finally {
      setIsLoadingSupplierDetail(false);
    }
  };

  // Calculate PO Total
  const calculatePoTotal = () => {
    return newPoItems.reduce((acc, item) => acc + item.ordered_qty * item.unit_price, 0);
  };

  return (
    <div className="flex-1 flex flex-col h-full bg-slate-50 p-4 sm:p-6 lg:p-8 overflow-y-auto font-sans">
      <div className="max-w-7xl mx-auto w-full space-y-6">
        {/* Notification Banner */}
        {notification && (
          <div className="p-3 bg-emerald-50 border border-emerald-200 rounded-xl text-xs font-semibold text-emerald-800 flex items-center space-x-2 animate-fade-in">
            <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" />
            <span>{notification}</span>
          </div>
        )}

        {/* Header */}
        <div className="flex flex-col sm:flex-row sm:items-center justify-between pb-4 border-b border-slate-200 gap-4">
          <div>
            <h1 className="text-xl sm:text-2xl font-black text-slate-900 tracking-tight flex items-center space-x-2">
              <Truck className="w-6 h-6 text-[#0D9488]" />
              <span>Pengadaan &amp; Pembelian (PO)</span>
            </h1>
            <p className="text-xs sm:text-sm text-slate-500 mt-1">
              Kelola Purchase Order (PO) pemasok, surat jalan penerimaan barang fisik (GRN), dan alokasi landed cost ke HPP.
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-2 self-start sm:self-auto">
            <button
              onClick={loadData}
              disabled={isLoading}
              className="p-2.5 bg-white border border-slate-200 hover:border-teal-400 rounded-xl text-slate-600 transition-colors shadow-xs cursor-pointer"
              title="Segarkan Data"
            >
              <RefreshCw className={`w-4 h-4 ${isLoading ? 'animate-spin text-[#0D9488]' : ''}`} />
            </button>

            <button
              onClick={handleOpenCreateSupplierModal}
              className="px-3.5 py-2.5 bg-white border border-slate-300 hover:bg-slate-50 text-slate-800 rounded-xl text-xs font-bold shadow-xs flex items-center space-x-1.5 transition-all cursor-pointer"
            >
              <Building2 className="w-4 h-4 text-slate-600" />
              <span>Pemasok Baru</span>
            </button>

            <button
              type="button"
              onClick={() => setIsQuickPurchaseOpen(true)}
              className="px-3.5 py-2.5 bg-teal-50 border border-teal-300 hover:bg-teal-100 text-teal-900 rounded-xl text-xs font-bold shadow-xs flex items-center space-x-1.5 transition-all cursor-pointer"
            >
              <Plus className="w-4 h-4 text-[#0D9488]" />
              <span>Pembelian Cepat</span>
            </button>

            <button
              onClick={() => {
                setInvItems([]);
                setInvSupplierId('');
                setInvPoId('');
                setInvSupplierInvoiceNumber('');
                setInvInvoiceDate(new Date().toISOString().split('T')[0]);
                const d = new Date();
                d.setDate(d.getDate() + 30);
                setInvDueDate(d.toISOString().split('T')[0]);
                setInvDiscountAmount(0);
                setInvTaxAmount(0);
                setInvNotes('');
                setIsInvoiceModalOpen(true);
              }}
              className="px-3.5 py-2.5 bg-white border border-slate-300 hover:bg-slate-50 text-slate-800 rounded-xl text-xs font-bold shadow-xs flex items-center space-x-1.5 transition-all cursor-pointer"
            >
              <Receipt className="w-4 h-4 text-teal-700" />
              <span>Catat Tagihan (Bill)</span>
            </button>

            <button
              onClick={() => {
                setNewPoItems([]);
                setIsPoModalOpen(true);
              }}
              className="px-4 py-2.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold shadow-md shadow-teal-900/20 flex items-center space-x-1.5 transition-all cursor-pointer"
            >
              <Plus className="w-4 h-4" />
              <span>Terbitkan PO Baru</span>
            </button>
          </div>
        </div>

        {/* Tab Switcher & Search Bar */}
        <div className="flex flex-col xl:flex-row xl:items-center justify-between gap-3">
          <div className="inline-flex flex-wrap bg-white p-1 rounded-2xl border border-slate-200 shadow-2xs gap-1">
            {canPo && (
              <button
                type="button"
                onClick={() => setActiveTab('orders')}
                className={`px-4 py-2 rounded-xl text-xs font-bold transition-all flex items-center space-x-2 whitespace-nowrap cursor-pointer ${
                  activeTab === 'orders'
                    ? 'bg-[#0D9488] text-white shadow-xs'
                    : 'text-slate-600 hover:text-slate-900'
                }`}
              >
                <FileText className="w-4 h-4" />
                <span className="tabular-nums">Purchase Orders ({orders.length})</span>
              </button>
            )}

            {canGrn && (
              <button
                type="button"
                onClick={() => setActiveTab('receipts')}
                className={`px-4 py-2 rounded-xl text-xs font-bold transition-all flex items-center space-x-2 whitespace-nowrap cursor-pointer ${
                  activeTab === 'receipts'
                    ? 'bg-[#0D9488] text-white shadow-xs'
                    : 'text-slate-600 hover:text-slate-900'
                }`}
              >
                <Boxes className="w-4 h-4" />
                <span className="tabular-nums">Penerimaan Barang / GRN ({receipts.length})</span>
              </button>
            )}

            {canInvoices && (
              <button
                type="button"
                onClick={() => setActiveTab('invoices')}
                className={`px-4 py-2 rounded-xl text-xs font-bold transition-all flex items-center space-x-2 whitespace-nowrap cursor-pointer ${
                  activeTab === 'invoices'
                    ? 'bg-[#0D9488] text-white shadow-xs'
                    : 'text-slate-600 hover:text-slate-900'
                }`}
              >
                <Receipt className="w-4 h-4" />
                <span className="tabular-nums">Tagihan Supplier / Bills ({invoices.length})</span>
              </button>
            )}

            {canSuppliers && (
              <button
                type="button"
                onClick={() => setActiveTab('suppliers')}
                className={`px-4 py-2 rounded-xl text-xs font-bold transition-all flex items-center space-x-2 whitespace-nowrap cursor-pointer ${
                  activeTab === 'suppliers'
                    ? 'bg-[#0D9488] text-white shadow-xs'
                    : 'text-slate-600 hover:text-slate-900'
                }`}
              >
                <Building2 className="w-4 h-4" />
                <span className="tabular-nums">Daftar Supplier ({suppliers.length})</span>
              </button>
            )}

            <button
              type="button"
              onClick={() => setActiveTab('quickPurchases')}
              className={`px-4 py-2 rounded-xl text-xs font-bold transition-all flex items-center space-x-2 whitespace-nowrap cursor-pointer ${
                activeTab === 'quickPurchases'
                  ? 'bg-[#0D9488] text-white shadow-xs'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              <ShoppingBag className="w-4 h-4" />
              <span>Pembelian Cepat</span>
            </button>

            {canGrn && (
              <button
                type="button"
                onClick={() => setActiveTab('returns')}
                className={`px-4 py-2 rounded-xl text-xs font-bold transition-all flex items-center space-x-2 whitespace-nowrap cursor-pointer ${
                  activeTab === 'returns'
                    ? 'bg-[#0D9488] text-white shadow-xs'
                    : 'text-slate-600 hover:text-slate-900'
                }`}
              >
                <Truck className="w-4 h-4" />
                <span>Retur Pembelian</span>
              </button>
            )}
          </div>

          {/* Search Bar */}
          {activeTab !== 'quickPurchases' && activeTab !== 'returns' && (
          <div className="relative min-w-[260px]">
            <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
            <input
              type="text"
              placeholder="Cari PO, supplier, atau nomor faktur..."
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              className="w-full pl-9 pr-8 py-2 text-xs bg-white border border-slate-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500"
            />
            {searchQuery && (
              <button
                type="button"
                onClick={() => setSearchQuery('')}
                aria-label="Hapus pencarian"
                className="absolute right-2.5 top-1/2 -translate-y-1/2 p-0.5 rounded-full text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors cursor-pointer"
              >
                <X className="w-3.5 h-3.5" />
              </button>
            )}
          </div>
          )}
        </div>

        {/* Main Tab Content */}
        <div className="space-y-6">
        {/* ========================================================================= */}
        {/* TAB 1: PURCHASE ORDERS */}
        {/* ========================================================================= */}
        {activeTab === 'orders' && (
          <div className="space-y-4">
            {orders.length === 0 ? (
              <div className="bg-white rounded-2xl border border-dashed border-slate-300 p-12 text-center">
                <FileText className="w-12 h-12 text-slate-300 mx-auto mb-3" />
                <h3 className="text-base font-bold text-slate-700">Belum Ada Dokumen Purchase Order</h3>
                <p className="text-xs text-slate-500 max-w-md mx-auto mt-1 mb-4">
                  Terbitkan Purchase Order baru ke pemasok untuk memesan stok barang dagangan dan memicu alur logistik masuk.
                </p>
                <button
                  onClick={() => setIsPoModalOpen(true)}
                  className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white text-xs font-bold rounded-xl shadow-sm"
                >
                  Buat PO Pertama
                </button>
              </div>
            ) : (
              <div className="bg-white rounded-2xl border border-slate-200 overflow-hidden shadow-sm">
                {/* Mobile Card List PO (< 768px) */}
                <div className="md:hidden divide-y divide-slate-100">
                  {orders
                    .filter((po) => {
                      if (!searchQuery) return true;
                      const q = searchQuery.toLowerCase();
                      return (
                        po.po_number.toLowerCase().includes(q) ||
                        po.supplier?.name.toLowerCase().includes(q) ||
                        po.supplier?.company_name?.toLowerCase().includes(q)
                      );
                    })
                    .map((po) => (
                      <div key={`m-po-${po.id}`} className="p-3.5 space-y-2">
                        <div className="flex items-start justify-between gap-2">
                          <div className="min-w-0">
                            <p className="font-mono text-xs font-black text-slate-900">{po.po_number}</p>
                            <p className="text-xs font-bold text-slate-700 truncate">
                              {po.supplier?.name || `Supplier #${po.supplier_id}`}
                            </p>
                          </div>
                          <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-700 shrink-0 uppercase">
                            {po.status?.replace('_', ' ') || 'draft'}
                          </span>
                        </div>
                        <div className="flex items-center justify-between text-xs pt-0.5 tabular-nums">
                          <span className="text-slate-500">
                            {formatDateId(po.po_date)} • {po.items?.length || 0} item
                          </span>
                          <span className="font-black text-[#0D9488]">{formatRupiah(po.total_amount)}</span>
                        </div>
                      </div>
                    ))}
                </div>

                <div className="hidden md:block overflow-x-auto">
                  <table className="w-full text-left border-collapse">
                    <thead>
                      <tr className="bg-slate-50 text-[11px] font-bold text-slate-600 uppercase tracking-wider border-b border-slate-200">
                        <th className="py-3 px-4">No. PO & Tanggal</th>
                        <th className="py-3 px-4">Pemasok / Supplier</th>
                        <th className="py-3 px-4">Perkiraan Kirim</th>
                        <th className="py-3 px-4 text-center">Jumlah Item</th>
                        <th className="py-3 px-4 text-right">Total Nilai Tagihan</th>
                        <th className="py-3 px-4 text-center">Status 3-Way Matching</th>
                        <th className="py-3 px-4 text-center">Aksi Operasional</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 text-xs">
                      {orders
                        .filter((po) => {
                          if (!searchQuery) return true;
                          const q = searchQuery.toLowerCase();
                          return (
                            po.po_number.toLowerCase().includes(q) ||
                            po.supplier?.name.toLowerCase().includes(q) ||
                            po.supplier?.company_name?.toLowerCase().includes(q)
                          );
                        })
                        .map((po) => {
                          const isFullyReceived = po.status === 'fully_received';
                          const isPartiallyReceived = po.status === 'partially_received';

                          return (
                            <tr key={po.id} className="hover:bg-slate-50/80 transition-colors">
                              <td className="py-3 px-4 whitespace-nowrap">
                                <div className="font-black text-slate-900 tracking-tight font-mono">{po.po_number}</div>
                                <div className="text-[11px] text-slate-500 flex items-center space-x-1 mt-0.5">
                                  <Calendar className="w-3 h-3 text-slate-400" />
                                  <span>{formatDateId(po.po_date)}</span>
                                </div>
                              </td>

                              <td className="py-3 px-4">
                                <div className="font-bold text-slate-800">{po.supplier?.name || `Supplier #${po.supplier_id}`}</div>
                                {po.supplier?.company_name &&
                                  po.supplier.company_name.trim().toLowerCase() !== (po.supplier?.name || '').trim().toLowerCase() && (
                                    <div className="text-[11px] text-slate-500">{po.supplier.company_name}</div>
                                  )}
                              </td>

                              <td className="py-3 px-4 text-slate-600 whitespace-nowrap">
                                {po.expected_delivery_date ? (
                                  formatDateId(po.expected_delivery_date)
                                ) : (
                                  <span className="text-slate-400 italic">Segera</span>
                                )}
                              </td>

                              <td className="py-3 px-4 text-center whitespace-nowrap">
                                <span className="px-2 py-0.5 bg-slate-100 rounded-md font-bold text-slate-700 tabular-nums">
                                  {po.items?.length || 0} item
                                </span>
                              </td>

                              <td className="py-3 px-4 text-right font-black text-slate-900 tabular-nums whitespace-nowrap">
                                {formatRupiah(po.total_amount)}
                              </td>

                              <td className="py-3 px-4 text-center whitespace-nowrap">
                                {isFullyReceived ? (
                                  <span className="inline-flex items-center space-x-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 whitespace-nowrap">
                                    <CheckCircle2 className="w-3 h-3" />
                                    <span>Penuh (100%)</span>
                                  </span>
                                ) : isPartiallyReceived ? (
                                  <span className="inline-flex items-center space-x-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-amber-50 text-amber-700 border border-amber-200 whitespace-nowrap">
                                    <Clock className="w-3 h-3" />
                                    <span>Sebagian Diterima</span>
                                  </span>
                                ) : (
                                  <span className="inline-flex items-center space-x-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-teal-50 text-teal-700 border border-teal-200 whitespace-nowrap">
                                    <ShieldCheck className="w-3 h-3" />
                                    <span>Disetujui (Menunggu GRN)</span>
                                  </span>
                                )}
                              </td>

                              <td className="py-3 px-4 text-center whitespace-nowrap">
                                {!isFullyReceived ? (
                                  <button
                                    onClick={() => handleOpenReceiptModal(po)}
                                    className="px-3 py-1.5 rounded-lg text-xs font-bold text-white bg-[#0D9488] hover:bg-[#0F766E] transition-all shadow-sm inline-flex items-center space-x-1 whitespace-nowrap cursor-pointer"
                                  >
                                    <PackageCheck className="w-3.5 h-3.5" />
                                    <span>Terima Barang (GRN)</span>
                                  </button>
                                ) : (
                                  <span className="text-[11px] font-semibold text-slate-400">Selesai Diterima</span>
                                )}
                              </td>
                            </tr>
                          );
                        })}
                    </tbody>
                  </table>
                </div>
              </div>
            )}
          </div>
        )}

        {/* ========================================================================= */}
        {/* TAB 2: PENERIMAAN BARANG / GOODS RECEIPTS (GRN) */}
        {/* ========================================================================= */}
        {activeTab === 'receipts' && (
          <div className="space-y-4">
            {receipts.length === 0 ? (
              <div className="bg-white rounded-2xl border border-dashed border-slate-300 p-12 text-center">
                <Boxes className="w-12 h-12 text-slate-300 mx-auto mb-3" />
                <h3 className="text-base font-bold text-slate-700">Belum Ada Riwayat Penerimaan Barang</h3>
                <p className="text-xs text-slate-500 max-w-md mx-auto mt-1 mb-4">
                  Surat Jalan / Penerimaan Barang (GRN) akan tercatat di sini saat barang fisik dari PO sampai dan dihitung di gudang.
                </p>
                <button
                  onClick={() => setActiveTab('orders')}
                  className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white text-xs font-bold rounded-xl shadow-sm"
                >
                  Pilih PO untuk Diterima
                </button>
              </div>
            ) : (
              <div className="bg-white rounded-2xl border border-slate-200 overflow-hidden shadow-sm">
                {/* Mobile Card List GRN (< 768px) */}
                <div className="md:hidden divide-y divide-slate-100">
                  {receipts
                    .filter((r) => {
                      if (!searchQuery) return true;
                      const q = searchQuery.toLowerCase();
                      return (
                        r.receipt_number.toLowerCase().includes(q) ||
                        r.delivery_order_number?.toLowerCase().includes(q) ||
                        r.supplier?.name.toLowerCase().includes(q) ||
                        r.purchase_order?.po_number.toLowerCase().includes(q)
                      );
                    })
                    .map((r) => (
                      <div key={`m-grn-${r.id}`} className="p-3.5 space-y-2">
                        <div className="flex items-start justify-between gap-2">
                          <div className="min-w-0">
                            <p className="font-mono text-xs font-black text-slate-900">{r.receipt_number}</p>
                            <p className="text-xs font-bold text-slate-700 truncate">
                              {r.supplier?.name || '-'}
                            </p>
                          </div>
                          <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 shrink-0">
                            Diterima
                          </span>
                        </div>
                        <div className="flex items-center justify-between text-[11px] text-slate-500">
                          <span>{formatDateId(r.receipt_date)}</span>
                          <span className="font-mono">{r.purchase_order?.po_number || '-'}</span>
                        </div>
                      </div>
                    ))}
                </div>

                <div className="hidden md:block overflow-x-auto">
                  <table className="w-full text-left border-collapse">
                    <thead>
                      <tr className="bg-slate-50 text-[11px] font-bold text-slate-600 uppercase tracking-wider border-b border-slate-200">
                        <th className="py-3 px-4">No. Penerimaan (GRN)</th>
                        <th className="py-3 px-4">Surat Jalan / DO Pemasok</th>
                        <th className="py-3 px-4">Ref. Dokumen PO</th>
                        <th className="py-3 px-4">Gudang Penyimpanan</th>
                        <th className="py-3 px-4">Supplier Pengirim</th>
                        <th className="py-3 px-4 text-center">Item Diterima</th>
                        <th className="py-3 px-4 text-center">Status Mutasi</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 text-xs">
                      {receipts
                        .filter((r) => {
                          if (!searchQuery) return true;
                          const q = searchQuery.toLowerCase();
                          return (
                            r.receipt_number.toLowerCase().includes(q) ||
                            r.delivery_order_number?.toLowerCase().includes(q) ||
                            r.supplier?.name.toLowerCase().includes(q) ||
                            r.purchase_order?.po_number.toLowerCase().includes(q)
                          );
                        })
                        .map((r) => (
                          <tr key={r.id} className="hover:bg-slate-50/80 transition-colors">
                            <td className="py-3 px-4 whitespace-nowrap">
                              <div className="font-black text-slate-900 font-mono tracking-tight">{r.receipt_number}</div>
                              <div className="text-[11px] text-slate-500 mt-0.5">{formatDateId(r.receipt_date)}</div>
                            </td>

                            <td className="py-3 px-4 font-bold text-slate-800">
                              {r.delivery_order_number || <span className="text-slate-400 italic">Tanpa No. SJ</span>}
                            </td>

                            <td className="py-3 px-4">
                              <span className="font-mono text-teal-700 bg-teal-50 px-2 py-0.5 rounded font-bold">
                                {r.purchase_order?.po_number || `#${r.purchase_order_id}`}
                              </span>
                            </td>

                            <td className="py-3 px-4">
                              <div className="font-bold text-slate-800">
                                {r.warehouse?.warehouse_name || `Gudang #${r.warehouse_id}`}
                              </div>
                              <div className="text-[10px] text-slate-400 font-mono">{r.warehouse?.warehouse_code}</div>
                            </td>

                            <td className="py-3 px-4 font-semibold text-slate-700">
                              {r.supplier?.name || `Supplier #${r.supplier_id}`}
                            </td>

                            <td className="py-3 px-4 text-center">
                              <span className="px-2.5 py-0.5 bg-teal-50 text-teal-800 font-bold rounded-full text-[11px] tabular-nums">
                                {r.items?.length || 0} item fisik
                              </span>
                            </td>

                            <td className="py-3 px-4 text-center">
                              <span className="inline-flex items-center space-x-1 px-2.5 py-1 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                <CheckCircle2 className="w-3 h-3" />
                                <span>Stok Bertambah</span>
                              </span>
                            </td>
                          </tr>
                        ))}
                    </tbody>
                  </table>
                </div>
              </div>
            )}
          </div>
        )}

        {/* ========================================================================= */}
        {/* TAB 3: DAFTAR SUPPLIER / PEMASOK */}
        {/* ========================================================================= */}
        {activeTab === 'suppliers' && (
          <div className="space-y-4">
            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
              {suppliers
                .filter((s) => {
                  if (!searchQuery) return true;
                  const q = searchQuery.toLowerCase();
                  return (
                    s.name.toLowerCase().includes(q) ||
                    s.code.toLowerCase().includes(q) ||
                    s.company_name?.toLowerCase().includes(q)
                  );
                })
                .map((supplier) => (
                  <div
                    key={supplier.id}
                    className="bg-white rounded-2xl border border-slate-200 p-5 shadow-sm hover:shadow-md transition-shadow relative overflow-hidden"
                  >
                    <div className="flex items-start justify-between">
                      <div>
                        <span className="text-[10px] font-mono font-bold bg-slate-100 text-slate-600 px-2 py-0.5 rounded">
                          {supplier.code}
                        </span>
                        <h3 className="text-base font-black text-slate-900 mt-1.5">{supplier.name}</h3>
                        {supplier.company_name &&
                          supplier.company_name.trim().toLowerCase() !== supplier.name.trim().toLowerCase() && (
                            <p className="text-xs text-slate-500 font-medium">{supplier.company_name}</p>
                          )}
                      </div>
                      <span
                        className={`px-2 py-0.5 rounded-full text-[10px] font-bold border ${
                          supplier.is_active
                            ? 'bg-teal-50 text-teal-700 border-teal-200'
                            : 'bg-slate-100 text-slate-500 border-slate-200'
                        }`}
                      >
                        {supplier.is_active ? 'Aktif' : 'Nonaktif'}
                      </span>
                    </div>

                    <div className="mt-4 pt-3 border-t border-slate-100 space-y-2 text-xs text-slate-600">
                      {supplier.phone && (
                        <div className="flex items-center space-x-2">
                          <Phone className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                          <span>{supplier.phone}</span>
                        </div>
                      )}
                      {supplier.email && (
                        <div className="flex items-center space-x-2">
                          <Mail className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                          <span className="truncate">{supplier.email}</span>
                        </div>
                      )}
                      {supplier.address && (
                        <div className="flex items-center space-x-2">
                          <MapPin className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                          <span className="truncate">{supplier.address}</span>
                        </div>
                      )}
                    </div>

                    <div className="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between text-[11px]">
                      <div>
                        <span className="text-slate-400">Termin Bayar:</span>{' '}
                        <span className="font-bold text-slate-700">{supplier.payment_terms_days} Hari</span>
                      </div>
                      <div>
                        <span className="text-slate-400">Plafon:</span>{' '}
                        <span className="font-bold text-teal-800 tabular-nums">
                          {formatRupiah(supplier.credit_limit)}
                        </span>
                      </div>
                    </div>

                    {/* Supplier Management Actions */}
                    <div className="mt-3 pt-3 border-t border-slate-100 flex items-center justify-between gap-1.5">
                      <button
                        type="button"
                        onClick={() => handleOpenSupplierDetail(supplier)}
                        className="flex-1 py-1.5 px-2.5 rounded-lg bg-slate-50 hover:bg-slate-100 text-slate-700 border border-slate-200 text-[11px] font-bold flex items-center justify-center gap-1 transition-colors cursor-pointer"
                      >
                        <Eye className="w-3.5 h-3.5 text-[#0D9488]" />
                        <span>Detail</span>
                      </button>
                      <button
                        type="button"
                        onClick={() => handleOpenEditSupplierModal(supplier)}
                        className="flex-1 py-1.5 px-2.5 rounded-lg bg-teal-50 hover:bg-teal-100 text-[#0F766E] border border-teal-200 text-[11px] font-bold flex items-center justify-center gap-1 transition-colors cursor-pointer"
                      >
                        <Pencil className="w-3.5 h-3.5" />
                        <span>Edit</span>
                      </button>
                      <button
                        type="button"
                        onClick={() => handleToggleSupplierStatus(supplier)}
                        className={`p-1.5 rounded-lg border text-[11px] font-bold transition-colors cursor-pointer ${
                          supplier.is_active
                            ? 'bg-amber-50 hover:bg-amber-100 text-amber-700 border-amber-200'
                            : 'bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border-emerald-200'
                        }`}
                        title={supplier.is_active ? 'Nonaktifkan (Arsipkan)' : 'Aktifkan Kembali'}
                      >
                        <Power className="w-3.5 h-3.5" />
                      </button>
                      <button
                        type="button"
                        onClick={() => handleDeleteSupplier(supplier)}
                        className="p-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 border border-rose-200 transition-colors cursor-pointer"
                        title="Hapus Permanen (khusus supplier tanpa transaksi)"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                      </button>
                    </div>
                  </div>
                ))}
            </div>
          </div>
        )}

        {/* ========================================================================= */}
        {/* TAB 4: FAKTUR TAGIHAN PEMASOK (3-WAY MATCHING BILLS) */}
        {/* ========================================================================= */}
        {activeTab === 'invoices' && (
          <div className="space-y-4">
            {/* KPI Cards */}
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
              <div className="bg-white p-4 rounded-2xl border border-slate-200 shadow-sm">
                <div className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">Total Tagihan Masuk</div>
                <div className="text-xl font-black text-slate-900 mt-1 tabular-nums">
                  {formatRupiah(invoices.reduce((acc, inv) => acc + Number(inv.total_amount || 0), 0))}
                </div>
                <div className="text-[10px] text-slate-400 mt-1">{invoices.length} faktur tagihan tercatat</div>
              </div>

              <div className="bg-white p-4 rounded-2xl border border-slate-200 shadow-sm">
                <div className="text-[11px] font-bold text-amber-600 uppercase tracking-wider">Utang Belum Lunas</div>
                <div className="text-xl font-black text-amber-600 mt-1 tabular-nums">
                  {formatRupiah(invoices.reduce((acc, inv) => acc + Number(inv.outstanding_amount || 0), 0))}
                </div>
                <div className="text-[10px] text-slate-400 mt-1">Kewajiban Accounts Payable</div>
              </div>

              <div className="bg-white p-4 rounded-2xl border border-slate-200 shadow-sm">
                <div className="text-[11px] font-bold text-emerald-600 uppercase tracking-wider">Tagihan Lunas</div>
                <div className="text-xl font-black text-emerald-600 mt-1 tabular-nums">
                  {invoices.filter((i) => i.status === 'paid').length} Faktur
                </div>
                <div className="text-[10px] text-slate-400 mt-1">Telah diselesaikan kas/bank</div>
              </div>

              <div className="bg-white p-4 rounded-2xl border border-slate-200 shadow-sm">
                <div className="text-[11px] font-bold text-teal-600 uppercase tracking-wider">3-Way Matched</div>
                <div className="text-xl font-black text-teal-800 mt-1 tabular-nums">
                  {invoices.filter((i) => i.purchase_order_id).length} Faktur
                </div>
                <div className="text-[10px] text-slate-400 mt-1">Terverifikasi PO & GRN Gudang</div>
              </div>
            </div>

            {/* Invoices List / Table */}
            {invoices.length === 0 ? (
              <div className="bg-white rounded-2xl border border-dashed border-slate-300 p-12 text-center">
                <Receipt className="w-12 h-12 text-slate-300 mx-auto mb-3" />
                <h3 className="text-base font-bold text-slate-700">Belum Ada Faktur Tagihan Pemasok</h3>
                <p className="text-xs text-slate-500 max-w-md mx-auto mt-1 mb-4">
                  Catat faktur tagihan resmi (Bill) dari supplier untuk mencocokkan Purchase Order (PO) & Bukti Penerimaan Barang (GRN) serta menerbitkan Utang Usaha (AP).
                </p>
                <button
                  onClick={() => {
                    setInvItems([]);
                    setInvSupplierId('');
                    setInvPoId('');
                    setInvSupplierInvoiceNumber('');
                    setInvInvoiceDate(new Date().toISOString().split('T')[0]);
                    const d = new Date();
                    d.setDate(d.getDate() + 30);
                    setInvDueDate(d.toISOString().split('T')[0]);
                    setIsInvoiceModalOpen(true);
                  }}
                  className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white text-xs font-bold rounded-xl shadow-sm"
                >
                  Catat Tagihan Pertama
                </button>
              </div>
            ) : (
              <div className="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
                <div className="overflow-x-auto">
                  <table className="w-full text-left border-collapse text-xs">
                    <thead>
                      <tr className="bg-slate-50 border-b border-slate-200 text-slate-600 font-bold uppercase tracking-wider text-[11px]">
                        <th className="py-3.5 px-4">Nomor Faktur</th>
                        <th className="py-3.5 px-4">Pemasok</th>
                        <th className="py-3.5 px-4">Referensi PO</th>
                        <th className="py-3.5 px-4">Tanggal & Jatuh Tempo</th>
                        <th className="py-3.5 px-4 text-right">Total Tagihan</th>
                        <th className="py-3.5 px-4 text-right">Sisa Utang</th>
                        <th className="py-3.5 px-4 text-center">Status</th>
                        <th className="py-3.5 px-4 text-center">3-Way Match</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 font-medium">
                      {invoices
                        .filter((inv) => {
                          if (!searchQuery) return true;
                          const q = searchQuery.toLowerCase();
                          return (
                            inv.invoice_number.toLowerCase().includes(q) ||
                            inv.supplier_invoice_number.toLowerCase().includes(q) ||
                            inv.supplier?.name.toLowerCase().includes(q)
                          );
                        })
                        .map((inv) => (
                          <tr key={inv.id} className="hover:bg-slate-50 transition-colors">
                            <td className="py-3 px-4">
                              <div className="font-bold text-slate-800">{inv.invoice_number}</div>
                              <div className="text-[10px] text-teal-700 font-mono">No. Asli: {inv.supplier_invoice_number}</div>
                            </td>

                            <td className="py-3 px-4 font-semibold text-slate-700">
                              {inv.supplier?.name || `Supplier #${inv.supplier_id}`}
                            </td>

                            <td className="py-3 px-4">
                              {inv.purchase_order ? (
                                <span className="font-mono text-[11px] font-bold text-slate-700 bg-slate-100 px-2 py-0.5 rounded">
                                  {inv.purchase_order.po_number}
                                </span>
                              ) : (
                                <span className="text-slate-400 text-[11px]">- Non-PO -</span>
                              )}
                            </td>

                            <td className="py-3 px-4 whitespace-nowrap">
                              <div className="text-slate-700">{formatDateId(inv.invoice_date)}</div>
                              <div className="text-[10px] text-amber-700 font-medium">
                                Jatuh Tempo: {formatDateId(inv.due_date)}
                              </div>
                            </td>

                            <td className="py-3 px-4 text-right font-bold text-slate-900 tabular-nums whitespace-nowrap">
                              {formatRupiah(inv.total_amount)}
                            </td>

                            <td className="py-3 px-4 text-right font-bold text-amber-600 tabular-nums whitespace-nowrap">
                              {formatRupiah(inv.outstanding_amount)}
                            </td>

                            <td className="py-3 px-4 text-center whitespace-nowrap">
                              {inv.status === 'paid' ? (
                                <span className="px-2.5 py-1 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 whitespace-nowrap">
                                  Lunas
                                </span>
                              ) : inv.status === 'partially_paid' ? (
                                <span className="px-2.5 py-1 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200 whitespace-nowrap">
                                  Sebagian
                                </span>
                              ) : (
                                <span className="px-2.5 py-1 rounded-full text-[10px] font-bold bg-rose-50 text-rose-700 border border-rose-200 whitespace-nowrap">
                                  Belum Bayar
                                </span>
                              )}
                            </td>

                            <td className="py-3 px-4 text-center">
                              {inv.purchase_order_id ? (
                                <span className="inline-flex items-center space-x-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-teal-50 text-teal-800 border border-teal-200">
                                  <ShieldCheck className="w-3 h-3 text-teal-600" />
                                  <span>Matched</span>
                                </span>
                              ) : (
                                <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-600">
                                  Direct Bill
                                </span>
                              )}
                            </td>
                          </tr>
                        ))}
                    </tbody>
                  </table>
                </div>
              </div>
            )}
          </div>
        )}

        {/* ========================================================================= */}
        {/* TAB 5: RIWAYAT PEMBELIAN CEPAT */}
        {/* ========================================================================= */}
        {activeTab === 'quickPurchases' && (
          <QuickPurchaseHistorySection
            onOpenCreate={() => setIsQuickPurchaseOpen(true)}
            refreshTrigger={quickPurchaseRefreshKey}
          />
        )}

        {activeTab === 'returns' && canGrn && (
          <PurchaseReturnPanel suppliers={suppliers} goodsReceipts={receipts} />
        )}
        </div>
      </div>

      {/* ========================================================================= */}
      {/* MODAL 1: BUAT PURCHASE ORDER BARU */}
      {/* ========================================================================= */}
      {isPoModalOpen && (
        <div className="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4">
          <div className="bg-white rounded-3xl shadow-2xl max-w-3xl w-full max-h-[90vh] flex flex-col overflow-hidden border border-slate-100 animate-scale-in">
            {/* Modal Header */}
            <div className="bg-gradient-to-r from-teal-800 to-[#0D9488] p-5 text-white flex items-center justify-between shrink-0">
              <div className="flex items-center space-x-3">
                <div className="p-2 bg-white/10 rounded-xl">
                  <FileText className="w-5 h-5 text-teal-200" />
                </div>
                <div>
                  <h3 className="text-base font-black tracking-tight">Terbitkan Purchase Order (PO) Baru</h3>
                  <p className="text-xs text-teal-100 mt-0.5">
                    Buat pesanan pengadaan resmi ke supplier untuk penambahan stok fisik gudang.
                  </p>
                </div>
              </div>
              <button
                onClick={() => setIsPoModalOpen(false)}
                className="p-1.5 rounded-full hover:bg-white/20 transition-colors text-white"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {/* Modal Body */}
            <div className="p-6 overflow-y-auto space-y-5 flex-1">
              <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                {/* Supplier Picker */}
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">
                    Pilih Rekanan Supplier <span className="text-rose-500">*</span>
                  </label>
                  <select
                    value={newPoSupplierId}
                    onChange={(e) => setNewPoSupplierId(Number(e.target.value))}
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-medium"
                  >
                    <option value="">-- Pilih Supplier --</option>
                    {suppliers.map((s) => (
                      <option key={s.id} value={s.id}>
                        {s.code} - {s.name} {s.company_name ? `(${s.company_name})` : ''}
                      </option>
                    ))}
                  </select>
                </div>

                {/* Expected Delivery Date */}
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">Perkiraan Tanggal Tiba</label>
                  <input
                    type="date"
                    value={newPoExpectedDate}
                    onChange={(e) => setNewPoExpectedDate(e.target.value)}
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-medium"
                  />
                </div>
              </div>

              {/* Item Selector */}
              <div>
                <div className="flex items-center justify-between mb-2">
                  <label className="text-xs font-bold text-slate-700">
                    Daftar Barang Pesanan ({newPoItems.length}) <span className="text-rose-500">*</span>
                  </label>
                  <div className="text-[11px] text-slate-500">Pilih dari katalog di bawah:</div>
                </div>

                {/* Quick Add Dropdown */}
                <div className="flex gap-2 mb-3">
                  <select
                    onChange={(e) => {
                      if (e.target.value) {
                        handleAddPoItem(Number(e.target.value));
                        e.target.value = '';
                      }
                    }}
                    className="flex-1 text-xs p-2 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500"
                    defaultValue=""
                  >
                    <option value="" disabled>
                      + Tambahkan produk dari katalog ke PO...
                    </option>
                    {catalogVariants.map((item) => {
                      const vId = getVariantId(item);
                      return (
                        <option key={vId} value={vId}>
                          {getVariantDisplayName(item)} — Est. Rp{' '}
                          {Number(item.cost_price || item.price * 0.75 || 0).toLocaleString('id-ID')}
                        </option>
                      );
                    })}
                  </select>
                  <button
                    type="button"
                    onClick={() => setIsQuickCreateProductOpen(true)}
                    className="px-3 py-2 rounded-xl border border-teal-200 bg-teal-50 hover:bg-[#0D9488] text-[#0F766E] hover:text-white text-xs font-bold inline-flex items-center gap-1.5 shrink-0 transition-colors cursor-pointer"
                    title="Tambah Master Produk Baru"
                  >
                    <Plus className="w-3.5 h-3.5" />
                    <span>Produk Baru</span>
                  </button>
                </div>

                {/* Item Table */}
                {newPoItems.length === 0 ? (
                  <div className="border border-dashed border-slate-200 rounded-xl p-6 text-center text-xs text-slate-400">
                    Belum ada item barang dipilih. Silakan pilih produk dari dropdown di atas.
                  </div>
                ) : (
                  <div className="border border-slate-200 rounded-xl overflow-hidden">
                    <table className="w-full text-left text-xs border-collapse">
                      <thead>
                        <tr className="bg-slate-50 text-[10px] font-bold text-slate-600 uppercase border-b border-slate-200">
                          <th className="py-2 px-3">Nama Produk</th>
                          <th className="py-2 px-3 w-24 text-center">Jumlah Order</th>
                          <th className="py-2 px-3 w-32 text-right">Harga Satuan (Rp)</th>
                          <th className="py-2 px-3 w-32 text-right">Subtotal</th>
                          <th className="py-2 px-2 w-10 text-center"></th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-slate-100">
                        {newPoItems.map((item, idx) => (
                          <tr key={idx} className="hover:bg-slate-50">
                            <td className="py-2.5 px-3">
                              <div className="font-bold text-slate-800">{item.product_name}</div>
                              <div className="text-[10px] text-slate-400">Satuan: {item.unit_name}</div>
                            </td>

                            <td className="py-2.5 px-3">
                              <FormattedNumberInput
                                min={1}
                                value={item.ordered_qty}
                                onChange={(val) => {
                                  setNewPoItems(
                                    newPoItems.map((it, i) => (i === idx ? { ...it, ordered_qty: val } : it))
                                  );
                                }}
                                className="w-full text-center p-1.5 border border-slate-200 rounded-lg text-xs font-bold tabular-nums"
                              />
                            </td>

                            <td className="py-2.5 px-3">
                              <FormattedNumberInput
                                min={0}
                                value={item.unit_price}
                                onChange={(val) => {
                                  setNewPoItems(
                                    newPoItems.map((it, i) => (i === idx ? { ...it, unit_price: val } : it))
                                  );
                                }}
                                className="w-full text-right p-1.5 border border-slate-200 rounded-lg text-xs font-bold tabular-nums"
                              />
                            </td>

                            <td className="py-2.5 px-3 text-right font-black text-slate-900 tabular-nums">
                              {formatRupiah(item.ordered_qty * item.unit_price)}
                            </td>

                            <td className="py-2.5 px-2 text-center">
                              <button
                                onClick={() => setNewPoItems(newPoItems.filter((_, i) => i !== idx))}
                                className="p-1 text-slate-400 hover:text-rose-500 rounded"
                              >
                                <Trash2 className="w-4 h-4" />
                              </button>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </div>

              {/* Notes */}
              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1">Catatan Tambahan untuk Supplier</label>
                <textarea
                  rows={2}
                  value={newPoNotes}
                  onChange={(e) => setNewPoNotes(e.target.value)}
                  placeholder="Contoh: Pengiriman harap via pintu gudang barat jam 09:00 - 15:00 WIB..."
                  className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500"
                />
              </div>

              {/* Total Calculation Banner */}
              <div className="bg-teal-50/70 border border-teal-200 rounded-2xl p-4 flex items-center justify-between">
                <div>
                  <span className="text-xs font-bold text-teal-800">Total Estimasi Nilai Purchase Order:</span>
                  <div className="text-[11px] text-teal-600">Harga belum termasuk PPN masukan & ongkos kirim</div>
                </div>
                <div className="text-lg font-black text-teal-900 tabular-nums">
                  {formatRupiah(calculatePoTotal())}
                </div>
              </div>
            </div>

            {/* Modal Footer */}
            <div className="bg-slate-50 p-4 px-6 border-t border-slate-200 flex items-center justify-end space-x-3 shrink-0">
              <button
                onClick={() => setIsPoModalOpen(false)}
                className="px-4 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-200 transition-colors"
              >
                Batal
              </button>
              <button
                onClick={handleCreatePo}
                disabled={isLoading || newPoItems.length === 0 || !newPoSupplierId}
                className="px-5 py-2.5 rounded-xl text-xs font-bold text-white bg-[#0D9488] hover:bg-[#0F766E] disabled:opacity-50 transition-colors shadow-sm flex items-center space-x-1.5"
              >
                <CheckCircle2 className="w-4 h-4" />
                <span>Terbitkan PO Sekarang</span>
              </button>
            </div>
          </div>
        </div>
      )}

      {/* ========================================================================= */}
      {/* MODAL 2: PENERIMAAN BARANG FISIK (GOODS RECEIPT / GRN) */}
      {/* ========================================================================= */}
      {isReceiptModalOpen && selectedPoForReceipt && (
        <div className="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4">
          <div className="bg-white rounded-3xl shadow-2xl max-w-3xl w-full max-h-[92vh] flex flex-col overflow-hidden border border-slate-100 animate-scale-in">
            {/* Modal Header */}
            <div className="bg-gradient-to-r from-teal-800 to-[#0D9488] p-5 text-white flex items-center justify-between shrink-0">
              <div className="flex items-center space-x-3">
                <div className="p-2 bg-white/10 rounded-xl">
                  <PackageCheck className="w-5 h-5 text-teal-200" />
                </div>
                <div>
                  <h3 className="text-base font-black tracking-tight">
                    Penerimaan Barang Fisik (GRN) — Ref: {selectedPoForReceipt.po_number}
                  </h3>
                  <p className="text-xs text-teal-100 mt-0.5">
                    Supplier: {selectedPoForReceipt.supplier?.name} | Verifikasi Surat Jalan & Saldo Fisik Gudang
                  </p>
                </div>
              </div>
              <button
                onClick={() => setIsReceiptModalOpen(false)}
                className="p-1.5 rounded-full hover:bg-white/20 transition-colors text-white"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {/* Modal Body */}
            <div className="p-6 overflow-y-auto space-y-5 flex-1">
              <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                {/* Warehouse Target */}
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">
                    Gudang Tujuan Masuk <span className="text-rose-500">*</span>
                  </label>
                  <select
                    value={grWarehouseId}
                    onChange={(e) => setGrWarehouseId(Number(e.target.value))}
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-medium"
                  >
                    {warehouses.map((wh) => (
                      <option key={wh.id} value={wh.id}>
                        {wh.name || wh.warehouse_name} ({wh.warehouse_code})
                      </option>
                    ))}
                  </select>
                </div>

                {/* Delivery Order Number */}
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">
                    No. Surat Jalan / DO Supplier <span className="text-rose-500">*</span>
                  </label>
                  <input
                    type="text"
                    value={grDeliveryOrderNumber}
                    onChange={(e) => setGrDeliveryOrderNumber(e.target.value)}
                    placeholder="Contoh: SJ-2026/05/889"
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-medium font-mono"
                  />
                </div>

                {/* Landed Cost (Biaya Tambahan / Ongkir) */}
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">
                    Landed Cost / Ongkir (Rp)
                  </label>
                  <FormattedNumberInput
                    min={0}
                    value={grLandedCost}
                    onChange={(val) => setGrLandedCost(val)}
                    placeholder="0"
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-bold tabular-nums"
                  />
                  <span className="text-[10px] text-slate-400">Dialokasikan proporsional ke HPP</span>
                </div>
              </div>

              {/* Items Verification Table */}
              <div>
                <label className="block text-xs font-bold text-slate-700 mb-2">
                  Verifikasi Kuantitas Fisik Barang Diterima
                </label>
                <div className="border border-slate-200 rounded-xl overflow-hidden">
                  <table className="w-full text-left text-xs border-collapse">
                    <thead>
                      <tr className="bg-slate-50 text-[10px] font-bold text-slate-600 uppercase border-b border-slate-200">
                        <th className="py-2.5 px-3">Nama Produk</th>
                        <th className="py-2.5 px-3 w-20 text-center">Dipesan</th>
                        <th className="py-2.5 px-3 w-20 text-center">Sdh Masuk</th>
                        <th className="py-2.5 px-3 w-24 text-center">Terima Fisik</th>
                        <th className="py-2.5 px-3 w-24 text-center">Ditolak / Rusak</th>
                        <th className="py-2.5 px-3 w-28 text-right">Biaya Satuan</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                      {grItems.map((item, idx) => (
                        <tr key={idx} className="hover:bg-slate-50">
                          <td className="py-2.5 px-3">
                            <div className="font-bold text-slate-800">{item.product_name}</div>
                          </td>

                          <td className="py-2.5 px-3 text-center font-bold text-slate-600 tabular-nums">
                            {item.ordered_qty}
                          </td>

                          <td className="py-2.5 px-3 text-center text-slate-500 tabular-nums">
                            {item.already_received_qty}
                          </td>

                          <td className="py-2.5 px-3 text-center">
                            <FormattedNumberInput
                              min={0}
                              value={item.received_qty}
                              onChange={(val) => {
                                setGrItems(
                                  grItems.map((it, i) => (i === idx ? { ...it, received_qty: val } : it))
                                );
                              }}
                              className="w-full text-center p-1.5 border border-teal-300 bg-teal-50/50 rounded-lg text-xs font-bold tabular-nums text-teal-900 focus:bg-white"
                            />
                          </td>

                          <td className="py-2.5 px-3 text-center">
                            <FormattedNumberInput
                              min={0}
                              value={item.rejected_qty}
                              onChange={(val) => {
                                setGrItems(
                                  grItems.map((it, i) => (i === idx ? { ...it, rejected_qty: val } : it))
                                );
                              }}
                              className="w-full text-center p-1.5 border border-slate-200 rounded-lg text-xs font-semibold tabular-nums text-rose-700"
                            />
                          </td>

                          <td className="py-2.5 px-3 text-right">
                            <FormattedNumberInput
                              min={0}
                              value={item.unit_cost}
                              onChange={(val) => {
                                setGrItems(
                                  grItems.map((it, i) => (i === idx ? { ...it, unit_cost: val } : it))
                                );
                              }}
                              className="w-full text-right p-1.5 border border-slate-200 rounded-lg text-xs font-bold tabular-nums"
                            />
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>

              {/* Notes */}
              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1">Catatan Pemeriksaan Gudang</label>
                <textarea
                  rows={2}
                  value={grNotes}
                  onChange={(e) => setGrNotes(e.target.value)}
                  placeholder="Catatan kondisi fisik barang saat unboxing / penerimaan di dermaga..."
                  className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500"
                />
              </div>

              {/* 3-Way Matching Information */}
              <div className="bg-slate-50 border border-slate-200 rounded-2xl p-4 flex items-center space-x-3 text-xs text-slate-600">
                <ShieldCheck className="w-5 h-5 text-teal-600 shrink-0" />
                <div>
                  <span className="font-bold text-slate-800">Siklus 3-Way Matching Otomatis:</span> Konfirmasi ini
                  akan langsung menerbitkan dokumen bukti penerimaan barang (<em>Goods Receipt</em>), memperbarui saldo kartu stok
                  gudang (<em>FIFO inventory balance</em>), menghitung HPP berjalan (<em>Moving Average Cost</em>), dan memperbarui status
                  PO menjadi <em>partially</em> atau <em>fully received</em>.
                </div>
              </div>
            </div>

            {/* Modal Footer */}
            <div className="bg-slate-50 p-4 px-6 border-t border-slate-200 flex items-center justify-end space-x-3 shrink-0">
              <button
                onClick={() => setIsReceiptModalOpen(false)}
                className="px-4 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-200 transition-colors"
              >
                Batal
              </button>
              <button
                onClick={handleProcessGoodsReceipt}
                disabled={isLoading}
                className="px-5 py-2.5 rounded-xl text-xs font-bold text-white bg-[#0D9488] hover:bg-[#0F766E] disabled:opacity-50 transition-colors shadow-sm flex items-center space-x-1.5"
              >
                <CheckCircle2 className="w-4 h-4" />
                <span>Simpan Penerimaan & Tambah Stok Fisik</span>
              </button>
            </div>
          </div>
        </div>
      )}

      {/* ========================================================================= */}
      {/* MODAL 3: TAMBAH SUPPLIER BARU */}
      {/* ========================================================================= */}
      {isSupplierModalOpen && (
        <div className="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4">
          <div className="bg-white rounded-3xl shadow-2xl max-w-lg w-full flex flex-col overflow-hidden border border-slate-100 animate-scale-in">
            {/* Modal Header */}
            <div className="bg-gradient-to-r from-teal-800 to-[#0D9488] p-5 text-white flex items-center justify-between shrink-0">
              <div className="flex items-center space-x-3">
                <div className="p-2 bg-white/10 rounded-xl">
                  <Building2 className="w-5 h-5 text-teal-200" />
                </div>
                <div>
                  <h3 className="text-base font-black tracking-tight">
                    {editingSupplier ? `Edit Pemasok: ${editingSupplier.name}` : 'Daftarkan Pemasok / Rekanan Baru'}
                  </h3>
                  <p className="text-xs text-teal-100 mt-0.5">
                    {editingSupplier
                      ? 'Perbarui profil kontak, alamat, termin pembayaran, atau plafon kredit'
                      : 'Tambah data supplier untuk pemesanan barang dagangan'}
                  </p>
                </div>
              </div>
              <button
                onClick={() => setIsSupplierModalOpen(false)}
                className="p-1.5 rounded-full hover:bg-white/20 transition-colors text-white"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {/* Modal Body */}
            <div className="p-6 overflow-y-auto space-y-4">
              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1">
                  Nama Kontak / PIC Pemasok <span className="text-rose-500">*</span>
                </label>
                <input
                  type="text"
                  value={supplierName}
                  onChange={(e) => setSupplierName(e.target.value)}
                  placeholder="Contoh: PT Sumber Pangan Makmur / Bpk. Hendra"
                  className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-medium"
                />
              </div>

              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1">Nama Entitas Bisnis (PT/CV/Toko)</label>
                <input
                  type="text"
                  value={supplierCompany}
                  onChange={(e) => setSupplierCompany(e.target.value)}
                  placeholder="Contoh: PT Indofood Sukses Makmur Tbk"
                  className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-medium"
                />
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">No. Telepon / WhatsApp</label>
                  <input
                    type="text"
                    value={supplierPhone}
                    onChange={(e) => setSupplierPhone(e.target.value)}
                    placeholder="08123456789"
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-medium"
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">Email Resmi</label>
                  <input
                    type="email"
                    value={supplierEmail}
                    onChange={(e) => setSupplierEmail(e.target.value)}
                    placeholder="order@supplier.com"
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-medium"
                  />
                </div>
              </div>

              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1">Alamat Kantor / Gudang Pemasok</label>
                <textarea
                  rows={2}
                  value={supplierAddress}
                  onChange={(e) => setSupplierAddress(e.target.value)}
                  placeholder="Jl. Industri Raya Blok B-4, Cikarang, Bekasi"
                  className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-medium"
                />
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">Termin Bayar (Hari)</label>
                  <FormattedNumberInput
                    min={0}
                    value={supplierPaymentTerms}
                    onChange={(val) => setSupplierPaymentTerms(val)}
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-bold tabular-nums"
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">Batas Plafon Kredit (Rp)</label>
                  <FormattedNumberInput
                    min={0}
                    value={supplierCreditLimit}
                    onChange={(val) => setSupplierCreditLimit(val)}
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-bold tabular-nums"
                  />
                </div>
              </div>
            </div>

            {/* Modal Footer */}
            <div className="bg-slate-50 p-4 px-6 border-t border-slate-200 flex items-center justify-end space-x-3 shrink-0">
              <button
                onClick={() => setIsSupplierModalOpen(false)}
                className="px-4 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-200 transition-colors"
              >
                Batal
              </button>
              <button
                onClick={handleSaveSupplier}
                disabled={isLoading || !supplierName.trim()}
                className="px-5 py-2.5 rounded-xl text-xs font-bold text-white bg-[#0D9488] hover:bg-[#0F766E] disabled:opacity-50 transition-colors shadow-sm flex items-center space-x-1.5 cursor-pointer"
              >
                <CheckCircle2 className="w-4 h-4" />
                <span>{editingSupplier ? 'Simpan Perubahan' : 'Simpan Pemasok'}</span>
              </button>
            </div>
          </div>
        </div>
      )}

      {/* ========================================================================= */}
      {/* MODAL 3B: DETAIL & RIWAYAT SUPPLIER */}
      {/* ========================================================================= */}
      {isSupplierDetailOpen && (
        <div className="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4">
          <div className="bg-white rounded-3xl shadow-2xl max-w-3xl w-full max-h-[90vh] flex flex-col overflow-hidden border border-slate-100">
            <div className="bg-gradient-to-r from-teal-800 to-[#0D9488] p-5 text-white flex items-center justify-between shrink-0">
              <div className="flex items-center space-x-3">
                <div className="p-2 bg-white/10 rounded-xl">
                  <Building2 className="w-5 h-5 text-teal-200" />
                </div>
                <div>
                  <h3 className="text-base font-black tracking-tight">
                    {supplierDetail?.supplier?.name || 'Detail & Riwayat Supplier'}
                  </h3>
                  <p className="text-xs text-teal-100 mt-0.5">
                    {supplierDetail?.supplier?.code || 'Memuat profil pemasok...'}
                  </p>
                </div>
              </div>
              <button
                type="button"
                onClick={() => setIsSupplierDetailOpen(false)}
                className="p-1.5 rounded-full hover:bg-white/20 transition-colors text-white cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="p-6 overflow-y-auto space-y-5 flex-1">
              {isLoadingSupplierDetail || !supplierDetail ? (
                <div className="py-12 text-center text-xs font-semibold text-slate-400">
                  Memuat riwayat transaksi supplier...
                </div>
              ) : (
                <>
                  <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div className="p-3.5 rounded-2xl bg-slate-50 border border-slate-200">
                      <span className="text-[10px] font-bold uppercase tracking-wider text-slate-400 block">
                        Total Purchase Order
                      </span>
                      <span className="text-lg font-black text-slate-900 tabular-nums mt-0.5 block">
                        {supplierDetail.summary.total_orders.toLocaleString('id-ID')} PO
                      </span>
                    </div>
                    <div className="p-3.5 rounded-2xl bg-slate-50 border border-slate-200">
                      <span className="text-[10px] font-bold uppercase tracking-wider text-slate-400 block">
                        Total Nilai Pembelian
                      </span>
                      <span className="text-lg font-black text-teal-800 tabular-nums mt-0.5 block">
                        {formatRupiah(supplierDetail.summary.total_ordered_amount)}
                      </span>
                    </div>
                    <div className="p-3.5 rounded-2xl bg-amber-50 border border-amber-200">
                      <span className="text-[10px] font-bold uppercase tracking-wider text-amber-700 block">
                        Sisa Utang Usaha
                      </span>
                      <span className="text-lg font-black text-amber-900 tabular-nums mt-0.5 block">
                        {formatRupiah(supplierDetail.summary.outstanding_amount)}
                      </span>
                    </div>
                  </div>

                  <div>
                    <h4 className="text-xs font-extrabold text-slate-800 uppercase tracking-wider mb-2">
                      Riwayat Purchase Order Terakhir ({supplierDetail.recent_orders.length})
                    </h4>
                    {supplierDetail.recent_orders.length === 0 ? (
                      <div className="p-4 rounded-xl bg-slate-50 border border-dashed border-slate-200 text-xs text-slate-400 text-center">
                        Belum ada Purchase Order untuk supplier ini.
                      </div>
                    ) : (
                      <div className="border border-slate-200 rounded-xl overflow-hidden">
                        <table className="w-full text-left text-xs">
                          <thead className="bg-slate-50 text-[10px] font-bold text-slate-500 uppercase border-b border-slate-200">
                            <tr>
                              <th className="py-2 px-3">No. PO</th>
                              <th className="py-2 px-3">Tanggal</th>
                              <th className="py-2 px-3 text-right">Total</th>
                              <th className="py-2 px-3 text-center">Status</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-slate-100">
                            {supplierDetail.recent_orders.map((po) => (
                              <tr key={po.id}>
                                <td className="py-2 px-3 font-mono font-bold text-slate-800">{po.po_number}</td>
                                <td className="py-2 px-3 text-slate-600">{formatDateId(po.po_date)}</td>
                                <td className="py-2 px-3 text-right font-bold tabular-nums">
                                  {formatRupiah(po.total_amount)}
                                </td>
                                <td className="py-2 px-3 text-center text-[11px] font-semibold text-slate-600">
                                  {po.status}
                                </td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}
                  </div>
                </>
              )}
            </div>

            {supplierDetail && (
              <div className="bg-slate-50 p-4 px-6 border-t border-slate-200 flex items-center justify-between gap-3 shrink-0">
                <span className="text-[11px] text-slate-500">
                  {supplierDetail.summary.can_hard_delete
                    ? 'Supplier ini belum memiliki transaksi dan dapat dihapus permanen.'
                    : 'Supplier sudah memiliki riwayat transaksi (hanya dapat dinonaktifkan).'}
                </span>
                <div className="flex items-center gap-2">
                  {supplierDetail.summary.can_hard_delete && (
                    <button
                      type="button"
                      onClick={() => handleDeleteSupplier(supplierDetail.supplier)}
                      className="px-3.5 py-2 rounded-xl text-xs font-bold text-white bg-rose-600 hover:bg-rose-700 flex items-center gap-1.5 cursor-pointer"
                    >
                      <Trash2 className="w-3.5 h-3.5" />
                      <span>Hapus Permanen</span>
                    </button>
                  )}
                  <button
                    type="button"
                    onClick={() => setIsSupplierDetailOpen(false)}
                    className="px-4 py-2 rounded-xl text-xs font-bold text-slate-700 bg-white border border-slate-200 hover:bg-slate-100 cursor-pointer"
                  >
                    Tutup
                  </button>
                </div>
              </div>
            )}
          </div>
        </div>
      )}

      {/* ========================================================================= */}
      {/* MODAL 4: CATAT FAKTUR TAGIHAN SUPPLIER (3-WAY MATCHING BILL) */}
      {/* ========================================================================= */}
      {isInvoiceModalOpen && (
        <div className="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4">
          <div className="bg-white rounded-3xl shadow-2xl max-w-4xl w-full max-h-[92vh] flex flex-col overflow-hidden border border-slate-100 animate-scale-in">
            {/* Modal Header */}
            <div className="bg-gradient-to-r from-teal-800 to-[#0D9488] p-5 text-white flex items-center justify-between shrink-0">
              <div className="flex items-center space-x-3">
                <div className="p-2 bg-white/10 rounded-xl">
                  <Receipt className="w-5 h-5 text-teal-200" />
                </div>
                <div>
                  <h3 className="text-base font-black tracking-tight">Catat Faktur Tagihan Supplier (Bill)</h3>
                  <p className="text-xs text-teal-100 mt-0.5">
                    3-Way Matching: Hubungkan tagihan dengan Purchase Order (PO) & akui kewajiban Utang Usaha (AP).
                  </p>
                </div>
              </div>
              <button
                onClick={() => setIsInvoiceModalOpen(false)}
                className="p-1.5 rounded-full hover:bg-white/20 transition-colors text-white"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {/* Modal Body */}
            <div className="p-6 overflow-y-auto space-y-4 flex-1">
              <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">
                    Pemasok / Supplier <span className="text-rose-500">*</span>
                  </label>
                  <select
                    value={invSupplierId}
                    onChange={(e) => {
                      const sId = Number(e.target.value) || '';
                      setInvSupplierId(sId);
                      if (sId) {
                        const s = suppliers.find((sp) => sp.id === Number(sId));
                        if (s?.payment_terms_days) {
                          const d = new Date(invInvoiceDate);
                          d.setDate(d.getDate() + Number(s.payment_terms_days));
                          setInvDueDate(d.toISOString().split('T')[0]);
                        }
                      }
                    }}
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-bold"
                  >
                    <option value="">-- Pilih Rekanan Supplier --</option>
                    {suppliers.map((s) => (
                      <option key={s.id} value={s.id}>
                        {s.name} ({s.code}) - Termin {s.payment_terms_days} hari
                      </option>
                    ))}
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">
                    Referensi Purchase Order (3-Way Match)
                  </label>
                  <select
                    value={invPoId}
                    onChange={(e) => handleSelectPoForInvoice(e.target.value ? Number(e.target.value) : '')}
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-bold"
                  >
                    <option value="">-- Tanpa PO (Faktur Tagihan Langsung) --</option>
                    {orders
                      .filter((o) => !invSupplierId || o.supplier_id === Number(invSupplierId))
                      .map((o) => (
                        <option key={o.id} value={o.id}>
                          {o.po_number} - {o.supplier?.name} ({formatRupiah(o.total_amount)})
                        </option>
                      ))}
                  </select>
                </div>
              </div>

              <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">
                    No. Faktur Asli Supplier <span className="text-rose-500">*</span>
                  </label>
                  <input
                    type="text"
                    value={invSupplierInvoiceNumber}
                    onChange={(e) => setInvSupplierInvoiceNumber(e.target.value)}
                    placeholder="Contoh: INV-IND/2026/099"
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-mono font-bold"
                  />
                </div>

                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">
                    Tanggal Faktur <span className="text-rose-500">*</span>
                  </label>
                  <input
                    type="date"
                    value={invInvoiceDate}
                    onChange={(e) => setInvInvoiceDate(e.target.value)}
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-bold"
                  />
                </div>

                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">
                    Tanggal Jatuh Tempo <span className="text-rose-500">*</span>
                  </label>
                  <input
                    type="date"
                    value={invDueDate}
                    onChange={(e) => setInvDueDate(e.target.value)}
                    className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-bold"
                  />
                </div>
              </div>

              {/* Rincian Item Tagihan */}
              <div className="pt-2">
                <div className="flex items-center justify-between mb-2">
                  <h4 className="text-xs font-bold text-slate-800 uppercase tracking-wider">
                    Rincian Barang Ditagihkan ({invItems.length})
                  </h4>
                  <button
                    type="button"
                    onClick={() => {
                      if (catalogVariants.length > 0) {
                        const first = catalogVariants[0];
                        const firstId = getVariantId(first);
                        setInvItems([
                          ...invItems,
                          {
                            product_variant_id: firstId,
                            product_name: getVariantDisplayName(first),
                            quantity: 1,
                            unit_price: Number(first.price || 0),
                            discount_amount: 0,
                            tax_rate: 11,
                          },
                        ]);
                      }
                    }}
                    className="text-xs font-bold text-teal-700 hover:text-teal-900 flex items-center space-x-1"
                  >
                    <Plus className="w-3.5 h-3.5" />
                    <span>Tambah Baris Barang</span>
                  </button>
                </div>

                {invItems.length === 0 ? (
                  <div className="p-6 bg-slate-50 border border-dashed border-slate-200 rounded-xl text-center text-xs text-slate-400">
                    Belum ada barang dalam faktur. Pilih referensi PO di atas untuk memuat otomatis atau klik &quot;Tambah Baris Barang&quot;.
                  </div>
                ) : (
                  <div className="space-y-2 max-h-56 overflow-y-auto">
                    {invItems.map((item, idx) => (
                      <div
                        key={idx}
                        className="p-3 bg-slate-50 border border-slate-200 rounded-xl grid grid-cols-12 gap-2 items-center text-xs"
                      >
                        <div className="col-span-4">
                          <label className="text-[10px] text-slate-400 block mb-0.5">Barang / Varian</label>
                          <select
                            value={item.product_variant_id}
                            onChange={(e) => {
                              const vId = Number(e.target.value);
                              const found = catalogVariants.find((cv) => getVariantId(cv) === vId);
                              const updated = [...invItems];
                              updated[idx].product_variant_id = vId;
                              if (found) {
                                updated[idx].product_name = getVariantDisplayName(found);
                                updated[idx].unit_price = Number(found.price || 0);
                              }
                              setInvItems(updated);
                            }}
                            className="w-full text-xs p-1.5 bg-white border border-slate-200 rounded-lg font-medium"
                          >
                            {catalogVariants.map((cv) => {
                              const vId = getVariantId(cv);
                              return (
                                <option key={vId} value={vId}>
                                  {getVariantDisplayName(cv)} ({cv.sku || `ID:${vId}`})
                                </option>
                              );
                            })}
                          </select>
                        </div>

                        <div className="col-span-2">
                          <label className="text-[10px] text-slate-400 block mb-0.5">Kuantitas</label>
                          <FormattedNumberInput
                            min={1}
                            value={item.quantity}
                            onChange={(val) => {
                              const updated = [...invItems];
                              updated[idx].quantity = val;
                              setInvItems(updated);
                            }}
                            className="w-full text-xs p-1.5 bg-white border border-slate-200 rounded-lg font-bold tabular-nums"
                          />
                        </div>

                        <div className="col-span-3">
                          <label className="text-[10px] text-slate-400 block mb-0.5">Harga Beli Satuan (Rp)</label>
                          <FormattedNumberInput
                            min={0}
                            value={item.unit_price}
                            onChange={(val) => {
                              const updated = [...invItems];
                              updated[idx].unit_price = val;
                              setInvItems(updated);
                            }}
                            className="w-full text-xs p-1.5 bg-white border border-slate-200 rounded-lg font-bold tabular-nums"
                          />
                        </div>

                        <div className="col-span-2 text-right">
                          <label className="text-[10px] text-slate-400 block mb-0.5">Subtotal</label>
                          <div className="font-bold text-slate-800 tabular-nums">
                            {formatRupiah(item.quantity * item.unit_price)}
                          </div>
                        </div>

                        <div className="col-span-1 text-center">
                          <button
                            type="button"
                            onClick={() => setInvItems(invItems.filter((_, i) => i !== idx))}
                            className="p-1.5 text-slate-400 hover:text-rose-600 rounded-lg hover:bg-rose-50"
                          >
                            <Trash2 className="w-3.5 h-3.5" />
                          </button>
                        </div>
                      </div>
                    ))}
                  </div>
                )}
              </div>

              {/* Ringkasan Finansial */}
              <div className="p-4 bg-teal-50/60 border border-teal-100 rounded-2xl space-y-2">
                <div className="flex items-center justify-between text-xs text-slate-600">
                  <span>Subtotal Barang:</span>
                  <span className="font-bold tabular-nums">
                    {formatRupiah(invItems.reduce((acc, i) => acc + i.quantity * i.unit_price, 0))}
                  </span>
                </div>

                <div className="grid grid-cols-2 gap-3 pt-1">
                  <div>
                    <label className="text-[10px] font-bold text-slate-500 block mb-0.5">Diskon Faktur (Rp)</label>
                    <FormattedNumberInput
                      min={0}
                      value={invDiscountAmount}
                      onChange={(val) => setInvDiscountAmount(val)}
                      className="w-full text-xs p-1.5 bg-white border border-teal-200 rounded-lg font-bold tabular-nums"
                    />
                  </div>
                  <div>
                    <label className="text-[10px] font-bold text-slate-500 block mb-0.5">PPN Masukan (Rp)</label>
                    <FormattedNumberInput
                      min={0}
                      value={invTaxAmount}
                      onChange={(val) => setInvTaxAmount(val)}
                      className="w-full text-xs p-1.5 bg-white border border-teal-200 rounded-lg font-bold tabular-nums"
                    />
                  </div>
                </div>

                <div className="pt-2 border-t border-teal-200/60 flex items-center justify-between text-sm">
                  <span className="font-black text-slate-800">Total Utang Tagihan (Grand Total):</span>
                  <span className="font-black text-teal-900 text-base tabular-nums">
                    {formatRupiah(
                      Math.max(
                        0,
                        invItems.reduce((acc, i) => acc + i.quantity * i.unit_price, 0) -
                          invDiscountAmount +
                          invTaxAmount
                      )
                    )}
                  </span>
                </div>
              </div>

              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1">Catatan Tagihan</label>
                <input
                  type="text"
                  value={invNotes}
                  onChange={(e) => setInvNotes(e.target.value)}
                  placeholder="Catatan tambahan tagihan atau termin khusus..."
                  className="w-full text-xs p-2.5 bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20 focus:border-teal-500 font-medium"
                />
              </div>

              <div className="p-3 bg-slate-100 rounded-xl text-[11px] text-slate-600 flex items-center space-x-2">
                <ShieldCheck className="w-4 h-4 text-teal-600 shrink-0" />
                <span>
                  <strong>Standar SAK EMKM:</strong> Menyimpan faktur ini otomatis mencatat kewajiban Utang Dagang (Accounts Payable) ke modul Keuangan dan memposting jurnal akuntansi double-entry.
                </span>
              </div>
            </div>

            {/* Modal Footer */}
            <div className="bg-slate-50 p-4 px-6 border-t border-slate-200 flex items-center justify-end space-x-3 shrink-0">
              <button
                onClick={() => setIsInvoiceModalOpen(false)}
                className="px-4 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-200 transition-colors"
              >
                Batal
              </button>
              <button
                onClick={handleCreateInvoice}
                disabled={isLoading || !invSupplierId || !invSupplierInvoiceNumber.trim() || invItems.length === 0}
                className="px-5 py-2.5 rounded-xl text-xs font-bold text-white bg-[#0D9488] hover:bg-[#0F766E] disabled:opacity-50 transition-colors shadow-sm flex items-center space-x-1.5"
              >
                <CheckCircle2 className="w-4 h-4" />
                <span>Simpan & Bukukan Tagihan</span>
              </button>
            </div>
          </div>
        </div>
      )}

      <QuickPurchaseModal
        isOpen={isQuickPurchaseOpen}
        onClose={() => setIsQuickPurchaseOpen(false)}
        products={catalogVariants}
        backButtonLabel="Kembali ke Pembelian"
        onSuccess={async (res) => {
          showNotification(`Pembelian Cepat ${res.receipt_number} berhasil diproses.`);
          setQuickPurchaseRefreshKey((prev) => prev + 1);
          await loadData();
        }}
      />

      <QuickCreateProductModal
        isOpen={isQuickCreateProductOpen}
        onClose={() => setIsQuickCreateProductOpen(false)}
        onCreated={(created: CreatedQuickProductOption) => {
          setCatalogVariants((prev) => [created, ...prev]);
          setNewPoItems((prev) => [
            ...prev,
            {
              product_variant_id: created.product_variant_id,
              product_name: created.product_name,
              unit_name: created.unit_symbol || 'Pcs',
              ordered_qty: 10,
              unit_price: Number(created.cost_price || created.price * 0.75 || 10000),
            },
          ]);
          showNotification(`Produk "${created.product_name}" ditambahkan ke Master Produk & daftar PO.`);
        }}
      />
    </div>
  );
};
