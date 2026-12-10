import React, { useState, useEffect } from 'react';
import { inventoryService, StockCountRecord } from '../../services/api/inventoryService';
import { catalogService } from '../../services/api/catalogService';
import { storeSettingsService } from '../../services/api/storeSettingsService';
import { usePosStore } from '../../stores/usePosStore';
import { useExperience } from '../../hooks/useExperience';
import {
  FormattedNumberInput,
  OptionalFormattedNumberInput,
} from '../../components/common/FormattedNumberInput';
import { QuickAddStockModal } from './QuickAddStockModal';
import { QuickPurchaseModal } from '../procurement/QuickPurchaseModal';
import { QuickPurchaseHistorySection } from '../procurement/QuickPurchaseHistorySection';
import {
  Boxes,
  ArrowDownUp,
  AlertTriangle,
  RefreshCw,
  Plus,
  CheckCircle2,
  Search,
  Package,
  PackagePlus,
  Building2,
  X,
  Truck,
  ArrowRightLeft,
  BellRing,
  Sliders,
  Check,
  ChevronRight,
  ShoppingBag,
  Trash2,
  ChevronUp,
  ChevronDown,
  ClipboardList,
  CheckCheck,
  Calculator,
  Pencil,
} from 'lucide-react';

export const InventoryScreen: React.FC = () => {
  const { activeBranchId } = usePosStore();
  const { mode: experienceMode, hasFeature } = useExperience();
  const isSimpleMode = experienceMode === 'simple';
  const canMultiWh = hasFeature('inventory.multi_warehouse');
  const canTransfer = hasFeature('inventory.stock_transfer');
  const canOpname = hasFeature('inventory.stock_opname');
  const canRop = hasFeature('inventory.reorder_point');

  const [tab, setTab] = useState<'balances' | 'transfers' | 'alerts' | 'mutations' | 'stockCounts' | 'warehouses' | 'quickPurchases'>('balances');
  const [quickPurchaseRefreshKey, setQuickPurchaseRefreshKey] = useState(0);
  const [warehouses, setWarehouses] = useState<any[]>([]);
  const [branchMappings, setBranchMappings] = useState<any[]>([]);
  const [unmappedWarehouses, setUnmappedWarehouses] = useState<any[]>([]);
  const [branchList, setBranchList] = useState<any[]>([]);
  const [mappingWarehouse, setMappingWarehouse] = useState<any | null>(null);
  const [attachBranchId, setAttachBranchId] = useState<number | ''>('');
  const [attachIsDefault, setAttachIsDefault] = useState(false);
  const [isMappingSaving, setIsMappingSaving] = useState(false);
  const [selectedWarehouseId, setSelectedWarehouseId] = useState<number | 'all'>('all');
  const [balances, setBalances] = useState<any[]>([]);
  const [catalogVariants, setCatalogVariants] = useState<Array<{ product_variant_id: number; product_name: string; sku: string; stock_available?: number; unit_symbol?: string }>>([]);
  const [transfers, setTransfers] = useState<any[]>([]);
  const [alerts, setAlerts] = useState<any[]>([]);
  const [mutations, setMutations] = useState<any[]>([]);
  const [stockCounts, setStockCounts] = useState<StockCountRecord[]>([]);
  const [selectedStockCount, setSelectedStockCount] = useState<StockCountRecord | null>(null);
  const [search, setSearch] = useState('');
  const [isLoading, setIsLoading] = useState(false);
  const [notification, setNotification] = useState<string | null>(null);
  const [notificationType, setNotificationType] = useState<'success' | 'error'>('success');

  const showAppNotice = (msg: string, type: 'success' | 'error' = 'success', durationMs = 4500) => {
    setNotificationType(type);
    setNotification(msg);
    setTimeout(() => setNotification(null), durationMs);
  };

  // Modal State
  const [isQuickStockOpen, setIsQuickStockOpen] = useState(false);
  const [isQuickPurchaseOpen, setIsQuickPurchaseOpen] = useState(false);
  const [quickStockVariantId, setQuickStockVariantId] = useState<number | null>(null);
  const [isAdjustModalOpen, setIsAdjustModalOpen] = useState(false);
  const [isTransferModalOpen, setIsTransferModalOpen] = useState(false);
  const [transferDetailModal, setTransferDetailModal] = useState<any | null>(null);
  const [receiveTransferModal, setReceiveTransferModal] = useState<any | null>(null);
  const [receiveQtys, setReceiveQtys] = useState<Record<number, number>>({});
  const [receiveNotes, setReceiveNotes] = useState('');
  const [isTransferActionLoading, setIsTransferActionLoading] = useState(false);
  const [isReorderModalOpen, setIsReorderModalOpen] = useState(false);
  const [isCreateCountModalOpen, setIsCreateCountModalOpen] = useState(false);
  const [isCountSheetModalOpen, setIsCountSheetModalOpen] = useState(false);
  const [isReconcileConfirmOpen, setIsReconcileConfirmOpen] = useState(false);

  // Warehouse Create / Edit Modal State
  const [isWarehouseModalOpen, setIsWarehouseModalOpen] = useState(false);
  const [editingWarehouseId, setEditingWarehouseId] = useState<number | null>(null);
  const [whCode, setWhCode] = useState('');
  const [whName, setWhName] = useState('');
  const [whType, setWhType] = useState<'storage' | 'sales' | 'transit' | 'damaged' | 'other'>('storage');
  const [whAddress, setWhAddress] = useState('');
  const [whIsDefault, setWhIsDefault] = useState(false);
  const [whStatus, setWhStatus] = useState<'active' | 'inactive'>('active');
  const [whSubmitting, setWhSubmitting] = useState(false);
  const [deletingWarehouseTarget, setDeletingWarehouseTarget] = useState<any | null>(null);
  const [whDeleting, setWhDeleting] = useState(false);
  const [isSubmittingCount, setIsSubmittingCount] = useState(false);

  // Form Stock Count Baru
  const [newCountWhId, setNewCountWhId] = useState<number>(0);
  const [newCountType, setNewCountType] = useState<'full' | 'partial' | 'cyclic'>('full');
  const [newCountNotes, setNewCountNotes] = useState('Sesi Opname Fisik Akhir Bulan');
  const [newCountBlind, setNewCountBlind] = useState(false);
  const [selectedOpnameVariantIds, setSelectedOpnameVariantIds] = useState<number[]>([]);
  const [opnamePickerSearch, setOpnamePickerSearch] = useState('');
  const [opnameWarehouseBalances, setOpnameWarehouseBalances] = useState<any[]>([]);
  const [isLoadingOpnameBalances, setIsLoadingOpnameBalances] = useState(false);
  const [countSheetSearch, setCountSheetSearch] = useState('');

  // Count Sheet Interactive Inputs (itemId => countedQty / notes)
  const [countSheetInputs, setCountSheetInputs] = useState<Record<number, number>>({});
  const [countSheetNotes, setCountSheetNotes] = useState<Record<number, string>>({});

  // Form Adjust
  const [adjustWarehouseId, setAdjustWarehouseId] = useState<number>(0);
  const [selectedVariantId, setSelectedVariantId] = useState<number>(0);
  const [adjustedQty, setAdjustedQty] = useState<number>(10);
  const [adjustUnitCost, setAdjustUnitCost] = useState<number | null>(null);
  const [adjustType, setAdjustType] = useState<'increase' | 'decrease' | 'set'>('increase');
  const [reason, setReason] = useState('Koreksi Stok Fisik');
  const [adjustProductSearch, setAdjustProductSearch] = useState('');
  const [adjustWarehouseBalances, setAdjustWarehouseBalances] = useState<any[]>([]);

  // Form Transfer (Multi-Item & terhubung langsung ke stok Gudang Asal)
  const [sourceWhId, setSourceWhId] = useState<number>(0);
  const [destWhId, setDestWhId] = useState<number>(0);
  const [transferNotes, setTransferNotes] = useState('Transfer pasokan rutin antar cabang');
  const [transferSourceBalances, setTransferSourceBalances] = useState<any[]>([]);
  const [isLoadingTransferSource, setIsLoadingTransferSource] = useState(false);
  const [transferProductSearch, setTransferProductSearch] = useState('');
  const [transferItems, setTransferItems] = useState<
    Array<{ product_variant_id: number; product_name: string; sku: string; available_qty: number; quantity: number; unit: string }>
  >([]);
  const [isSubmittingTransfer, setIsSubmittingTransfer] = useState(false);

  // Form Reorder Point Setting
  const [reorderTargetItem, setReorderTargetItem] = useState<any | null>(null);
  const [minStockInput, setMinStockInput] = useState<number>(10);
  const [reorderPointInput, setReorderPointInput] = useState<number>(20);

  const formatBalanceRows = (rows: any[]) =>
    (Array.isArray(rows) ? rows : []).map((item: any) => ({
      id: item.id,
      warehouse_id: item.warehouse_id,
      warehouse_code: item.warehouse?.warehouse_code || `WH-${String(item.warehouse_id).padStart(3, '0')}`,
      warehouse_name: item.warehouse?.name || 'Gudang Toko Utama',
      product_variant_id: item.product_variant_id,
      product_name:
        item.variant?.product?.product_name ||
        item.variant?.product?.name ||
        item.variant?.variant_name ||
        `Produk #${item.product_variant_id}`,
      sku: item.variant?.sku || '-',
      on_hand_qty: Number(item.on_hand_qty || 0),
      reserved_qty: Number(item.reserved_qty || 0),
      available_qty: Number(item.available_qty || 0),
      min_stock_qty: Number(item.min_stock_qty || 0),
      reorder_point_qty: Number(item.reorder_point_qty || 0),
      unit: item.variant?.base_unit?.unit_name || 'Pcs',
    }));

  const loadData = async () => {
    setIsLoading(true);
    try {
      // 1. Warehouses & Branch-Warehouse Mappings (branch-warehouses hanya jika multi_warehouse aktif)
      const [whs, bwRes, settingsRes] = await Promise.all([
        inventoryService.getWarehouses(),
        canMultiWh
          ? inventoryService.getBranchWarehouses().catch(() => ({ mappings: [], unmapped_warehouses: [] }))
          : Promise.resolve({ mappings: [], unmapped_warehouses: [] }),
        storeSettingsService.getAll().catch(() => null),
      ]);
      const whList = Array.isArray(whs) ? whs : [];
      setWarehouses(whList);
      setBranchMappings(Array.isArray(bwRes?.mappings) ? bwRes.mappings : []);
      setUnmappedWarehouses(Array.isArray(bwRes?.unmapped_warehouses) ? bwRes.unmapped_warehouses : []);
      if (settingsRes?.branches) {
        setBranchList(settingsRes.branches);
      }
      if (whList.length > 0) {
        const defaultWh = whList.find((w: any) => w.is_default) || whList[0];
        setNewCountWhId((prev) => (whList.some((w: any) => w.id === prev) ? prev : defaultWh.id));
        setAdjustWarehouseId((prev) => (whList.some((w: any) => w.id === prev) ? prev : defaultWh.id));
        setSourceWhId((prev) => (whList.some((w: any) => w.id === prev) ? prev : defaultWh.id));
      }

      // 2. Balances
      const whFilter = selectedWarehouseId === 'all' ? undefined : selectedWarehouseId;
      const b = await inventoryService.getBalances(whFilter);
      const balanceRows = Array.isArray(b) ? b : [];
      setBalances(formatBalanceRows(balanceRows));

      // 3. Transfers (hanya jika stock_transfer aktif)
      if (canTransfer) {
        const trfs = await inventoryService.getTransfers();
        setTransfers(Array.isArray(trfs) ? trfs : []);
      } else {
        setTransfers([]);
      }

      // 4. Alerts / Reorder Point (hanya jika reorder_point aktif)
      if (canRop) {
        const alt = await inventoryService.getLowStockAlerts(whFilter);
        setAlerts(Array.isArray(alt) ? alt : []);
      } else {
        setAlerts([]);
      }

      // 5. Transactions
      const m = await inventoryService.getTransactions(25);
      setMutations(Array.isArray(m) ? m : []);

      // 6. Stock Count Sessions (hanya jika stock_opname aktif)
      if (canOpname) {
        const sc = await inventoryService.getStockCounts(whFilter ? { warehouse_id: whFilter } : undefined);
        setStockCounts(Array.isArray(sc) ? sc : []);
      } else {
        setStockCounts([]);
      }

      // 7. Produk Varian Katalog untuk dropdown Adjust & Transfer
      const catItems = await catalogService.syncPosProducts(activeBranchId > 0 ? activeBranchId : undefined).catch(() => []);
      if (Array.isArray(catItems)) {
        setCatalogVariants(
          catItems.map((p) => ({
            product_variant_id: p.product_variant_id,
            product_name: p.product_name,
            sku: p.sku,
            stock_available: p.stock_available,
            unit_symbol: p.unit_symbol,
          }))
        );
        if (catItems.length > 0) {
          setSelectedVariantId((prev) =>
            catItems.some((p) => p.product_variant_id === prev) ? prev : catItems[0].product_variant_id
          );
        }
      }
    } catch {
      // keep existing state when offline
    } finally {
      setIsLoading(false);
    }
  };

  useEffect(() => {
    if (
      (isSimpleMode && (tab === 'transfers' || tab === 'stockCounts')) ||
      (tab === 'transfers' && !canTransfer) ||
      (tab === 'stockCounts' && !canOpname) ||
      (tab === 'alerts' && !canRop)
    ) {
      setTab('balances');
    }
  }, [isSimpleMode, tab, canTransfer, canOpname, canRop]);

  useEffect(() => {
    loadData();
  }, [selectedWarehouseId]);

  useEffect(() => {
    if (!isCreateCountModalOpen || !newCountWhId) return;
    let active = true;
    setIsLoadingOpnameBalances(true);
    setSelectedOpnameVariantIds([]);
    inventoryService
      .getBalances(newCountWhId)
      .then((res) => {
        if (active) {
          setOpnameWarehouseBalances(formatBalanceRows(res || []));
        }
      })
      .catch(() => {
        if (active) {
          setOpnameWarehouseBalances([]);
        }
      })
      .finally(() => {
        if (active) {
          setIsLoadingOpnameBalances(false);
        }
      });

    return () => {
      active = false;
    };
  }, [isCreateCountModalOpen, newCountWhId]);

  useEffect(() => {
    if (!isAdjustModalOpen || !adjustWarehouseId) return;
    let active = true;
    inventoryService
      .getBalances(adjustWarehouseId)
      .then((res) => {
        if (active) setAdjustWarehouseBalances(formatBalanceRows(res || []));
      })
      .catch(() => {
        if (active) setAdjustWarehouseBalances([]);
      });
    return () => {
      active = false;
    };
  }, [isAdjustModalOpen, adjustWarehouseId]);

  useEffect(() => {
    if (!isAdjustModalOpen) return;
    const bal = adjustWarehouseBalances.find((b) => b.product_variant_id === selectedVariantId);
    const currentStock = bal ? Number(bal.available_qty) : 0;
    setAdjustedQty(currentStock);
  }, [isAdjustModalOpen, selectedVariantId, adjustWarehouseBalances]);

  useEffect(() => {
    if (!isTransferModalOpen || !sourceWhId) return;
    let active = true;
    setIsLoadingTransferSource(true);
    setTransferItems([]);
    setTransferProductSearch('');

    // Pastikan gudang tujuan tidak sama dengan gudang asal
    if (destWhId === sourceWhId) {
      const otherWh = warehouses.find((w) => w.id !== sourceWhId);
      if (otherWh) setDestWhId(otherWh.id);
    }

    inventoryService
      .getBalances(sourceWhId)
      .then((res) => {
        if (active) {
          const rows = formatBalanceRows(res || []).filter((r) => Number(r.available_qty) > 0);
          setTransferSourceBalances(rows);
        }
      })
      .catch(() => {
        if (active) setTransferSourceBalances([]);
      })
      .finally(() => {
        if (active) setIsLoadingTransferSource(false);
      });

    return () => {
      active = false;
    };
  }, [isTransferModalOpen, sourceWhId]);

  const handleCreateStockCount = async (e: React.FormEvent) => {
    e.preventDefault();
    if ((newCountType === 'partial' || newCountType === 'cyclic') && selectedOpnameVariantIds.length === 0) {
      showAppNotice('Pilih minimal 1 produk untuk sesi opname Parsial / Siklus Berkala.', 'error');
      return;
    }

    setIsSubmittingCount(true);
    try {
      const newSession = await inventoryService.createStockCount({
        warehouse_id: newCountWhId,
        count_type: newCountType,
        notes: newCountNotes,
        is_blind_count: newCountBlind,
        variant_ids:
          newCountType === 'partial' || newCountType === 'cyclic' ? selectedOpnameVariantIds : undefined,
      });

      showAppNotice(`Sesi stok opname ${newSession.count_number} berhasil dibuka. Snapshot stok telah dibekukan.`);
      setIsCreateCountModalOpen(false);
      setNewCountBlind(false);
      setSelectedOpnameVariantIds([]);
      setOpnamePickerSearch('');
      await loadData();
    } catch (err: any) {
      showAppNotice(err?.response?.data?.detail || err.message || 'Gagal membuka sesi stok opname', 'error');
    } finally {
      setIsSubmittingCount(false);
    }
  };

  const openCountSheetModal = async (session: StockCountRecord) => {
    try {
      setIsLoading(true);
      const detail = await inventoryService.getStockCountDetail(session.id);
      setSelectedStockCount(detail);

      // Inisialisasi input hitung fisik
      const initialInputs: Record<number, number> = {};
      const initialNotes: Record<number, string> = {};

      (detail.items || []).forEach((item) => {
        initialInputs[item.id] = item.counted_qty !== null && item.counted_qty !== undefined
          ? Number(item.counted_qty)
          : Number(item.system_qty);
        initialNotes[item.id] = item.notes || '';
      });

      setCountSheetInputs(initialInputs);
      setCountSheetNotes(initialNotes);
      setIsCountSheetModalOpen(true);
    } catch (err: any) {
      showAppNotice(err?.response?.data?.detail || err.message || 'Gagal memuat detail lembar hitung', 'error');
    } finally {
      setIsLoading(false);
    }
  };

  const handleSaveCountItems = async () => {
    if (!selectedStockCount || !selectedStockCount.items) return;
    setIsSubmittingCount(true);
    try {
      const itemsPayload = selectedStockCount.items.map((item) => ({
        item_id: item.id,
        counted_qty: Number(countSheetInputs[item.id] ?? item.system_qty),
        notes: countSheetNotes[item.id] || '',
      }));

      const updated = await inventoryService.updateStockCountItems(selectedStockCount.id, itemsPayload);
      setSelectedStockCount(updated);
      showAppNotice('Lembar hasil hitung fisik berhasil disimpan.');
      await loadData();
    } catch (err: any) {
      showAppNotice(err?.response?.data?.detail || err.message || 'Gagal menyimpan hasil hitung fisik', 'error');
    } finally {
      setIsSubmittingCount(false);
    }
  };

  const handleAdjustStockCount = () => {
    if (!selectedStockCount) return;
    setIsReconcileConfirmOpen(true);
  };

  const executeReconcileStockCount = async () => {
    if (!selectedStockCount) return;
    setIsReconcileConfirmOpen(false);
    setIsSubmittingCount(true);
    try {
      // Simpan input fisik terbaru dulu jika ada perubahan
      if (selectedStockCount.items) {
        const itemsPayload = selectedStockCount.items.map((item) => ({
          item_id: item.id,
          counted_qty: Number(countSheetInputs[item.id] ?? item.system_qty),
          notes: countSheetNotes[item.id] || '',
        }));
        await inventoryService.updateStockCountItems(selectedStockCount.id, itemsPayload);
      }

      const res = await inventoryService.adjustStockCount(selectedStockCount.id);
      setSelectedStockCount(res.stock_count);
      showAppNotice(
        `Penyesuaian stok opname ${res.stock_count.count_number} berhasil dibukukan! ${res.adjusted_items_count} varian disesuaikan.`,
        'success',
        5000
      );
      setIsCountSheetModalOpen(false);
      await loadData();
    } catch (err: any) {
      showAppNotice(
        err?.response?.data?.detail || err?.response?.data?.message || err.message || 'Gagal mengeksekusi penyesuaian stok opname',
        'error'
      );
    } finally {
      setIsSubmittingCount(false);
    }
  };

  const handleAdjustSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      await inventoryService.adjustStock({
        warehouse_id: adjustWarehouseId > 0 ? adjustWarehouseId : undefined,
        branch_id: activeBranchId > 0 ? activeBranchId : undefined,
        product_variant_id: selectedVariantId,
        adjusted_qty: adjustedQty,
        adjustment_type: adjustType,
        unit_cost: adjustType !== 'decrease' && adjustUnitCost !== null && adjustUnitCost > 0 ? adjustUnitCost : undefined,
        reason,
      });

      showAppNotice('Penyesuaian stok fisik berhasil disimpan dan dicatat ke kartu stok.');
      setIsAdjustModalOpen(false);
      setAdjustProductSearch('');
      setAdjustUnitCost(null);
      await loadData();
    } catch (err: any) {
      showAppNotice(
        err?.response?.data?.detail || err?.response?.data?.message || err.message || 'Gagal menyimpan penyesuaian stok',
        'error'
      );
    }
  };

  const handleTransferSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (sourceWhId === destWhId) {
      showAppNotice('Gudang asal dan gudang tujuan harus berbeda.', 'error');
      return;
    }
    const validItems = transferItems.filter((it) => it.quantity > 0);
    if (validItems.length === 0) {
      showAppNotice('Tambahkan minimal 1 barang yang akan ditransfer.', 'error');
      return;
    }
    const overStock = validItems.find((it) => it.quantity > it.available_qty);
    if (overStock) {
      showAppNotice(
        `Jumlah transfer "${overStock.product_name}" (${overStock.quantity}) melebihi stok gudang asal (${overStock.available_qty}).`,
        'error'
      );
      return;
    }

    setIsSubmittingTransfer(true);
    try {
      await inventoryService.createTransfer({
        source_warehouse_id: sourceWhId,
        destination_warehouse_id: destWhId,
        items: validItems.map((it) => ({
          product_variant_id: it.product_variant_id,
          quantity: it.quantity,
        })),
        notes: transferNotes,
      });

      showAppNotice(`Transfer ${validItems.length} item antar gudang berhasil dieksekusi dan stok langsung diperbarui.`);
      setIsTransferModalOpen(false);
      setTransferItems([]);
      await loadData();
    } catch (err: any) {
      showAppNotice(
        err?.response?.data?.detail || err?.response?.data?.message || err.message || 'Gagal memproses transfer stok',
        'error'
      );
    } finally {
      setIsSubmittingTransfer(false);
    }
  };

  const handleReorderSave = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!reorderTargetItem) return;

    try {
      const targetWhId =
        reorderTargetItem.warehouse_id ||
        warehouses.find((w) => w.is_default)?.id ||
        warehouses[0]?.id;
      await inventoryService.setReorderPoint({
        warehouse_id: targetWhId,
        product_variant_id: reorderTargetItem.product_variant_id,
        min_stock_qty: minStockInput,
        reorder_point_qty: reorderPointInput,
      });

      setNotification('Batas stok minimum dan Reorder Point berhasil diperbarui.');
      setIsReorderModalOpen(false);
      await loadData();
      setTimeout(() => setNotification(null), 4000);
    } catch (err: any) {
      alert(err.message || 'Gagal menyimpan konfigurasi reorder point');
    }
  };

  const openReorderModal = (item: any) => {
    setReorderTargetItem(item);
    setMinStockInput(Number(item.min_stock_qty || 10));
    setReorderPointInput(Number(item.reorder_point_qty || 20));
    setIsReorderModalOpen(true);
  };

  const openCreateWarehouseModal = () => {
    setEditingWarehouseId(null);
    setWhCode('');
    setWhName('');
    setWhType('storage');
    setWhAddress('');
    setWhIsDefault(false);
    setWhStatus('active');
    setIsWarehouseModalOpen(true);
  };

  const openEditWarehouseModal = (wh: any) => {
    setEditingWarehouseId(wh.id);
    setWhCode(wh.warehouse_code || '');
    setWhName(wh.name || '');
    setWhType((wh.warehouse_type as any) || 'storage');
    setWhAddress(wh.address || '');
    setWhIsDefault(Boolean(wh.is_default));
    setWhStatus((wh.status as any) === 'inactive' ? 'inactive' : 'active');
    setIsWarehouseModalOpen(true);
  };

  const handleSaveWarehouse = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!whCode.trim() || !whName.trim()) {
      alert('Kode gudang dan nama gudang wajib diisi.');
      return;
    }
    setWhSubmitting(true);
    try {
      if (editingWarehouseId) {
        await inventoryService.updateWarehouse(editingWarehouseId, {
          warehouse_code: whCode.trim().toUpperCase(),
          name: whName.trim(),
          warehouse_type: whType,
          address: whAddress.trim() || undefined,
          is_default: whIsDefault,
          status: whStatus,
        });
        setNotification('Data gudang berhasil diperbarui.');
      } else {
        await inventoryService.createWarehouse({
          warehouse_code: whCode.trim().toUpperCase(),
          name: whName.trim(),
          branch_id: activeBranchId || undefined,
          warehouse_type: whType,
          address: whAddress.trim() || undefined,
          is_default: whIsDefault,
          status: whStatus,
        });
        setNotification('Gudang baru berhasil ditambahkan.');
      }
      setIsWarehouseModalOpen(false);
      await loadData();
      setTimeout(() => setNotification(null), 4000);
    } catch (err: any) {
      alert(err?.response?.data?.message || err.message || 'Gagal menyimpan data gudang.');
    } finally {
      setWhSubmitting(false);
    }
  };

  const handleConfirmDeleteWarehouse = async () => {
    if (!deletingWarehouseTarget) return;
    setWhDeleting(true);
    try {
      await inventoryService.deleteWarehouse(deletingWarehouseTarget.id);
      setNotification(`Gudang ${deletingWarehouseTarget.name} berhasil dihapus.`);
      setDeletingWarehouseTarget(null);
      setIsWarehouseModalOpen(false);
      await loadData();
      setTimeout(() => setNotification(null), 4000);
    } catch (err: any) {
      alert(err?.response?.data?.message || err.message || 'Gagal menghapus gudang.');
    } finally {
      setWhDeleting(false);
    }
  };

  const filteredBalances = balances.filter((b) => {
    const q = search.toLowerCase();
    const name = (b.product_name || '').toLowerCase();
    const sku = (b.sku || '').toLowerCase();
    const whMatches = selectedWarehouseId === 'all' || b.warehouse_id === selectedWarehouseId;
    return whMatches && (name.includes(q) || sku.includes(q));
  });

  const filteredTransfers = transfers.filter((tr) => {
    const q = search.toLowerCase();
    const whMatches =
      selectedWarehouseId === 'all' ||
      Number(tr.source_warehouse_id) === selectedWarehouseId ||
      Number(tr.destination_warehouse_id) === selectedWarehouseId;
    if (!whMatches) return false;
    if (!q) return true;
    const num = (tr.transfer_number || `TRF-${tr.id}`).toLowerCase();
    const src = (tr.source_warehouse?.name || '').toLowerCase();
    const dst = (tr.destination_warehouse?.name || '').toLowerCase();
    const notes = (tr.notes || '').toLowerCase();
    return num.includes(q) || src.includes(q) || dst.includes(q) || notes.includes(q);
  });

  const filteredAlerts = alerts.filter((al) => {
    const q = search.toLowerCase();
    const whMatches = selectedWarehouseId === 'all' || Number(al.warehouse_id) === selectedWarehouseId;
    if (!whMatches) return false;
    if (!q) return true;
    return (
      (al.product_name || '').toLowerCase().includes(q) ||
      (al.sku || '').toLowerCase().includes(q) ||
      (al.warehouse_name || '').toLowerCase().includes(q)
    );
  });

  const filteredMutations = mutations.filter((m) => {
    const q = search.toLowerCase();
    const whMatches = selectedWarehouseId === 'all' || !m.warehouse_id || Number(m.warehouse_id) === selectedWarehouseId;
    if (!whMatches) return false;
    if (!q) return true;
    const itemMatches = Array.isArray(m.items) && m.items.some((it: any) => {
      const pName = (it?.variant?.product?.product_name || it?.variant?.product?.name || '').toLowerCase();
      const sku = (it?.variant?.sku || '').toLowerCase();
      return pName.includes(q) || sku.includes(q);
    });
    return (
      (m.transaction_number || '').toLowerCase().includes(q) ||
      (m.notes || '').toLowerCase().includes(q) ||
      (m.reference_type || '').toLowerCase().includes(q) ||
      itemMatches
    );
  });

  const filteredStockCounts = stockCounts.filter((sc) => {
    const q = search.toLowerCase();
    const whMatches = selectedWarehouseId === 'all' || Number(sc.warehouse_id) === selectedWarehouseId;
    if (!whMatches) return false;
    if (!q) return true;
    return (
      (sc.count_number || '').toLowerCase().includes(q) ||
      (sc.notes || '').toLowerCase().includes(q) ||
      (sc.warehouse?.name || '').toLowerCase().includes(q)
    );
  });

  const filteredWarehouses = warehouses.filter((wh) => {
    const q = search.toLowerCase();
    if (!q) return true;
    return (
      (wh.name || '').toLowerCase().includes(q) ||
      (wh.warehouse_code || '').toLowerCase().includes(q) ||
      (wh.address || '').toLowerCase().includes(q)
    );
  });

  const totalOnHand = filteredBalances.reduce((acc, b) => acc + Number(b.on_hand_qty || 0), 0);
  const criticalCount =
    filteredAlerts.length > 0
      ? filteredAlerts.length
      : filteredBalances.filter(
          (b) => Number(b.available_qty || 0) <= Number(b.reorder_point_qty || b.min_stock_qty || 10)
        ).length;

  return (
    <div className="flex-1 flex flex-col h-full bg-slate-50 p-4 sm:p-6 lg:p-8 overflow-y-auto">
      <div className="max-w-7xl mx-auto w-full space-y-6">
        {/* Header */}
        <div className="flex flex-col sm:flex-row sm:items-center justify-between pb-4 border-b border-slate-200 gap-4">
          <div>
            <h1 className="text-xl sm:text-2xl font-black text-slate-900 tracking-tight flex items-center space-x-2">
              <Boxes className="w-6 h-6 text-[#0D9488]" />
              <span>
                {isSimpleMode
                  ? 'Stok Barang'
                  : canMultiWh || canTransfer || canRop
                  ? 'Inventori, Multi-Gudang & Auto-Reorder'
                  : 'Inventori & Kartu Stok'}
              </span>
            </h1>
            <p className="text-xs sm:text-sm text-slate-500 mt-1">
              {isSimpleMode
                ? 'Pantau sisa stok barang dan tambah stok langsung ketika kulakan.'
                : canMultiWh || canTransfer || canRop
                ? 'Multi-Warehouse management, transfer stok antar gudang, kartu stok FIFO, dan peringatan batas reorder otomatis.'
                : 'Pantau saldo stok gudang, penyesuaian stok, dan riwayat mutasi kartu stok Moving Average.'}
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-2 self-start sm:self-auto">
            <button
              onClick={loadData}
              className="p-2.5 bg-white border border-slate-200 hover:border-teal-400 rounded-xl text-slate-600 transition-colors shadow-xs"
              title="Perbarui Data"
            >
              <RefreshCw className={`w-4 h-4 ${isLoading ? 'animate-spin text-[#0D9488]' : ''}`} />
            </button>

            {!isSimpleMode && (canTransfer || canOpname) && (
              <>
                {canTransfer && (
                  <button
                    onClick={() => setIsTransferModalOpen(true)}
                    className="px-3.5 py-2.5 bg-white border border-teal-600/30 hover:border-[#0D9488] text-[#0D9488] hover:bg-teal-50 rounded-xl text-xs font-bold shadow-xs flex items-center space-x-1.5 transition-all"
                  >
                    <Truck className="w-4 h-4" />
                    <span>Transfer Gudang</span>
                  </button>
                )}

                {canOpname && (
                  <button
                    onClick={() => setIsCreateCountModalOpen(true)}
                    className="px-3.5 py-2.5 bg-teal-50 border border-teal-300 hover:bg-teal-100 text-teal-800 rounded-xl text-xs font-bold shadow-xs flex items-center space-x-1.5 transition-all"
                  >
                    <ClipboardList className="w-4 h-4 text-teal-600" />
                    <span>+ Buka Sesi Opname</span>
                  </button>
                )}
              </>
            )}

            <button
              type="button"
              onClick={() => setIsAdjustModalOpen(true)}
              className={`px-3.5 py-2.5 rounded-xl text-xs font-bold flex items-center space-x-1.5 transition-all cursor-pointer ${
                isSimpleMode
                  ? 'bg-white border border-slate-200 hover:border-teal-400 text-slate-700 shadow-xs'
                  : 'bg-[#0D9488] hover:bg-[#0F766E] text-white shadow-md shadow-teal-900/20 px-4'
              }`}
            >
              <ArrowDownUp className="w-4 h-4" />
              <span>{isSimpleMode ? 'Koreksi Stok' : 'Koreksi Cepat'}</span>
            </button>

            <button
              type="button"
              onClick={() => setIsQuickPurchaseOpen(true)}
              className="px-4 py-2.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold shadow-md shadow-teal-900/20 flex items-center space-x-1.5 transition-all cursor-pointer"
            >
              <PackagePlus className="w-4 h-4" />
              <span>Pembelian Cepat</span>
            </button>

            {isSimpleMode && (
              <button
                type="button"
                onClick={() => {
                  setQuickStockVariantId(catalogVariants[0]?.product_variant_id ?? null);
                  setIsQuickStockOpen(true);
                }}
                className="px-4 py-2.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold shadow-md shadow-teal-900/20 flex items-center space-x-1.5 transition-all cursor-pointer"
              >
                <PackagePlus className="w-4 h-4" />
                <span>Tambah Stok</span>
              </button>
            )}
          </div>
        </div>

        {notification && (
          <div
            className={`fixed top-5 right-5 z-[70] max-w-md px-4 py-3 rounded-2xl shadow-xl border text-xs font-bold flex items-center justify-between gap-3 animate-fade-in ${
              notificationType === 'error'
                ? 'bg-rose-50 border-rose-200 text-rose-800'
                : 'bg-teal-50 border-teal-200 text-teal-900'
            }`}
          >
            <div className="flex items-center gap-2">
              {notificationType === 'error' ? (
                <AlertTriangle className="w-4 h-4 text-rose-600 shrink-0" />
              ) : (
                <CheckCircle2 className="w-4 h-4 text-[#0D9488] shrink-0" />
              )}
              <span>{notification}</span>
            </div>
            <button
              type="button"
              onClick={() => setNotification(null)}
              className="p-0.5 opacity-60 hover:opacity-100 cursor-pointer"
            >
              <X className="w-3.5 h-3.5" />
            </button>
          </div>
        )}

        {/* KPI Summary Cards */}
        <div className={`grid grid-cols-2 ${isSimpleMode ? 'lg:grid-cols-3' : 'lg:grid-cols-4'} gap-3 sm:gap-4`}>
          {!isSimpleMode && (
            <div className="bg-white p-4 sm:p-5 rounded-2xl sm:rounded-3xl border border-slate-200 shadow-xs flex items-center space-x-3.5">
              <div className="w-10 h-10 sm:w-12 sm:h-12 rounded-2xl bg-teal-500/10 text-[#0D9488] flex items-center justify-center font-bold">
                <Building2 className="w-5 h-5 sm:w-6 sm:h-6" />
              </div>
              <div>
                <span className="text-[10px] sm:text-[11px] font-black text-slate-400 uppercase tracking-wider block">Gudang Aktif</span>
                <span className="text-lg sm:text-xl font-black text-slate-900 mt-0.5 block tabular-nums">{warehouses.length} Lokasi</span>
              </div>
            </div>
          )}

          <div className="bg-white p-4 sm:p-5 rounded-2xl sm:rounded-3xl border border-slate-200 shadow-xs flex items-center space-x-3.5">
            <div className="w-10 h-10 sm:w-12 sm:h-12 rounded-2xl bg-blue-500/10 text-blue-600 flex items-center justify-center font-bold">
              <Package className="w-5 h-5 sm:w-6 sm:h-6" />
            </div>
            <div>
              <span className="text-[10px] sm:text-[11px] font-black text-slate-400 uppercase tracking-wider block">
                {isSimpleMode ? 'Jumlah Barang' : 'Total Jenis SKU'}
              </span>
              <span className="text-lg sm:text-xl font-black text-slate-900 mt-0.5 block tabular-nums">
                {balances.length.toLocaleString('id-ID')} {isSimpleMode ? 'Barang' : 'Produk'}
              </span>
            </div>
          </div>

          <div className="bg-white p-4 sm:p-5 rounded-2xl sm:rounded-3xl border border-slate-200 shadow-xs flex items-center space-x-3.5">
            <div className="w-10 h-10 sm:w-12 sm:h-12 rounded-2xl bg-indigo-500/10 text-indigo-600 flex items-center justify-center font-bold">
              <Boxes className="w-5 h-5 sm:w-6 sm:h-6" />
            </div>
            <div>
              <span className="text-[10px] sm:text-[11px] font-black text-slate-400 uppercase tracking-wider block">
                {isSimpleMode ? 'Total Stok Tersedia' : 'Total Fisik Stok'}
              </span>
              <span className="text-lg sm:text-xl font-black text-slate-900 mt-0.5 block tabular-nums">{totalOnHand.toLocaleString('id-ID')} Unit</span>
            </div>
          </div>

          <div className="bg-white p-4 sm:p-5 rounded-2xl sm:rounded-3xl border border-slate-200 shadow-xs flex items-center space-x-3.5">
            <div className="w-10 h-10 sm:w-12 sm:h-12 rounded-2xl bg-rose-500/10 text-rose-600 flex items-center justify-center font-bold">
              <AlertTriangle className="w-5 h-5 sm:w-6 sm:h-6" />
            </div>
            <div>
              <span className="text-[10px] sm:text-[11px] font-black text-slate-400 uppercase tracking-wider block">
                {isSimpleMode ? 'Stok Menipis' : 'Perlu Reorder'}
              </span>
              <span className="text-lg sm:text-xl font-black text-rose-700 mt-0.5 block tabular-nums">
                {criticalCount.toLocaleString('id-ID')} {isSimpleMode ? 'Barang' : 'SKU'}
              </span>
            </div>
          </div>
        </div>

        {/* Filter Toolbar & Tabs Switcher */}
        <div className="bg-white p-4 rounded-2xl border border-slate-200 shadow-xs space-y-3.5">
          <div className="flex flex-wrap items-center gap-1.5 bg-slate-100 p-1.5 rounded-xl border border-slate-200/80">
            <button
              type="button"
              onClick={() => setTab('balances')}
              className={`px-3.5 py-2 text-xs font-bold rounded-lg transition-all flex items-center space-x-1.5 whitespace-nowrap ${
                tab === 'balances'
                  ? 'bg-white text-teal-900 shadow-xs font-extrabold'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              <Boxes className="w-3.5 h-3.5 text-teal-600" />
              <span>{isSimpleMode ? 'Daftar Stok' : 'Saldo per Gudang'}</span>
            </button>
            {!isSimpleMode && canTransfer && (
              <button
                type="button"
                onClick={() => setTab('transfers')}
                className={`px-3.5 py-2 text-xs font-bold rounded-lg transition-all flex items-center space-x-1.5 whitespace-nowrap ${
                  tab === 'transfers'
                    ? 'bg-white text-teal-900 shadow-xs font-extrabold'
                    : 'text-slate-600 hover:text-slate-900'
                }`}
              >
                <ArrowRightLeft className="w-3.5 h-3.5 text-teal-600" />
                <span>Transfer Gudang</span>
              </button>
            )}
            {canRop && (
              <button
                type="button"
                onClick={() => setTab('alerts')}
                className={`px-3.5 py-2 text-xs font-bold rounded-lg transition-all flex items-center space-x-1.5 whitespace-nowrap ${
                  tab === 'alerts'
                    ? 'bg-white text-teal-900 shadow-xs font-extrabold'
                    : 'text-slate-600 hover:text-slate-900'
                }`}
              >
                <BellRing className="w-3.5 h-3.5 text-amber-600" />
                <span>{isSimpleMode ? 'Stok Hampir Habis' : 'Auto-Reorder'}</span>
                {criticalCount > 0 && (
                  <span className="ml-1 px-1.5 py-0.5 bg-rose-500 text-white text-[10px] font-bold rounded-full tabular-nums">
                    {criticalCount}
                  </span>
                )}
              </button>
            )}
            <button
              type="button"
              onClick={() => setTab('mutations')}
              className={`px-3.5 py-2 text-xs font-bold rounded-lg transition-all flex items-center space-x-1.5 whitespace-nowrap ${
                tab === 'mutations'
                  ? 'bg-white text-teal-900 shadow-xs font-extrabold'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              <Package className="w-3.5 h-3.5 text-slate-500" />
              <span>{isSimpleMode ? 'Riwayat Stok' : 'Buku Besar Mutasi'}</span>
            </button>
            {!isSimpleMode && canOpname && (
              <>
                <button
                  type="button"
                  onClick={() => setTab('stockCounts')}
                  className={`px-3.5 py-2 text-xs font-bold rounded-lg transition-all flex items-center space-x-1.5 whitespace-nowrap ${
                    tab === 'stockCounts'
                      ? 'bg-white text-teal-900 shadow-xs font-extrabold'
                      : 'text-slate-600 hover:text-slate-900'
                  }`}
                >
                  <ClipboardList className="w-3.5 h-3.5 text-teal-600" />
                  <span>Stok Opname</span>
                  {stockCounts.filter((sc) => sc.status === 'in_progress').length > 0 && (
                    <span className="ml-1 px-1.5 py-0.5 bg-teal-600 text-white text-[10px] font-bold rounded-full tabular-nums">
                      {stockCounts.filter((sc) => sc.status === 'in_progress').length}
                    </span>
                  )}
                </button>
              </>
            )}
            <button
              type="button"
              onClick={() => setTab('warehouses')}
              className={`px-3.5 py-2 text-xs font-bold rounded-lg transition-all flex items-center space-x-1.5 whitespace-nowrap ${
                tab === 'warehouses'
                  ? 'bg-white text-teal-900 shadow-xs font-extrabold'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              <Building2 className="w-3.5 h-3.5 text-teal-600" />
              <span>Master Gudang</span>
            </button>
            <button
              type="button"
              onClick={() => setTab('quickPurchases')}
              className={`px-3.5 py-2 text-xs font-bold rounded-lg transition-all flex items-center space-x-1.5 whitespace-nowrap ${
                tab === 'quickPurchases'
                  ? 'bg-white text-teal-900 shadow-xs font-extrabold'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              <ShoppingBag className="w-3.5 h-3.5 text-teal-600" />
              <span>Pembelian Cepat</span>
            </button>
          </div>

          {/* Baris 2: Filter Gudang, Pencarian & Info Ringkas */}
          {tab !== 'quickPurchases' && (
          <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-1">
            <div className="flex flex-wrap items-center gap-2.5 flex-1">
              {tab !== 'warehouses' && (
                <div className="flex items-center space-x-2 bg-slate-50 border border-slate-200 px-3 py-2 rounded-xl text-xs font-bold text-slate-700">
                  <Building2 className="w-4 h-4 text-teal-600 shrink-0" />
                  <select
                    value={selectedWarehouseId}
                    onChange={(e) => setSelectedWarehouseId(e.target.value === 'all' ? 'all' : Number(e.target.value))}
                    aria-label="Filter Lokasi Gudang"
                    className="bg-transparent border-none text-xs font-bold text-slate-800 outline-none cursor-pointer pr-1"
                  >
                    <option value="all">Semua Lokasi Gudang</option>
                    {warehouses.map((wh) => (
                      <option key={wh.id} value={wh.id}>
                        {wh.name} ({wh.warehouse_code})
                      </option>
                    ))}
                  </select>
                </div>
              )}

              <div className="relative flex-1 min-w-[220px] sm:max-w-sm">
                <Search className="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                <input
                  type="text"
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  placeholder={
                    tab === 'transfers'
                      ? 'Cari no. transfer, gudang, atau catatan...'
                      : tab === 'alerts'
                      ? 'Cari produk atau SKU kritis...'
                      : tab === 'mutations'
                      ? 'Cari no. transaksi atau keterangan...'
                      : tab === 'stockCounts'
                      ? 'Cari no. opname, gudang, atau catatan...'
                      : tab === 'warehouses'
                      ? 'Cari nama, kode, atau alamat gudang...'
                      : 'Cari nama barang atau SKU...'
                  }
                  className="w-full pl-9 pr-8 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-medium focus:ring-2 focus:ring-[#0D9488] focus:bg-white outline-none"
                />
                {search && (
                  <button
                    type="button"
                    onClick={() => setSearch('')}
                    className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                    title="Bersihkan pencarian"
                  >
                    <X className="w-3.5 h-3.5" />
                  </button>
                )}
              </div>
            </div>

            <div className="text-xs text-slate-500 font-semibold tabular-nums shrink-0">
              {tab === 'balances' && `Menampilkan ${filteredBalances.length.toLocaleString('id-ID')} SKU`}
              {tab === 'transfers' && `Menampilkan ${filteredTransfers.length.toLocaleString('id-ID')} Transfer`}
              {tab === 'alerts' && `Menampilkan ${filteredAlerts.length.toLocaleString('id-ID')} Peringatan`}
              {tab === 'mutations' && `Menampilkan ${filteredMutations.length.toLocaleString('id-ID')} Mutasi`}
              {tab === 'stockCounts' && `Menampilkan ${filteredStockCounts.length.toLocaleString('id-ID')} Sesi Opname`}
              {tab === 'warehouses' && `Menampilkan ${filteredWarehouses.length.toLocaleString('id-ID')} Gudang`}
            </div>
          </div>
          )}
        </div>

        {/* Tab 1: Balances */}
        {tab === 'balances' && (
          <div className="bg-white rounded-2xl sm:rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
            {/* Mobile Card List (< 768px) */}
            <div className="md:hidden divide-y divide-slate-100">
              {filteredBalances.length === 0 ? (
                <div className="py-12 px-4 text-center text-slate-400">
                  <Package className="w-10 h-10 mx-auto stroke-1 text-slate-300 mb-2" />
                  <p className="text-xs font-bold text-slate-600">Belum ada saldo stok barang di gudang ini.</p>
                </div>
              ) : (
                filteredBalances.map((b) => {
                  const needsReorder = Number(b.available_qty || 0) <= Number(b.reorder_point_qty || 10);
                  return (
                    <div key={`m-bal-${b.id}`} className="p-3.5 space-y-2.5">
                      <div className="flex items-start justify-between gap-2">
                        <div className="min-w-0 flex-1">
                          <h4 className="text-xs font-extrabold text-slate-900 truncate">{b.product_name}</h4>
                          <p className="text-[11px] text-slate-500 truncate mt-0.5">
                            {b.warehouse_name} • <span className="font-mono">{b.sku}</span>
                          </p>
                        </div>
                        {needsReorder ? (
                          <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-rose-50 text-rose-800 border border-rose-200 shrink-0">
                            Reorder
                          </span>
                        ) : (
                          <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-emerald-50 text-emerald-800 border border-emerald-200 shrink-0">
                            Aman
                          </span>
                        )}
                      </div>

                      <div className="grid grid-cols-3 gap-2 bg-slate-50 rounded-xl p-2 text-[11px] tabular-nums">
                        <div>
                          <span className="text-[10px] text-slate-400 block">Fisik</span>
                          <span className="font-bold text-slate-800">
                            {Number(b.on_hand_qty || 0).toLocaleString('id-ID')} {b.unit || 'pcs'}
                          </span>
                        </div>
                        <div>
                          <span className="text-[10px] text-slate-400 block">Siap Jual</span>
                          <span className="font-black text-[#0D9488]">
                            {Number(b.available_qty || 0).toLocaleString('id-ID')} {b.unit || 'pcs'}
                          </span>
                        </div>
                        <div>
                          <span className="text-[10px] text-slate-400 block">Min / ROP</span>
                          <span className="font-semibold text-slate-700">
                            {b.min_stock_qty} / {b.reorder_point_qty}
                          </span>
                        </div>
                      </div>

                      <div className="flex items-center justify-end gap-2">
                        {!isSimpleMode && canRop && (
                          <button
                            type="button"
                            onClick={() => openReorderModal(b)}
                            className="min-h-[36px] px-3 py-1 rounded-xl bg-slate-100 text-slate-700 text-[11px] font-bold flex items-center gap-1 active:scale-95 transition-transform"
                          >
                            <Sliders className="w-3.5 h-3.5" />
                            <span>ROP</span>
                          </button>
                        )}
                        <button
                          type="button"
                          onClick={() => {
                            setQuickStockVariantId(b.product_variant_id);
                            setIsQuickStockOpen(true);
                          }}
                          className="min-h-[36px] px-3 py-1 rounded-xl bg-teal-50 text-[#0F766E] border border-teal-200 text-[11px] font-extrabold active:scale-95 transition-transform"
                        >
                          + Tambah Stok
                        </button>
                      </div>
                    </div>
                  );
                })
              )}
            </div>

            <div className="hidden md:block overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-slate-50 border-b border-slate-200 text-slate-600 font-extrabold uppercase tracking-wider">
                    <th className="py-3.5 px-4">Gudang / Lokasi</th>
                    <th className="py-3.5 px-4">Produk & SKU</th>
                    <th className="py-3.5 px-4 text-right">Fisik (On Hand)</th>
                    <th className="py-3.5 px-4 text-right">Tercadangkan</th>
                    <th className="py-3.5 px-4 text-right">Siap Jual (Available)</th>
                    <th className="py-3.5 px-4 text-right">Min Stock / Reorder</th>
                    <th className="py-3.5 px-4 text-center">Status</th>
                    <th className="py-3.5 px-4 text-center">Aksi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {filteredBalances.length === 0 ? (
                    <tr>
                      <td colSpan={8} className="py-12 text-center text-slate-400">
                        <Package className="w-10 h-10 mx-auto stroke-1 text-slate-300 mb-2" />
                        <p className="text-xs font-bold text-slate-600">Belum ada saldo stok barang di gudang ini.</p>
                        <p className="text-[11px] text-slate-400 mt-0.5">
                          Tambahkan produk di menu Katalog Produk atau catat pembelian / penyesuaian stok masuk.
                        </p>
                      </td>
                    </tr>
                  ) : (
                    filteredBalances.map((b) => (
                      <tr key={b.id} className="hover:bg-slate-50/70 transition-colors">
                        <td className="py-3.5 px-4 font-bold text-slate-700">
                          <div>{b.warehouse_name}</div>
                          <span className="text-[10px] text-slate-400 font-mono">
                            {b.warehouse_code || `WH-00${b.warehouse_id}`}
                          </span>
                        </td>
                      <td className="py-3.5 px-4 font-bold text-slate-900">
                        <div>{b.product_name}</div>
                        <span className="text-[11px] text-slate-400 font-mono font-normal">{b.sku}</span>
                      </td>
                      <td className="py-3.5 px-4 text-right font-black text-slate-800 tabular-nums">
                        {Number(b.on_hand_qty || 0).toLocaleString('id-ID')} {b.unit || 'pcs'}
                      </td>
                      <td className="py-3.5 px-4 text-right text-slate-500 tabular-nums">
                        {Number(b.reserved_qty || 0).toLocaleString('id-ID')}
                      </td>
                      <td className="py-3.5 px-4 text-right font-black text-[#0D9488] tabular-nums">
                        {Number(b.available_qty || 0).toLocaleString('id-ID')} {b.unit || 'pcs'}
                      </td>
                      <td className="py-3.5 px-4 text-right text-slate-600 font-mono tabular-nums">
                        <span className="text-slate-400">Min:</span> {b.min_stock_qty} / <span className="text-teal-700 font-bold">ROP: {b.reorder_point_qty}</span>
                      </td>
                      <td className="py-3.5 px-4 text-center">
                        {Number(b.available_qty || 0) <= Number(b.reorder_point_qty || 10) ? (
                          <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-rose-50 text-rose-800 border border-rose-200 inline-flex items-center space-x-1">
                            <AlertTriangle className="w-3 h-3 text-rose-600" />
                            <span>Perlu Reorder</span>
                          </span>
                        ) : (
                          <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-emerald-50 text-emerald-800 border border-emerald-200">
                            Aman
                          </span>
                        )}
                      </td>
                      <td className="py-3.5 px-4 text-center">
                        <div className="inline-flex items-center gap-1.5">
                          <button
                            type="button"
                            onClick={() => {
                              setQuickStockVariantId(b.product_variant_id);
                              setIsQuickStockOpen(true);
                            }}
                            className="px-2.5 py-1 rounded-lg bg-teal-50 hover:bg-[#0D9488] text-[#0F766E] hover:text-white border border-teal-200 text-[11px] font-extrabold transition-colors cursor-pointer"
                            title="Tambah Stok Langsung"
                          >
                            + Stok
                          </button>
                          {!isSimpleMode && canRop && (
                            <button
                              type="button"
                              onClick={() => openReorderModal(b)}
                              className="p-1.5 hover:bg-slate-100 rounded-lg text-slate-500 hover:text-teal-700 transition-colors cursor-pointer"
                              title="Atur Batas Reorder Point"
                            >
                              <Sliders className="w-4 h-4" />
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
        )}

        {/* Tab 2: Stock Transfers */}
        {tab === 'transfers' && (
          <div className="bg-white rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
            <div className="p-4 border-b border-slate-100 flex items-center justify-between">
              <div>
                <h3 className="text-sm font-bold text-slate-900">Surat Jalan &amp; Transfer Antar Gudang</h3>
                <p className="text-xs text-slate-500">Alur bertahap: Draft → Disetujui → Dalam Perjalanan → Diterima Sebagian / Selesai.</p>
              </div>
              <button
                onClick={() => setIsTransferModalOpen(true)}
                className="px-3.5 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold flex items-center space-x-1.5 transition-all shadow-xs"
              >
                <Plus className="w-4 h-4" />
                <span>Buat Transfer Baru</span>
              </button>
            </div>

            <div className="overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-slate-50 border-b border-slate-200 text-slate-600 font-extrabold uppercase tracking-wider">
                    <th className="py-3.5 px-4">No. Dokumen &amp; Pembuat</th>
                    <th className="py-3.5 px-4">Gudang Asal → Tujuan</th>
                    <th className="py-3.5 px-4">Kuantitas (Minta / Kirim / Terima / Perjalanan)</th>
                    <th className="py-3.5 px-4 text-center">Status</th>
                    <th className="py-3.5 px-4">Tanggal Kirim</th>
                    <th className="py-3.5 px-4 text-center">Aksi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {filteredTransfers.length === 0 ? (
                    <tr>
                      <td colSpan={6} className="py-8 text-center text-slate-400">
                        Belum ada riwayat transfer stok sesuai filter gudang/pencarian ini.
                      </td>
                    </tr>
                  ) : (
                    filteredTransfers.map((tr) => {
                      const statusLabels: Record<string, { label: string; cls: string }> = {
                        draft: { label: 'DRAFT', cls: 'bg-slate-100 text-slate-700 border-slate-300' },
                        approved: { label: 'APPROVED', cls: 'bg-sky-50 text-sky-800 border-sky-200' },
                        in_transit: { label: 'IN TRANSIT', cls: 'bg-amber-50 text-amber-800 border-amber-200' },
                        partially_received: { label: 'PARTIAL', cls: 'bg-indigo-50 text-indigo-800 border-indigo-200' },
                        completed: { label: 'COMPLETED', cls: 'bg-emerald-50 text-emerald-800 border-emerald-200' },
                        cancelled: { label: 'CANCELLED', cls: 'bg-rose-50 text-rose-700 border-rose-200' },
                      };
                      const st = statusLabels[tr.status] || {
                        label: String(tr.status || '').toUpperCase(),
                        cls: 'bg-slate-100 text-slate-700 border-slate-200',
                      };
                      return (
                        <tr key={tr.id} className="hover:bg-slate-50/70 transition-colors">
                          <td className="py-3.5 px-4">
                            <div className="font-mono font-bold text-teal-800">{tr.transfer_number}</div>
                            <div className="text-[11px] text-slate-500 mt-0.5">
                              Oleh: {tr.creator?.name || '-'}
                            </div>
                          </td>
                          <td className="py-3.5 px-4 font-bold text-slate-700">
                            <div>{tr.source_warehouse?.name || `Gudang #${tr.source_warehouse_id}`}</div>
                            <div className="text-[11px] text-slate-400 font-normal">
                              → {tr.destination_warehouse?.name || `Gudang #${tr.destination_warehouse_id}`}
                            </div>
                          </td>
                          <td className="py-3.5 px-4 text-slate-900 font-medium">
                            {tr.items && tr.items.length > 0
                              ? tr.items.map((i: any, idx: number) => {
                                  const reqQty = Number(i.requested_qty || 0);
                                  const shipQty = Number(i.shipped_qty || 0);
                                  const recQty = Number(i.received_qty || 0);
                                  const inTransitQty = Math.max(0, shipQty - recQty);
                                  return (
                                    <div key={idx} className="tabular-nums text-[11px] leading-relaxed">
                                      <span className="font-bold">
                                        {i.variant?.product?.product_name || i.variant?.product?.name || i.variant?.variant_name || `Varian #${i.product_variant_id}`}
                                      </span>
                                      : {reqQty.toLocaleString('id-ID')} / {shipQty.toLocaleString('id-ID')} / {recQty.toLocaleString('id-ID')} /{' '}
                                      <span className={inTransitQty > 0 ? 'font-bold text-amber-700' : 'text-slate-400'}>
                                        {inTransitQty.toLocaleString('id-ID')}
                                      </span>
                                    </div>
                                  );
                                })
                              : '-'}
                          </td>
                          <td className="py-3.5 px-4 text-center">
                            <span className={`px-2.5 py-0.5 rounded-full text-[10px] font-black border ${st.cls}`}>
                              {st.label}
                            </span>
                          </td>
                          <td className="py-3.5 px-4 text-slate-500 font-mono text-[11px]">
                            {tr.shipped_at ? new Date(tr.shipped_at).toLocaleString('id-ID') : '-'}
                          </td>
                          <td className="py-3.5 px-4 text-center">
                            <div className="inline-flex flex-wrap items-center justify-center gap-1.5">
                              {tr.status === 'draft' && (
                                <>
                                  <button
                                    type="button"
                                    disabled={isTransferActionLoading}
                                    onClick={async () => {
                                      setIsTransferActionLoading(true);
                                      try {
                                        await inventoryService.approveTransfer(tr.id);
                                        await loadData();
                                        showAppNotice('Transfer berhasil disetujui.');
                                      } catch (err: any) {
                                        showAppNotice(err?.response?.data?.message || 'Gagal menyetujui transfer.', 'error');
                                      } finally {
                                        setIsTransferActionLoading(false);
                                      }
                                    }}
                                    className="px-2.5 py-1 rounded-lg bg-sky-600 hover:bg-sky-700 text-white text-[11px] font-bold"
                                  >
                                    Setujui
                                  </button>
                                  <button
                                    type="button"
                                    disabled={isTransferActionLoading}
                                    onClick={async () => {
                                      setIsTransferActionLoading(true);
                                      try {
                                        await inventoryService.cancelTransfer(tr.id);
                                        await loadData();
                                        showAppNotice('Transfer dibatalkan.');
                                      } catch (err: any) {
                                        showAppNotice(err?.response?.data?.message || 'Gagal membatalkan transfer.', 'error');
                                      } finally {
                                        setIsTransferActionLoading(false);
                                      }
                                    }}
                                    className="px-2.5 py-1 rounded-lg bg-rose-50 border border-rose-200 text-rose-700 text-[11px] font-bold"
                                  >
                                    Batalkan
                                  </button>
                                </>
                              )}
                              {tr.status === 'approved' && (
                                <>
                                  <button
                                    type="button"
                                    disabled={isTransferActionLoading}
                                    onClick={async () => {
                                      setIsTransferActionLoading(true);
                                      try {
                                        await inventoryService.shipTransfer(tr.id);
                                        await loadData();
                                        showAppNotice('Barang transfer dikirim (In Transit).');
                                      } catch (err: any) {
                                        showAppNotice(err?.response?.data?.message || 'Gagal mengirim barang.', 'error');
                                      } finally {
                                        setIsTransferActionLoading(false);
                                      }
                                    }}
                                    className="px-2.5 py-1 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-[11px] font-bold"
                                  >
                                    Kirim Barang
                                  </button>
                                  <button
                                    type="button"
                                    disabled={isTransferActionLoading}
                                    onClick={async () => {
                                      setIsTransferActionLoading(true);
                                      try {
                                        await inventoryService.cancelTransfer(tr.id);
                                        await loadData();
                                        showAppNotice('Transfer dibatalkan.');
                                      } catch (err: any) {
                                        showAppNotice(err?.response?.data?.message || 'Gagal membatalkan transfer.', 'error');
                                      } finally {
                                        setIsTransferActionLoading(false);
                                      }
                                    }}
                                    className="px-2.5 py-1 rounded-lg bg-rose-50 border border-rose-200 text-rose-700 text-[11px] font-bold"
                                  >
                                    Batalkan
                                  </button>
                                </>
                              )}
                              {(tr.status === 'in_transit' || tr.status === 'partially_received') && (
                                <button
                                  type="button"
                                  onClick={() => {
                                    const initQtys: Record<number, number> = {};
                                    (tr.items || []).forEach((it: any) => {
                                      initQtys[it.id] = Math.max(0, Number(it.shipped_qty || 0) - Number(it.received_qty || 0));
                                    });
                                    setReceiveQtys(initQtys);
                                    setReceiveNotes('');
                                    setReceiveTransferModal(tr);
                                  }}
                                  className="px-2.5 py-1 rounded-lg bg-[#0D9488] hover:bg-[#0F766E] text-white text-[11px] font-bold"
                                >
                                  {tr.status === 'partially_received' ? 'Terima Sisa' : 'Terima Barang'}
                                </button>
                              )}
                              {(tr.status === 'completed' || tr.status === 'cancelled') && (
                                <button
                                  type="button"
                                  onClick={async () => {
                                    try {
                                      const detail = await inventoryService.getTransferDetail(tr.id);
                                      setTransferDetailModal(detail);
                                    } catch {
                                      setTransferDetailModal(tr);
                                    }
                                  }}
                                  className="px-2.5 py-1 rounded-lg bg-white border border-slate-200 text-slate-700 hover:border-teal-400 text-[11px] font-bold"
                                >
                                  Lihat Detail
                                </button>
                              )}
                            </div>
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>
          </div>
        )}

        {/* Tab 3: Low Stock Alerts & Reorder Point Recommendations */}
        {tab === 'alerts' && (
          <div className="bg-white rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
            <div className="p-4 border-b border-slate-100 flex items-center justify-between bg-amber-50/40">
              <div className="flex items-center space-x-2">
                <BellRing className="w-5 h-5 text-amber-600" />
                <div>
                  <h3 className="text-sm font-bold text-slate-900">Sistem Peringatan Stok Otomatis & Rekomendasi Reorder</h3>
                  <p className="text-xs text-slate-500">Mendeteksi produk yang mendekati titik habis stok berdasarkan batas Reorder Point (ROP) & Safety Stock.</p>
                </div>
              </div>
            </div>

            <div className="overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-slate-50 border-b border-slate-200 text-slate-600 font-extrabold uppercase tracking-wider">
                    <th className="py-3.5 px-4">Tingkat Urgensi</th>
                    <th className="py-3.5 px-4">Produk & SKU</th>
                    <th className="py-3.5 px-4">Gudang</th>
                    <th className="py-3.5 px-4 text-right">Sisa Stok</th>
                    <th className="py-3.5 px-4 text-right">Titik Reorder (ROP)</th>
                    <th className="py-3.5 px-4 text-right">Saran Order (PO)</th>
                    <th className="py-3.5 px-4 text-center">Tindakan</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {filteredAlerts.length === 0 ? (
                    <tr>
                      <td colSpan={7} className="py-8 text-center text-slate-400">
                        <Check className="w-8 h-8 mx-auto text-emerald-500 mb-2" />
                        <p className="font-bold text-slate-700">Semua persediaan barang dalam batas aman!</p>
                        <p className="text-xs">Tidak ada produk yang berada di bawah ambang batas reorder pada filter ini.</p>
                      </td>
                    </tr>
                  ) : (
                    filteredAlerts.map((al, idx) => (
                      <tr key={idx} className="hover:bg-slate-50/70 transition-colors">
                        <td className="py-3.5 px-4">
                          {al.alert_level === 'critical' ? (
                            <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-rose-100 text-rose-800 border border-rose-300">
                              KRITIS (HABIS)
                            </span>
                          ) : al.alert_level === 'low' ? (
                            <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-rose-50 text-rose-700 border border-rose-200">
                              MENIPIS (LOW)
                            </span>
                          ) : (
                            <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-amber-50 text-amber-800 border border-amber-200">
                              PERINGATAN (WARNING)
                            </span>
                          )}
                        </td>
                        <td className="py-3.5 px-4 font-bold text-slate-900">
                          <div>{al.product_name}</div>
                          <span className="text-[11px] text-slate-400 font-mono font-normal">{al.sku}</span>
                        </td>
                        <td className="py-3.5 px-4 text-slate-700 font-medium">
                          {al.warehouse_name}
                        </td>
                        <td className="py-3.5 px-4 text-right font-black text-rose-600 tabular-nums">
                          {al.available_qty} {al.unit_name}
                        </td>
                        <td className="py-3.5 px-4 text-right text-slate-700 font-mono tabular-nums">
                          {al.reorder_point_qty} unit
                        </td>
                        <td className="py-3.5 px-4 text-right font-black text-[#0D9488] tabular-nums">
                          +{al.suggested_reorder_qty} {al.unit_name}
                        </td>
                        <td className="py-3.5 px-4 text-center">
                          <button
                            onClick={() => openReorderModal(al)}
                            className="px-2.5 py-1 bg-slate-100 hover:bg-teal-50 text-slate-700 hover:text-teal-800 rounded-lg text-[11px] font-bold transition-colors cursor-pointer"
                          >
                            Atur Ambang ROP
                          </button>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>
        )}

        {/* Tab 4: Mutations */}
        {tab === 'mutations' && (
          <div className="bg-white rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-slate-50 border-b border-slate-200 text-slate-600 font-extrabold uppercase tracking-wider">
                    <th className="py-3.5 px-4">Nomor Transaksi</th>
                    <th className="py-3.5 px-4">Barang / SKU</th>
                    <th className="py-3.5 px-4">Jenis Pergerakan</th>
                    <th className="py-3.5 px-4 text-right">Kuantitas</th>
                    <th className="py-3.5 px-4">Tipe Referensi</th>
                    <th className="py-3.5 px-4">Waktu Posting</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {filteredMutations.length === 0 ? (
                    <tr>
                      <td colSpan={6} className="py-10 text-center text-slate-400">
                        Belum ada riwayat mutasi stok pada filter gudang/pencarian ini.
                      </td>
                    </tr>
                  ) : (
                    filteredMutations.map((m, idx) => {
                      const txItems = Array.isArray(m.items) ? m.items : [];
                      const firstItem = txItems[0];
                      const firstProductName =
                        firstItem?.variant?.product?.product_name ||
                        firstItem?.variant?.product?.name ||
                        (firstItem?.product_variant_id ? `Varian #${firstItem.product_variant_id}` : '-');
                      const firstVariantName = firstItem?.variant?.variant_name;
                      const firstSku = firstItem?.variant?.sku || '';
                      const extraCount = Math.max(0, txItems.length - 1);
                      const itemsTooltip = txItems
                        .map((it: any) => {
                          const pName =
                            it?.variant?.product?.product_name ||
                            it?.variant?.product?.name ||
                            `Varian #${it?.product_variant_id}`;
                          const sku = it?.variant?.sku ? ` (${it.variant.sku})` : '';
                          return `${pName}${sku}: ${Number(it?.quantity || 0).toLocaleString('id-ID')}`;
                        })
                        .join('\n');
                      const totalQty =
                        m.quantity !== undefined && m.quantity !== null
                          ? Number(m.quantity)
                          : txItems.reduce((sum: number, it: any) => sum + Number(it?.quantity || 0), 0);
                      const isOutbound =
                        m.movement_type === 'out' ||
                        m.transaction_type === 'sale' ||
                        String(m.transaction_type || '').endsWith('_out');
                      const whName = warehouses.find((w) => w.id === Number(m.warehouse_id))?.name;

                      return (
                      <tr key={m.id ?? idx} className="hover:bg-slate-50/70 transition-colors">
                        <td className="py-3.5 px-4">
                          <div className="font-mono font-bold text-slate-900">
                            {m.transaction_number || `TX-${m.id}`}
                          </div>
                          {whName && (
                            <div className="text-[11px] text-slate-400 font-medium mt-0.5">{whName}</div>
                          )}
                        </td>
                        <td className="py-3.5 px-4" title={itemsTooltip || undefined}>
                          <div className="flex flex-wrap items-center gap-1.5">
                            <span className="font-bold text-slate-900">
                              {firstProductName}
                              {firstVariantName && firstVariantName !== 'Default' ? ` (${firstVariantName})` : ''}
                            </span>
                            {extraCount > 0 && (
                              <span className="px-1.5 py-0.5 rounded-md bg-teal-50 text-teal-800 border border-teal-200 text-[10px] font-bold tabular-nums">
                                +{extraCount.toLocaleString('id-ID')} item lainnya
                              </span>
                            )}
                          </div>
                          {firstSku && (
                            <div className="text-[11px] text-slate-400 font-mono mt-0.5">{firstSku}</div>
                          )}
                        </td>
                        <td className="py-3.5 px-4">
                          <span
                            className={`px-2 py-0.5 rounded-md text-[10px] uppercase font-black ${
                              isOutbound
                                ? 'bg-rose-50 text-rose-700 border border-rose-200'
                                : 'bg-emerald-50 text-emerald-800 border border-emerald-200'
                            }`}
                          >
                            {isOutbound ? 'Keluar (-)' : 'Masuk (+)'}
                          </span>
                        </td>
                        <td className="py-3.5 px-4 text-right font-black text-slate-900 tabular-nums">
                          {totalQty.toLocaleString('id-ID')}
                        </td>
                        <td className="py-3.5 px-4 text-slate-700 font-medium">
                          {m.notes || m.reference_type || m.transaction_type}
                        </td>
                        <td className="py-3.5 px-4 text-slate-400 font-mono text-[11px] whitespace-nowrap">
                          {m.created_at ? new Date(m.created_at).toLocaleString('id-ID') : '-'}
                        </td>
                      </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>
          </div>
        )}

        {/* Tab 5: Stock Counts (Stok Opname) */}
        {tab === 'stockCounts' && (
          <div className="bg-white rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
            <div className="p-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-teal-50/30">
              <div className="flex items-center space-x-2.5">
                <div className="w-9 h-9 rounded-xl bg-teal-100 text-[#0D9488] flex items-center justify-center font-bold">
                  <ClipboardList className="w-5 h-5" />
                </div>
                <div>
                  <h3 className="text-sm font-bold text-slate-900">Manajemen Sesi Stok Opname & Rekonsiliasi Variansi</h3>
                  <p className="text-xs text-slate-500">Membekukan snapshot persediaan riil, input lembar hitung fisik, dan rekonsiliasi otomatis selisih surplus/shrinkage.</p>
                </div>
              </div>
              <button
                onClick={() => setIsCreateCountModalOpen(true)}
                className="px-3.5 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold shadow-sm flex items-center space-x-1.5 transition-all self-start sm:self-auto cursor-pointer"
              >
                <Plus className="w-4 h-4" />
                <span>Buka Sesi Opname Baru</span>
              </button>
            </div>

            <div className="overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-slate-50 border-b border-slate-200 text-slate-600 font-extrabold uppercase tracking-wider">
                    <th className="py-3.5 px-4">Nomor Sesi Opname</th>
                    <th className="py-3.5 px-4">Gudang / Lokasi</th>
                    <th className="py-3.5 px-4">Tipe Cakupan</th>
                    <th className="py-3.5 px-4">Waktu Freeze Snapshot</th>
                    <th className="py-3.5 px-4 text-center">Status</th>
                    <th className="py-3.5 px-4 text-center">Jumlah SKU</th>
                    <th className="py-3.5 px-4 text-center">Aksi & Rekonsiliasi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {filteredStockCounts.length === 0 ? (
                    <tr>
                      <td colSpan={7} className="py-12 text-center text-slate-400">
                        <ClipboardList className="w-10 h-10 mx-auto text-slate-300 mb-2" />
                        <p className="font-bold text-slate-700">Belum Ada Sesi Stok Opname</p>
                        <p className="text-xs text-slate-500 mt-1">Klik tombol &quot;Buka Sesi Opname Baru&quot; untuk membekukan saldo dan memulai lembar hitung fisik.</p>
                      </td>
                    </tr>
                  ) : (
                    filteredStockCounts.map((sc) => (
                      <tr key={sc.id} className="hover:bg-slate-50/70 transition-colors">
                        <td className="py-3.5 px-4 font-mono font-bold text-slate-900">
                          <div>{sc.count_number}</div>
                          {sc.notes && <span className="text-[11px] text-slate-400 font-sans font-normal truncate max-w-xs block">{sc.notes}</span>}
                        </td>
                        <td className="py-3.5 px-4 font-bold text-slate-700">
                          {sc.warehouse?.name || `Gudang #${sc.warehouse_id}`}
                        </td>
                        <td className="py-3.5 px-4">
                          <span className="px-2 py-0.5 rounded-md text-[10px] uppercase font-black bg-slate-100 text-slate-700 border border-slate-200">
                            {sc.count_type === 'full' ? 'Menyeluruh (Full)' : sc.count_type === 'partial' ? 'Parsial (Partial)' : 'Siklus (Cyclic)'}
                          </span>
                        </td>
                        <td className="py-3.5 px-4 text-slate-500 font-mono text-[11px]">
                          {sc.snapshot_time ? new Date(sc.snapshot_time).toLocaleString('id-ID') : '-'}
                        </td>
                        <td className="py-3.5 px-4 text-center">
                          {sc.status === 'in_progress' && (
                            <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-teal-50 text-teal-800 border border-teal-200 inline-flex items-center space-x-1">
                              <RefreshCw className="w-3 h-3 text-teal-600 animate-spin" />
                              <span>Sedang Dihitung</span>
                            </span>
                          )}
                          {sc.status === 'completed' && (
                            <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-amber-50 text-amber-800 border border-amber-200 inline-flex items-center space-x-1">
                              <CheckCircle2 className="w-3 h-3 text-amber-600" />
                              <span>Siap Rekonsiliasi</span>
                            </span>
                          )}
                          {sc.status === 'adjusted' && (
                            <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-emerald-50 text-emerald-800 border border-emerald-200 inline-flex items-center space-x-1">
                              <CheckCheck className="w-3 h-3 text-emerald-600" />
                              <span>Selesai & Terjurnal</span>
                            </span>
                          )}
                          {sc.status === 'cancelled' && (
                            <span className="px-2.5 py-0.5 rounded-full text-[10px] font-black bg-slate-100 text-slate-500 border border-slate-200">
                              Dibatalkan
                            </span>
                          )}
                        </td>
                        <td className="py-3.5 px-4 text-center font-bold text-slate-800 tabular-nums">
                          {sc.items_count ?? (sc.items ? sc.items.length : 0)} SKU
                        </td>
                        <td className="py-3.5 px-4 text-center">
                          <button
                            onClick={() => openCountSheetModal(sc)}
                            className="px-3 py-1.5 bg-teal-50 hover:bg-[#0D9488] text-[#0D9488] hover:text-white rounded-xl text-xs font-bold transition-all inline-flex items-center space-x-1 cursor-pointer border border-teal-200"
                          >
                            <ClipboardList className="w-3.5 h-3.5" />
                            <span>{sc.status === 'adjusted' ? 'Lihat Lembar Opname' : 'Isi & Rekonsiliasi'}</span>
                          </button>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>
        )}

        {/* Tab 6: Master Gudang */}
        {tab === 'warehouses' && (
          <div className="bg-white rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
            <div className="p-4 sm:p-5 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
              <div>
                <h3 className="text-sm font-black text-slate-900 flex items-center gap-2">
                  <Building2 className="w-4 h-4 text-[#0D9488]" />
                  <span>Daftar Gudang &amp; Lokasi Penyimpanan</span>
                </h3>
                <p className="text-xs text-slate-500 mt-0.5">
                  Kelola gudang penyimpanan, gudang penjualan (outlet), gudang transit, maupun gudang barang rusak.
                </p>
              </div>
              <button
                type="button"
                onClick={openCreateWarehouseModal}
                className="inline-flex items-center gap-1.5 px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold shadow-xs transition-colors"
              >
                <Plus className="w-4 h-4" />
                <span>Tambah Gudang</span>
              </button>
            </div>

            {unmappedWarehouses.length > 0 && (
              <div className="mx-4 mt-4 p-3.5 rounded-2xl bg-amber-50 border border-amber-200 text-amber-900 text-xs flex items-start gap-2.5">
                <AlertTriangle className="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
                <div>
                  <p className="font-bold">
                    {unmappedWarehouses.length} gudang belum terhubung ke cabang mana pun
                  </p>
                  <p className="text-[11px] text-amber-800 mt-0.5">
                    Klik &ldquo;Atur Cabang&rdquo; pada gudang terkait untuk menentukan cabang yang dilayani oleh gudang tersebut.
                  </p>
                </div>
              </div>
            )}

            <div className="overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-slate-50 border-b border-slate-200 text-slate-500 font-black uppercase tracking-wider">
                    <th className="py-3.5 px-4">Kode</th>
                    <th className="py-3.5 px-4">Nama Gudang</th>
                    <th className="py-3.5 px-4">Tipe</th>
                    <th className="py-3.5 px-4">Cabang Terkait</th>
                    <th className="py-3.5 px-4">Alamat</th>
                    <th className="py-3.5 px-4 text-center">Status</th>
                    <th className="py-3.5 px-4 text-center">Aksi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {filteredWarehouses.length === 0 ? (
                    <tr>
                      <td colSpan={7} className="py-10 text-center text-slate-400">
                        Belum ada gudang terdaftar atau sesuai pencarian.
                      </td>
                    </tr>
                  ) : (
                    filteredWarehouses.map((wh) => (
                      <tr key={wh.id} className="hover:bg-slate-50/70 transition-colors">
                        <td className="py-3.5 px-4 font-mono font-bold text-slate-700 whitespace-nowrap">
                          {wh.warehouse_code}
                        </td>
                        <td className="py-3.5 px-4">
                          <div className="flex items-center gap-2">
                            <span className="font-bold text-slate-900">{wh.name}</span>
                            {Boolean(wh.is_default) && (
                              <span className="px-2 py-0.5 rounded-full bg-teal-50 text-teal-800 border border-teal-200 text-[10px] font-bold">
                                Default
                              </span>
                            )}
                          </div>
                        </td>
                        <td className="py-3.5 px-4 capitalize text-slate-600">{wh.warehouse_type || 'storage'}</td>
                        <td className="py-3.5 px-4 text-slate-600">
                          {(() => {
                            const whMaps = branchMappings.filter((m) => Number(m.warehouse_id) === Number(wh.id));
                            if (whMaps.length === 0) {
                              return <span className="text-slate-400">{wh.branch_name || 'Belum dipetakan'}</span>;
                            }
                            return (
                              <div className="flex flex-wrap gap-1">
                                {whMaps.map((m) => (
                                  <span
                                    key={m.id}
                                    className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-lg text-[10px] font-bold border ${
                                      m.status === 'inactive'
                                        ? 'bg-slate-100 text-slate-500 border-slate-200'
                                        : m.is_default
                                        ? 'bg-teal-50 text-teal-800 border-teal-200'
                                        : 'bg-white text-slate-700 border-slate-200'
                                    }`}
                                  >
                                    <span>{m.branch_name}</span>
                                    {Boolean(m.is_default) && <span>(Default)</span>}
                                  </span>
                                ))}
                              </div>
                            );
                          })()}
                        </td>
                        <td className="py-3.5 px-4 text-slate-500 max-w-xs truncate">{wh.address || '-'}</td>
                        <td className="py-3.5 px-4 text-center">
                          <span
                            className={`px-2.5 py-0.5 rounded-full text-[10px] font-bold ${
                              wh.status === 'inactive'
                                ? 'bg-slate-200 text-slate-600'
                                : 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                            }`}
                          >
                            {wh.status === 'inactive' ? 'Nonaktif' : 'Aktif'}
                          </span>
                        </td>
                        <td className="py-3.5 px-4 text-center">
                          <div className="inline-flex items-center gap-1.5">
                            <button
                              type="button"
                              onClick={() => {
                                setMappingWarehouse(wh);
                                setAttachBranchId('');
                                setAttachIsDefault(false);
                              }}
                              className="inline-flex items-center gap-1 px-3 py-1.5 bg-teal-50 border border-teal-200 hover:bg-teal-100 text-teal-800 rounded-xl text-xs font-bold transition-colors"
                            >
                              <Building2 className="w-3.5 h-3.5" />
                              <span>Atur Cabang</span>
                            </button>
                            <button
                              type="button"
                              onClick={() => openEditWarehouseModal(wh)}
                              className="inline-flex items-center gap-1 px-3 py-1.5 bg-white border border-slate-200 hover:border-teal-400 text-slate-700 hover:text-teal-700 rounded-xl text-xs font-bold transition-colors"
                            >
                              <Pencil className="w-3.5 h-3.5" />
                              <span>Edit</span>
                            </button>
                            {wh.can_delete && (
                              <button
                                type="button"
                                onClick={() => setDeletingWarehouseTarget(wh)}
                                className="inline-flex items-center gap-1 px-3 py-1.5 bg-rose-50 border border-rose-200 hover:bg-rose-100 text-rose-700 rounded-xl text-xs font-bold transition-colors"
                                title="Hapus gudang yang tidak memiliki relasi"
                              >
                                <Trash2 className="w-3.5 h-3.5" />
                                <span>Hapus</span>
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
        )}

        {/* Tab 7: Riwayat Pembelian Cepat */}
        {tab === 'quickPurchases' && (
          <QuickPurchaseHistorySection
            onOpenCreate={() => setIsQuickPurchaseOpen(true)}
            refreshTrigger={quickPurchaseRefreshKey}
          />
        )}
      </div>

      {/* Modal Penerimaan Barang Transfer (Parsial / Penuh) */}
      {receiveTransferModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in">
          <div className="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden p-6 border border-slate-100 space-y-4">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100">
              <div>
                <h3 className="text-base font-black text-slate-900">
                  Terima Barang: {receiveTransferModal.transfer_number}
                </h3>
                <p className="text-xs text-slate-500">
                  Gudang Tujuan: {receiveTransferModal.destination_warehouse?.name}
                </p>
              </div>
              <button type="button" onClick={() => setReceiveTransferModal(null)} className="text-slate-400 hover:text-slate-600">
                <X className="w-5 h-5" />
              </button>
            </div>
            <div className="space-y-2.5 max-h-60 overflow-y-auto">
              {(receiveTransferModal.items || []).map((it: any) => {
                const maxRem = Math.max(0, Number(it.shipped_qty || 0) - Number(it.received_qty || 0));
                if (maxRem <= 0) return null;
                return (
                  <div key={it.id} className="flex items-center justify-between gap-3 p-3 rounded-xl border border-slate-200 bg-slate-50/70 text-xs">
                    <div className="min-w-0 flex-1">
                      <div className="font-bold text-slate-900 truncate">
                        {it.variant?.product?.product_name || it.variant?.product?.name || `Varian #${it.product_variant_id}`}
                      </div>
                      <div className="text-[11px] text-slate-500 tabular-nums">
                        Sisa dalam perjalanan: {maxRem.toLocaleString('id-ID')}
                      </div>
                    </div>
                    <input
                      type="number"
                      min={0}
                      max={maxRem}
                      step="any"
                      value={receiveQtys[it.id] ?? maxRem}
                      onChange={(e) => {
                        const val = Math.min(maxRem, Math.max(0, Number(e.target.value || 0)));
                        setReceiveQtys((prev) => ({ ...prev, [it.id]: val }));
                      }}
                      className="w-24 px-2.5 py-1.5 border border-slate-300 rounded-xl text-right font-bold tabular-nums bg-white"
                    />
                  </div>
                );
              })}
            </div>
            <div>
              <label className="block text-[11px] font-bold text-slate-700 mb-1">Catatan Penerimaan (Opsional)</label>
              <input
                type="text"
                value={receiveNotes}
                onChange={(e) => setReceiveNotes(e.target.value)}
                placeholder="Mis. Barang diterima sesuai fisik"
                className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs"
              />
            </div>
            <div className="flex justify-end gap-2 pt-3 border-t border-slate-100">
              <button
                type="button"
                onClick={() => setReceiveTransferModal(null)}
                className="px-4 py-2 border border-slate-200 rounded-xl text-xs font-bold text-slate-600"
              >
                Batal
              </button>
              <button
                type="button"
                disabled={isTransferActionLoading}
                onClick={async () => {
                  setIsTransferActionLoading(true);
                  try {
                    const itemsPayload = Object.entries(receiveQtys)
                      .map(([itemId, qty]) => ({ item_id: Number(itemId), quantity: Number(qty) }))
                      .filter((x) => x.quantity > 0);
                    await inventoryService.receiveTransfer(receiveTransferModal.id, {
                      items: itemsPayload,
                      notes: receiveNotes || undefined,
                    });
                    setReceiveTransferModal(null);
                    await loadData();
                    showAppNotice('Penerimaan barang berhasil disimpan.');
                  } catch (err: any) {
                    showAppNotice(err?.response?.data?.message || 'Gagal menyimpan penerimaan.', 'error');
                  } finally {
                    setIsTransferActionLoading(false);
                  }
                }}
                className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold"
              >
                Simpan Penerimaan
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Modal Detail Transfer */}
      {transferDetailModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in">
          <div className="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden p-6 border border-slate-100 space-y-3 text-xs">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100">
              <h3 className="text-base font-black text-slate-900">Detail Transfer {transferDetailModal.transfer_number}</h3>
              <button type="button" onClick={() => setTransferDetailModal(null)} className="text-slate-400 hover:text-slate-600">
                <X className="w-5 h-5" />
              </button>
            </div>
            <div className="grid grid-cols-2 gap-2 text-slate-600">
              <div>Asal: <span className="font-bold text-slate-900">{transferDetailModal.source_warehouse?.name}</span></div>
              <div>Tujuan: <span className="font-bold text-slate-900">{transferDetailModal.destination_warehouse?.name}</span></div>
              <div>Pembuat: <span className="font-bold text-slate-900">{transferDetailModal.creator?.name || '-'}</span></div>
              <div>Disetujui: <span className="font-bold text-slate-900">{transferDetailModal.approver?.name || '-'}</span></div>
            </div>
            <div className="space-y-1.5 max-h-44 overflow-y-auto pt-2 border-t border-slate-100">
              {(transferDetailModal.items || []).map((it: any) => (
                <div key={it.id} className="flex justify-between tabular-nums py-1 border-b border-slate-50">
                  <span className="font-bold text-slate-800">{it.variant?.product?.product_name || `Varian #${it.product_variant_id}`}</span>
                  <span>
                    Minta {Number(it.requested_qty).toLocaleString('id-ID')} | Kirim {Number(it.shipped_qty).toLocaleString('id-ID')} | Terima {Number(it.received_qty).toLocaleString('id-ID')}
                  </span>
                </div>
              ))}
            </div>
            {Array.isArray(transferDetailModal.receipts) && transferDetailModal.receipts.length > 0 && (
              <div className="pt-2 border-t border-slate-100 space-y-1">
                <div className="font-bold text-slate-700">Riwayat Penerimaan:</div>
                {transferDetailModal.receipts.map((rc: any) => (
                  <div key={rc.id} className="text-[11px] text-slate-600 flex justify-between">
                    <span>{rc.receipt_number} ({rc.received_by_name || '-'})</span>
                    <span>{rc.received_date ? new Date(rc.received_date).toLocaleString('id-ID') : '-'}</span>
                  </div>
                ))}
              </div>
            )}
          </div>
        </div>
      )}

      {/* Modal Mapping Cabang–Gudang */}
      {mappingWarehouse && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in">
          <div className="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden p-6 border border-slate-100 space-y-4">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100">
              <div>
                <h3 className="text-base font-black text-slate-900">
                  Cabang Terhubung: {mappingWarehouse.name}
                </h3>
                <p className="text-xs text-slate-500">
                  Pilih cabang yang dapat menggunakan gudang ini dan tentukan gudang default per cabang.
                </p>
              </div>
              <button
                type="button"
                onClick={() => setMappingWarehouse(null)}
                className="text-slate-400 hover:text-slate-600"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="space-y-2 max-h-56 overflow-y-auto">
              {branchMappings
                .filter((m) => Number(m.warehouse_id) === Number(mappingWarehouse.id))
                .map((m) => (
                  <div
                    key={m.id}
                    className="flex items-center justify-between gap-2 p-2.5 rounded-xl border border-slate-200 bg-slate-50/70 text-xs"
                  >
                    <div>
                      <span className="font-bold text-slate-900">{m.branch_name}</span>
                      <span className="ml-2 text-[10px] text-slate-500">({m.branch_code})</span>
                    </div>
                    <div className="flex items-center gap-1.5">
                      <button
                        type="button"
                        disabled={isMappingSaving || m.status === 'inactive' || Boolean(m.is_default)}
                        onClick={async () => {
                          setIsMappingSaving(true);
                          try {
                            await inventoryService.updateBranchWarehouse(m.id, { is_default: true });
                            await loadData();
                            showAppNotice('Gudang default cabang berhasil diperbarui.');
                          } catch (err: any) {
                            showAppNotice(err?.response?.data?.message || 'Gagal mengatur default.', 'error');
                          } finally {
                            setIsMappingSaving(false);
                          }
                        }}
                        className={`px-2.5 py-1 rounded-lg text-[10px] font-bold border ${
                          m.is_default
                            ? 'bg-teal-600 text-white border-teal-600'
                            : 'bg-white text-slate-700 border-slate-200 hover:border-teal-400 disabled:opacity-40'
                        }`}
                      >
                        {m.is_default ? 'Default Cabang' : 'Jadikan Default'}
                      </button>
                      <button
                        type="button"
                        disabled={isMappingSaving}
                        onClick={async () => {
                          setIsMappingSaving(true);
                          try {
                            await inventoryService.updateBranchWarehouse(m.id, {
                              status: m.status === 'active' ? 'inactive' : 'active',
                            });
                            await loadData();
                          } catch (err: any) {
                            showAppNotice(err?.response?.data?.message || 'Gagal mengubah status.', 'error');
                          } finally {
                            setIsMappingSaving(false);
                          }
                        }}
                        className="px-2.5 py-1 rounded-lg text-[10px] font-bold bg-white border border-slate-200 text-slate-700 hover:bg-slate-100"
                      >
                        {m.status === 'active' ? 'Nonaktifkan' : 'Aktifkan'}
                      </button>
                      <button
                        type="button"
                        disabled={isMappingSaving}
                        onClick={async () => {
                          setIsMappingSaving(true);
                          try {
                            await inventoryService.detachBranchWarehouse(m.id);
                            await loadData();
                            showAppNotice('Relasi cabang dilepaskan.');
                          } catch (err: any) {
                            showAppNotice(err?.response?.data?.message || 'Gagal melepaskan relasi.', 'error');
                          } finally {
                            setIsMappingSaving(false);
                          }
                        }}
                        className="px-2.5 py-1 rounded-lg text-[10px] font-bold bg-rose-50 border border-rose-200 text-rose-700 hover:bg-rose-100"
                      >
                        Lepas
                      </button>
                    </div>
                  </div>
                ))}
            </div>

            <div className="pt-3 border-t border-slate-100 flex flex-wrap items-center gap-2 text-xs">
              <select
                value={attachBranchId}
                onChange={(e) => setAttachBranchId(e.target.value ? Number(e.target.value) : '')}
                className="flex-1 min-w-[160px] px-3 py-2 border border-slate-300 rounded-xl bg-white font-semibold"
              >
                <option value="">Pilih cabang untuk dihubungkan...</option>
                {branchList
                  .filter(
                    (b) =>
                      !branchMappings.some(
                        (m) =>
                          Number(m.warehouse_id) === Number(mappingWarehouse.id) &&
                          Number(m.branch_id) === Number(b.id)
                      )
                  )
                  .map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.name}
                    </option>
                  ))}
              </select>
              <label className="inline-flex items-center gap-1.5 text-slate-700 font-semibold">
                <input
                  type="checkbox"
                  checked={attachIsDefault}
                  onChange={(e) => setAttachIsDefault(e.target.checked)}
                  className="rounded border-slate-300 text-[#0D9488]"
                />
                <span>Default</span>
              </label>
              <button
                type="button"
                disabled={!attachBranchId || isMappingSaving}
                onClick={async () => {
                  if (!attachBranchId) return;
                  setIsMappingSaving(true);
                  try {
                    await inventoryService.attachBranchWarehouse({
                      branch_id: Number(attachBranchId),
                      warehouse_id: Number(mappingWarehouse.id),
                      is_default: attachIsDefault,
                      status: 'active',
                    });
                    setAttachBranchId('');
                    setAttachIsDefault(false);
                    await loadData();
                    showAppNotice('Gudang berhasil dihubungkan ke cabang.');
                  } catch (err: any) {
                    showAppNotice(err?.response?.data?.message || 'Gagal menghubungkan cabang.', 'error');
                  } finally {
                    setIsMappingSaving(false);
                  }
                }}
                className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] disabled:opacity-50 text-white rounded-xl font-bold"
              >
                Hubungkan
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Modal Tambah / Edit Gudang */}
      {isWarehouseModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in">
          <div className="bg-white rounded-3xl shadow-2xl w-full max-w-md overflow-hidden p-6 border border-slate-100">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
              <h3 className="text-base font-black text-slate-900 flex items-center space-x-2">
                <Building2 className="w-5 h-5 text-[#0D9488]" />
                <span>{editingWarehouseId ? 'Edit Data Gudang' : 'Tambah Gudang Baru'}</span>
              </h3>
              <button
                type="button"
                onClick={() => setIsWarehouseModalOpen(false)}
                className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <form onSubmit={handleSaveWarehouse} className="space-y-3.5 text-xs">
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block font-bold text-slate-700 mb-1">Kode Gudang</label>
                  <input
                    type="text"
                    value={whCode}
                    onChange={(e) => setWhCode(e.target.value)}
                    placeholder="WH-PUSAT"
                    className="w-full px-3 py-2 rounded-xl border border-slate-300 uppercase font-mono"
                    required
                  />
                </div>
                <div>
                  <label className="block font-bold text-slate-700 mb-1">Tipe Gudang</label>
                  <select
                    value={whType}
                    onChange={(e) => setWhType(e.target.value as any)}
                    className="w-full px-3 py-2 rounded-xl border border-slate-300 bg-white"
                  >
                    <option value="storage">Penyimpanan (Storage)</option>
                    <option value="sales">Penjualan / Outlet (Sales)</option>
                    <option value="transit">Transit</option>
                    <option value="damaged">Barang Rusak / Retur</option>
                    <option value="other">Lainnya</option>
                  </select>
                </div>
              </div>

              <div>
                <label className="block font-bold text-slate-700 mb-1">Nama Gudang</label>
                <input
                  type="text"
                  value={whName}
                  onChange={(e) => setWhName(e.target.value)}
                  placeholder="Gudang Utama / Cabang..."
                  className="w-full px-3 py-2 rounded-xl border border-slate-300"
                  required
                />
              </div>

              <div>
                <label className="block font-bold text-slate-700 mb-1">Alamat Gudang (Opsional)</label>
                <textarea
                  rows={2}
                  value={whAddress}
                  onChange={(e) => setWhAddress(e.target.value)}
                  placeholder="Alamat lengkap lokasi gudang..."
                  className="w-full px-3 py-2 rounded-xl border border-slate-300"
                />
              </div>

              <div className="grid grid-cols-2 gap-3 items-center pt-1">
                <label className="inline-flex items-center gap-2 cursor-pointer">
                  <input
                    type="checkbox"
                    checked={whIsDefault}
                    onChange={(e) => setWhIsDefault(e.target.checked)}
                    className="rounded text-teal-600"
                  />
                  <span className="font-bold text-slate-700">Jadikan Gudang Default</span>
                </label>

                {editingWarehouseId && (
                  <select
                    value={whStatus}
                    onChange={(e) => setWhStatus(e.target.value as 'active' | 'inactive')}
                    className="px-3 py-2 rounded-xl border border-slate-300 bg-white font-bold"
                  >
                    <option value="active">Status: Aktif</option>
                    <option value="inactive">Status: Nonaktif</option>
                  </select>
                )}
              </div>

              <div className="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-slate-100">
                <div>
                  {editingWarehouseId && (() => {
                    const editingWh = warehouses.find((w) => w.id === editingWarehouseId);
                    if (editingWh?.can_delete) {
                      return (
                        <button
                          type="button"
                          onClick={() => setDeletingWarehouseTarget(editingWh)}
                          className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 text-xs font-bold transition-colors"
                        >
                          <Trash2 className="w-3.5 h-3.5" />
                          <span>Hapus Gudang</span>
                        </button>
                      );
                    }
                    return (
                      <span className="text-[11px] text-slate-400">
                        {editingWh?.is_default
                          ? 'Gudang default tidak dapat dihapus.'
                          : 'Gudang memiliki relasi; gunakan Nonaktif jika tidak dipakai.'}
                      </span>
                    );
                  })()}
                </div>

                <div className="flex justify-end gap-2">
                  <button
                    type="button"
                    onClick={() => setIsWarehouseModalOpen(false)}
                    className="px-4 py-2 rounded-xl border border-slate-200 text-slate-700 font-bold"
                  >
                    Batal
                  </button>
                  <button
                    type="submit"
                    disabled={whSubmitting}
                    className="px-4 py-2 rounded-xl bg-[#0D9488] hover:bg-[#0F766E] text-white font-bold"
                  >
                    {whSubmitting ? 'Menyimpan...' : 'Simpan Gudang'}
                  </button>
                </div>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Konfirmasi Hapus Gudang */}
      {deletingWarehouseTarget && (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4">
          <div className="bg-white rounded-2xl shadow-2xl border border-slate-200 w-full max-w-md p-5 space-y-4">
            <div className="flex items-start gap-3">
              <div className="w-10 h-10 rounded-xl bg-rose-50 border border-rose-200 flex items-center justify-center shrink-0">
                <Trash2 className="w-5 h-5 text-rose-600" />
              </div>
              <div>
                <h4 className="text-sm font-extrabold text-slate-900">Hapus Gudang?</h4>
                <p className="text-xs text-slate-600 mt-1">
                  Anda yakin ingin menghapus gudang <strong>{deletingWarehouseTarget.name}</strong> ({deletingWarehouseTarget.warehouse_code})? Tindakan ini tidak dapat dibatalkan.
                </p>
              </div>
            </div>
            <div className="flex justify-end gap-2 pt-2 border-t border-slate-100">
              <button
                type="button"
                disabled={whDeleting}
                onClick={() => setDeletingWarehouseTarget(null)}
                className="px-4 py-2 rounded-xl border border-slate-200 text-slate-700 text-xs font-bold"
              >
                Batal
              </button>
              <button
                type="button"
                disabled={whDeleting}
                onClick={handleConfirmDeleteWarehouse}
                className="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold disabled:opacity-50"
              >
                {whDeleting ? 'Menghapus...' : 'Ya, Hapus Gudang'}
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Modal 1: Transfer Antar Gudang (Multi-Item & Terhubung Stok Gudang Asal) */}
      {isTransferModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-2 sm:p-5 animate-fade-in">
          <form
            onSubmit={handleTransferSubmit}
            className="bg-white rounded-3xl shadow-2xl w-full max-w-5xl h-[90vh] flex flex-col overflow-hidden border border-slate-200"
          >
            {/* Header */}
            <div className="px-5 py-4 border-b border-slate-200 bg-teal-50/40 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shrink-0">
              <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-2xl bg-[#0D9488] text-white flex items-center justify-center shrink-0">
                  <Truck className="w-5 h-5" />
                </div>
                <div>
                  <h3 className="text-base sm:text-lg font-black text-slate-900 tracking-tight">
                    Transfer Stok Antar Gudang
                  </h3>
                  <p className="text-xs text-slate-500">
                    Pilih barang yang tersedia di gudang asal (bisa lebih dari 1 item dalam sekali kirim).
                  </p>
                </div>
              </div>
              <div className="flex items-center gap-2 self-end sm:self-auto">
                <button
                  type="button"
                  onClick={() => setIsTransferModalOpen(false)}
                  className="px-4 py-2 border border-slate-200 bg-white text-slate-600 rounded-xl text-xs font-bold hover:bg-slate-50 cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={isSubmittingTransfer || transferItems.length === 0 || sourceWhId === destWhId}
                  className="px-5 py-2 bg-[#0D9488] hover:bg-[#0F766E] disabled:bg-slate-400 text-white rounded-xl text-xs font-bold shadow-md shadow-teal-900/20 cursor-pointer flex items-center gap-1.5"
                >
                  <Truck className="w-4 h-4" />
                  <span>
                    {isSubmittingTransfer
                      ? 'Memproses Transfer...'
                      : `Kirim & Eksekusi (${transferItems.length} Item)`}
                  </span>
                </button>
              </div>
            </div>

            {/* Warehouse & Notes Strip */}
            <div className="p-4 sm:px-5 bg-slate-50 border-b border-slate-200 grid grid-cols-1 md:grid-cols-3 gap-3 shrink-0">
              <div>
                <label className="block text-[11px] font-bold text-slate-700 mb-1">Gudang Asal (Pengirim)</label>
                <select
                  value={sourceWhId}
                  onChange={(e) => {
                    const nextSrc = Number(e.target.value);
                    setSourceWhId(nextSrc);
                    if (destWhId === nextSrc) {
                      const other = warehouses.find((w) => w.id !== nextSrc);
                      if (other) setDestWhId(other.id);
                    }
                  }}
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none bg-white"
                >
                  {warehouses.map((wh) => (
                    <option key={wh.id} value={wh.id}>
                      {wh.name} ({wh.warehouse_code})
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label className="block text-[11px] font-bold text-slate-700 mb-1">Gudang Tujuan (Penerima)</label>
                <select
                  value={destWhId}
                  onChange={(e) => setDestWhId(Number(e.target.value))}
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none bg-white"
                >
                  {warehouses.map((wh) => (
                    <option key={wh.id} value={wh.id} disabled={wh.id === sourceWhId}>
                      {wh.name} ({wh.warehouse_code})
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label className="block text-[11px] font-bold text-slate-700 mb-1">Catatan / No. Surat Jalan</label>
                <input
                  type="text"
                  value={transferNotes}
                  onChange={(e) => setTransferNotes(e.target.value)}
                  placeholder="Contoh: SJ-TRF-001 / Pengiriman rutin"
                  className="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] focus:outline-none"
                />
              </div>
            </div>

            {/* Dual-Pane Body: Kiri = Stok Gudang Asal, Kanan = Daftar Barang Ditransfer */}
            <div className="flex-1 grid grid-cols-1 lg:grid-cols-12 min-h-0 overflow-hidden divide-y lg:divide-y-0 lg:divide-x divide-slate-200">
              {/* Kiri: Pilih Barang dari Gudang Asal */}
              <div className="lg:col-span-6 flex flex-col min-h-0 overflow-hidden">
                <div className="p-3.5 border-b border-slate-100 bg-white space-y-2 shrink-0">
                  <div className="flex items-center justify-between">
                    <span className="text-xs font-extrabold text-slate-800">
                      Stok Tersedia di Gudang Asal ({transferSourceBalances.length})
                    </span>
                  </div>
                  <div className="relative">
                    <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
                    <input
                      type="text"
                      value={transferProductSearch}
                      onChange={(e) => setTransferProductSearch(e.target.value)}
                      placeholder="Cari nama produk atau SKU di gudang asal..."
                      className="w-full pl-9 pr-8 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#0D9488]"
                    />
                    {transferProductSearch && (
                      <button
                        type="button"
                        onClick={() => setTransferProductSearch('')}
                        className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                      >
                        <X className="w-3.5 h-3.5" />
                      </button>
                    )}
                  </div>
                </div>

                <div className="flex-1 overflow-y-auto p-3 space-y-1.5">
                  {isLoadingTransferSource ? (
                    <div className="py-12 text-center text-xs text-slate-400 font-semibold">
                      Memuat stok gudang asal...
                    </div>
                  ) : transferSourceBalances.length === 0 ? (
                    <div className="py-12 text-center text-xs text-slate-400">
                      Gudang asal belum memiliki barang dengan stok tersedia (&gt; 0).
                    </div>
                  ) : (
                    transferSourceBalances
                      .filter((b) => {
                        if (!transferProductSearch.trim()) return true;
                        const q = transferProductSearch.toLowerCase();
                        return (
                          (b.product_name || '').toLowerCase().includes(q) ||
                          (b.sku || '').toLowerCase().includes(q)
                        );
                      })
                      .map((b) => {
                        const alreadyAdded = transferItems.some((it) => it.product_variant_id === b.product_variant_id);
                        return (
                          <div
                            key={b.product_variant_id}
                            className={`p-2.5 rounded-xl border flex items-center justify-between gap-2 text-xs transition-colors ${
                              alreadyAdded
                                ? 'bg-teal-50/50 border-teal-200'
                                : 'bg-white border-slate-200 hover:border-teal-300'
                            }`}
                          >
                            <div className="min-w-0">
                              <div className="font-bold text-slate-900 truncate">{b.product_name}</div>
                              <div className="text-[11px] text-slate-500 font-mono tabular-nums">
                                {b.sku} · Tersedia:{' '}
                                <span className="font-bold text-teal-700">
                                  {Number(b.available_qty).toLocaleString('id-ID')} {b.unit || 'Pcs'}
                                </span>
                              </div>
                            </div>
                            <button
                              type="button"
                              disabled={alreadyAdded}
                              onClick={() => {
                                setTransferItems((prev) => [
                                  ...prev,
                                  {
                                    product_variant_id: b.product_variant_id,
                                    product_name: b.product_name,
                                    sku: b.sku,
                                    available_qty: Number(b.available_qty),
                                    quantity: Math.min(5, Number(b.available_qty)),
                                    unit: b.unit || 'Pcs',
                                  },
                                ]);
                              }}
                              className={`px-3 py-1.5 rounded-lg text-[11px] font-bold shrink-0 cursor-pointer ${
                                alreadyAdded
                                  ? 'bg-teal-100 text-teal-800 cursor-default'
                                  : 'bg-[#0D9488] hover:bg-[#0F766E] text-white'
                              }`}
                            >
                              {alreadyAdded ? 'Ditambahkan' : '+ Pilih'}
                            </button>
                          </div>
                        );
                      })
                  )}
                </div>
              </div>

              {/* Kanan: Daftar Barang yang Akan Ditransfer */}
              <div className="lg:col-span-6 flex flex-col min-h-0 overflow-hidden bg-slate-50/50">
                <div className="p-3.5 border-b border-slate-200 bg-white flex items-center justify-between shrink-0">
                  <span className="text-xs font-extrabold text-slate-800">
                    Daftar Barang Ditransfer ({transferItems.length} Item)
                  </span>
                  {transferItems.length > 0 && (
                    <button
                      type="button"
                      onClick={() => setTransferItems([])}
                      className="text-[11px] font-bold text-rose-600 hover:underline cursor-pointer"
                    >
                      Kosongkan
                    </button>
                  )}
                </div>

                <div className="flex-1 overflow-y-auto p-3 space-y-2">
                  {transferItems.length === 0 ? (
                    <div className="py-12 text-center text-xs text-slate-400">
                      Klik tombol <strong>+ Pilih</strong> pada daftar stok gudang asal di sebelah kiri untuk menambahkan barang.
                    </div>
                  ) : (
                    transferItems.map((it, idx) => {
                      const remaining = Math.max(0, it.available_qty - it.quantity);
                      return (
                        <div
                          key={it.product_variant_id}
                          className="p-3 bg-white rounded-xl border border-slate-200 space-y-2 text-xs"
                        >
                          <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0">
                              <div className="font-bold text-slate-900 truncate">{it.product_name}</div>
                              <div className="text-[10.5px] text-slate-500 font-mono tabular-nums">
                                {it.sku} · Stok Asal: {it.available_qty.toLocaleString('id-ID')} → Sisa:{' '}
                                <strong className="text-slate-800">{remaining.toLocaleString('id-ID')}</strong>
                              </div>
                            </div>
                            <button
                              type="button"
                              onClick={() =>
                                setTransferItems((prev) => prev.filter((_, i) => i !== idx))
                              }
                              className="p-1 text-slate-400 hover:text-rose-600 cursor-pointer"
                              title="Hapus item"
                            >
                              <X className="w-4 h-4" />
                            </button>
                          </div>

                          <div className="flex items-center justify-between gap-2 pt-1 border-t border-slate-100">
                            <span className="text-[11px] font-bold text-slate-600">Jumlah Kirim ({it.unit}):</span>
                            <div className="flex items-stretch gap-1 w-32">
                              <FormattedNumberInput
                                min={1}
                                max={it.available_qty}
                                value={it.quantity}
                                onChange={(val) => {
                                  const clamped = Math.min(it.available_qty, Math.max(1, val));
                                  setTransferItems((prev) =>
                                    prev.map((row, i) => (i === idx ? { ...row, quantity: clamped } : row))
                                  );
                                }}
                                className="flex-1 min-w-0 px-2.5 py-1.5 border border-slate-300 rounded-lg text-xs font-black text-right tabular-nums focus:ring-2 focus:ring-[#0D9488] outline-none"
                              />
                              <div className="flex flex-col border border-slate-300 rounded-lg overflow-hidden bg-slate-50 shrink-0">
                                <button
                                  type="button"
                                  onClick={() =>
                                    setTransferItems((prev) =>
                                      prev.map((row, i) =>
                                        i === idx
                                          ? { ...row, quantity: Math.min(row.available_qty, row.quantity + 1) }
                                          : row
                                      )
                                    )
                                  }
                                  className="flex-1 px-1.5 hover:bg-teal-50 text-slate-700 hover:text-[#0D9488] border-b border-slate-200 flex items-center justify-center cursor-pointer"
                                >
                                  <ChevronUp className="w-3 h-3" />
                                </button>
                                <button
                                  type="button"
                                  onClick={() =>
                                    setTransferItems((prev) =>
                                      prev.map((row, i) =>
                                        i === idx
                                          ? { ...row, quantity: Math.max(1, row.quantity - 1) }
                                          : row
                                      )
                                    )
                                  }
                                  className="flex-1 px-1.5 hover:bg-rose-50 text-slate-700 hover:text-rose-600 flex items-center justify-center cursor-pointer"
                                >
                                  <ChevronDown className="w-3 h-3" />
                                </button>
                              </div>
                            </div>
                          </div>
                        </div>
                      );
                    })
                  )}
                </div>
              </div>
            </div>
          </form>
        </div>
      )}

      {/* Modal 2: Adjust Stock Opname */}
      {isAdjustModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in">
          <div className="bg-white rounded-3xl shadow-2xl w-full max-w-md overflow-hidden p-6 border border-slate-100">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
              <h3 className="text-base font-black text-slate-900 flex items-center space-x-2">
                <ArrowDownUp className="w-5 h-5 text-[#0D9488]" />
                <span>Penyesuaian Fisik Stok Opname</span>
              </h3>
              <button
                onClick={() => setIsAdjustModalOpen(false)}
                className="p-1 text-slate-400 hover:text-slate-600 rounded-lg cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <form onSubmit={handleAdjustSubmit} className="space-y-4">
              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1">Gudang</label>
                <select
                  value={adjustWarehouseId}
                  onChange={(e) => setAdjustWarehouseId(Number(e.target.value))}
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none bg-white"
                >
                  {warehouses.map((wh) => (
                    <option key={wh.id} value={wh.id}>
                      {wh.name} ({wh.warehouse_code})
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1">Cari &amp; Pilih Produk</label>
                <input
                  type="text"
                  value={adjustProductSearch}
                  onChange={(e) => setAdjustProductSearch(e.target.value)}
                  placeholder="Ketik nama produk atau SKU..."
                  className="w-full px-3 py-2 mb-2 bg-slate-50 border border-slate-200 rounded-xl text-xs focus:bg-white focus:ring-2 focus:ring-[#0D9488] focus:outline-none"
                />
                <select
                  value={selectedVariantId}
                  onChange={(e) => setSelectedVariantId(Number(e.target.value))}
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] focus:outline-none bg-white font-bold"
                >
                  {catalogVariants.length === 0 ? (
                    <option value={0}>Belum ada produk di katalog</option>
                  ) : (
                    catalogVariants
                      .filter((v) => {
                        if (!adjustProductSearch.trim()) return true;
                        const q = adjustProductSearch.toLowerCase();
                        return (
                          (v.product_name || '').toLowerCase().includes(q) ||
                          (v.sku || '').toLowerCase().includes(q)
                        );
                      })
                      .map((v) => {
                        const bal = adjustWarehouseBalances.find((b) => b.product_variant_id === v.product_variant_id);
                        const qty = bal ? Number(bal.available_qty) : 0;
                        return (
                          <option key={v.product_variant_id} value={v.product_variant_id}>
                            {v.product_name} ({v.sku}) — Stok: {qty.toLocaleString('id-ID')}
                          </option>
                        );
                      })
                  )}
                </select>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">Tipe Mutasi</label>
                  <select
                    value={adjustType}
                    onChange={(e: any) => setAdjustType(e.target.value)}
                    className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] focus:outline-none bg-white font-bold"
                  >
                    <option value="increase">Tambah (+)</option>
                    <option value="decrease">Kurang (-)</option>
                    <option value="set">Set Nilai Absolut</option>
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">
                    {adjustType === 'set' ? 'Target Stok Akhir' : 'Jumlah Mutasi'}
                  </label>
                  <div className="flex items-stretch gap-1">
                    <FormattedNumberInput
                      required
                      min={adjustType === 'set' ? 0 : 1}
                      value={adjustedQty}
                      onChange={(val) => setAdjustedQty(val)}
                      onKeyDown={(e) => {
                        const minVal = adjustType === 'set' ? 0 : 1;
                        if (e.key === 'ArrowUp') {
                          e.preventDefault();
                          setAdjustedQty((prev) => prev + 1);
                        } else if (e.key === 'ArrowDown') {
                          e.preventDefault();
                          setAdjustedQty((prev) => Math.max(minVal, prev - 1));
                        }
                      }}
                      className="flex-1 min-w-0 px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none tabular-nums"
                    />
                    <div className="flex flex-col border border-slate-300 rounded-xl overflow-hidden bg-slate-50 shrink-0">
                      <button
                        type="button"
                        onClick={() => setAdjustedQty((prev) => prev + 1)}
                        className="flex-1 px-2 hover:bg-teal-50 text-slate-700 hover:text-[#0D9488] border-b border-slate-200 flex items-center justify-center transition-colors cursor-pointer"
                        title="Tambah 1"
                        aria-label="Tambah jumlah"
                      >
                        <ChevronUp className="w-3.5 h-3.5" />
                      </button>
                      <button
                        type="button"
                        onClick={() => {
                          const minVal = adjustType === 'set' ? 0 : 1;
                          setAdjustedQty((prev) => Math.max(minVal, prev - 1));
                        }}
                        className="flex-1 px-2 hover:bg-rose-50 text-slate-700 hover:text-rose-600 flex items-center justify-center transition-colors cursor-pointer"
                        title="Kurangi 1"
                        aria-label="Kurangi jumlah"
                      >
                        <ChevronDown className="w-3.5 h-3.5" />
                      </button>
                    </div>
                  </div>
                </div>
              </div>

              {(() => {
                const bal = adjustWarehouseBalances.find((b) => b.product_variant_id === selectedVariantId);
                const currentQty = bal ? Number(bal.available_qty) : 0;
                const nextQty =
                  adjustType === 'set'
                    ? adjustedQty
                    : adjustType === 'increase'
                    ? currentQty + adjustedQty
                    : Math.max(0, currentQty - adjustedQty);
                const diff = nextQty - currentQty;
                const isInsufficient = adjustType === 'decrease' && adjustedQty > currentQty;

                return (
                  <div
                    className={`p-3 rounded-xl border text-xs flex items-center justify-between ${
                      isInsufficient
                        ? 'bg-rose-50 border-rose-200 text-rose-800'
                        : 'bg-slate-50 border-slate-200 text-slate-700'
                    }`}
                  >
                    <div>
                      <span className="text-[11px] font-bold block">Pratinjau Saldo Gudang</span>
                      <span className="text-[11px] tabular-nums">
                        Saat ini: <strong>{currentQty.toLocaleString('id-ID')}</strong> → Akhir:{' '}
                        <strong>{nextQty.toLocaleString('id-ID')}</strong>
                      </span>
                    </div>
                    <span
                      className={`px-2 py-0.5 rounded-md font-black tabular-nums ${
                        diff > 0
                          ? 'bg-emerald-100 text-emerald-800'
                          : diff < 0
                          ? 'bg-rose-100 text-rose-800'
                          : 'bg-slate-200 text-slate-700'
                      }`}
                    >
                      {diff > 0 ? `+${diff.toLocaleString('id-ID')}` : diff.toLocaleString('id-ID')}
                    </span>
                  </div>
                );
              })()}

              {adjustType !== 'decrease' && (
                <div>
                  <label className="block text-xs font-bold text-slate-700 mb-1">
                    Harga Modal per Unit (Opsional)
                  </label>
                  <OptionalFormattedNumberInput
                    min={0}
                    value={adjustUnitCost}
                    onChange={(val) => setAdjustUnitCost(val)}
                    placeholder="Kosongkan agar harga pokok tidak berubah"
                    className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none"
                  />
                </div>
              )}

              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1">Alasan Penyesuaian</label>
                <input
                  type="text"
                  required
                  value={reason}
                  onChange={(e) => setReason(e.target.value)}
                  placeholder="Contoh: Stok opname barang masuk tambahan"
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] focus:outline-none"
                />
              </div>

              <div className="flex items-center justify-end space-x-2 pt-3 border-t border-slate-100">
                <button
                  type="button"
                  onClick={() => setIsAdjustModalOpen(false)}
                  className="px-4 py-2 border border-slate-200 text-slate-600 rounded-xl text-xs font-bold hover:bg-slate-50 cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold shadow-md shadow-teal-900/20 cursor-pointer"
                >
                  Posting Mutasi
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Modal 3: Setting Reorder Point */}
      {isReorderModalOpen && reorderTargetItem && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in">
          <div className="bg-white rounded-3xl shadow-2xl w-full max-w-md overflow-hidden p-6 border border-slate-100">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
              <h3 className="text-base font-black text-slate-900 flex items-center space-x-2">
                <Sliders className="w-5 h-5 text-teal-600" />
                <span>Konfigurasi Reorder Point (ROP)</span>
              </h3>
              <button
                onClick={() => setIsReorderModalOpen(false)}
                className="p-1 text-slate-400 hover:text-slate-600 rounded-lg cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="p-3 bg-slate-50 rounded-2xl border border-slate-200 mb-4">
              <div className="text-xs font-bold text-slate-800">{reorderTargetItem.product_name}</div>
              <div className="text-[11px] text-slate-500 font-mono">{reorderTargetItem.sku} • {reorderTargetItem.warehouse_name}</div>
              <div className="text-xs font-bold text-[#0D9488] mt-1 tabular-nums">
                Sisa Stok Saat Ini: {reorderTargetItem.available_qty} {reorderTargetItem.unit || reorderTargetItem.unit_name || 'pcs'}
              </div>
            </div>

            <form onSubmit={handleReorderSave} className="space-y-4">
              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1">
                  Ambang Batas Minimum (Safety Stock)
                </label>
                <FormattedNumberInput
                  required
                  min={0}
                  value={minStockInput}
                  onChange={(val) => setMinStockInput(val)}
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none tabular-nums"
                />
                <p className="text-[10px] text-slate-400 mt-0.5">Bila stok di bawah angka ini, status menjadi Kritis.</p>
              </div>

              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1">
                  Titik Reorder Point (ROP)
                </label>
                <FormattedNumberInput
                  required
                  min={1}
                  value={reorderPointInput}
                  onChange={(val) => setReorderPointInput(val)}
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none tabular-nums"
                />
                <p className="text-[10px] text-slate-400 mt-0.5">Sistem otomatis memberi notifikasi untuk memesan kembali ke supplier.</p>
              </div>

              <div className="flex items-center justify-end space-x-2 pt-3 border-t border-slate-100">
                <button
                  type="button"
                  onClick={() => setIsReorderModalOpen(false)}
                  className="px-4 py-2 border border-slate-200 text-slate-600 rounded-xl text-xs font-bold hover:bg-slate-50 cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold shadow-md shadow-teal-900/20 cursor-pointer"
                >
                  Simpan Konfigurasi
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Workspace Penuh: Buka Sesi Stok Opname Baru (Lega untuk ratusan SKU) */}
      {isCreateCountModalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-2 sm:p-5 animate-fade-in">
          <form
            onSubmit={handleCreateStockCount}
            className="bg-white rounded-3xl shadow-2xl w-full max-w-6xl h-[92vh] flex flex-col overflow-hidden border border-slate-200"
          >
            {/* Sticky Header */}
            <div className="px-5 py-4 border-b border-slate-200 bg-teal-50/40 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shrink-0">
              <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-2xl bg-[#0D9488] text-white flex items-center justify-center shrink-0">
                  <ClipboardList className="w-5 h-5" />
                </div>
                <div>
                  <h3 className="text-base sm:text-lg font-black text-slate-900 tracking-tight">
                    Buka Sesi Stok Opname Baru
                  </h3>
                  <p className="text-xs text-slate-500">
                    Pilih gudang, cakupan hitung, dan produk yang akan dibekukan saldonya (*freeze snapshot*).
                  </p>
                </div>
              </div>
              <div className="flex items-center gap-2 self-end sm:self-auto">
                <button
                  type="button"
                  onClick={() => setIsCreateCountModalOpen(false)}
                  className="px-4 py-2 border border-slate-200 bg-white text-slate-600 rounded-xl text-xs font-bold hover:bg-slate-50 cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={isSubmittingCount}
                  className="px-5 py-2 bg-[#0D9488] hover:bg-[#0F766E] disabled:bg-slate-400 text-white rounded-xl text-xs font-bold shadow-md shadow-teal-900/20 cursor-pointer flex items-center gap-1.5"
                >
                  <ClipboardList className="w-4 h-4" />
                  <span>{isSubmittingCount ? 'Membekukan Saldo...' : 'Buka & Freeze Snapshot'}</span>
                </button>
              </div>
            </div>

            {/* Configuration Strip */}
            <div className="p-4 sm:px-5 bg-slate-50 border-b border-slate-200 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 shrink-0">
              <div>
                <label className="block text-[11px] font-bold text-slate-700 mb-1">Pilih Gudang / Lokasi</label>
                <select
                  value={newCountWhId}
                  onChange={(e) => setNewCountWhId(Number(e.target.value))}
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none bg-white"
                >
                  {warehouses.map((wh) => (
                    <option key={wh.id} value={wh.id}>
                      {wh.name} ({wh.warehouse_code})
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <label className="block text-[11px] font-bold text-slate-700 mb-1">Cakupan Hitung</label>
                <select
                  value={newCountType}
                  onChange={(e: any) => setNewCountType(e.target.value)}
                  className="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none bg-white"
                >
                  <option value="full">Menyeluruh (Seluruh SKU Gudang)</option>
                  <option value="partial">Parsial (Pilih Produk Tertentu)</option>
                  <option value="cyclic">Siklus Berkala (Cyclic Count)</option>
                </select>
              </div>

              <div>
                <label className="block text-[11px] font-bold text-slate-700 mb-1">Catatan Sesi</label>
                <input
                  type="text"
                  required
                  value={newCountNotes}
                  onChange={(e) => setNewCountNotes(e.target.value)}
                  placeholder="Contoh: Opname fisik akhir bulan"
                  className="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs focus:ring-2 focus:ring-[#0D9488] focus:outline-none"
                />
              </div>

              <label className="flex items-center justify-between px-3 py-2 rounded-xl bg-amber-50 border border-amber-200 cursor-pointer self-end h-[38px]">
                <span className="text-xs font-bold text-amber-950 truncate">Mode Blind Count</span>
                <input
                  type="checkbox"
                  checked={newCountBlind}
                  onChange={(e) => setNewCountBlind(e.target.checked)}
                  className="w-4 h-4 accent-[#0D9488] rounded cursor-pointer shrink-0 ml-2"
                />
              </label>
            </div>

            {/* Toolbar Pencarian & Pemilihan Produk */}
            {(() => {
              const filteredWarehouseItems = opnameWarehouseBalances.filter((b) => {
                if (!opnamePickerSearch.trim()) return true;
                const q = opnamePickerSearch.toLowerCase();
                return (
                  (b.product_name || '').toLowerCase().includes(q) ||
                  (b.sku || '').toLowerCase().includes(q)
                );
              });

              const isSelective = newCountType === 'partial' || newCountType === 'cyclic';

              return (
                <>
                  <div className="px-5 py-3 bg-white border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 shrink-0">
                    <div className="relative flex-1 max-w-md">
                      <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
                      <input
                        type="text"
                        value={opnamePickerSearch}
                        onChange={(e) => setOpnamePickerSearch(e.target.value)}
                        placeholder="Cari nama produk atau SKU di gudang terpilih..."
                        className="w-full pl-9 pr-8 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#0D9488]"
                      />
                      {opnamePickerSearch && (
                        <button
                          type="button"
                          onClick={() => setOpnamePickerSearch('')}
                          className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                        >
                          <X className="w-3.5 h-3.5" />
                        </button>
                      )}
                    </div>

                    <div className="flex flex-wrap items-center gap-2 text-xs">
                      <span className="px-2.5 py-1 rounded-lg bg-slate-100 text-slate-700 font-bold tabular-nums">
                        {isSelective
                          ? `${selectedOpnameVariantIds.length.toLocaleString('id-ID')} dari ${opnameWarehouseBalances.length.toLocaleString('id-ID')} produk dipilih`
                          : `Total ${opnameWarehouseBalances.length.toLocaleString('id-ID')} produk akan dibekukan`}
                      </span>

                      {isSelective && (
                        <>
                          <button
                            type="button"
                            onClick={() =>
                              setSelectedOpnameVariantIds(
                                Array.from(new Set([...selectedOpnameVariantIds, ...filteredWarehouseItems.map((b) => b.product_variant_id)]))
                              )
                            }
                            className="px-3 py-1.5 rounded-lg bg-teal-50 hover:bg-teal-100 text-[#0F766E] border border-teal-200 font-bold cursor-pointer"
                          >
                            Pilih Semua Tampil ({filteredWarehouseItems.length})
                          </button>
                          <button
                            type="button"
                            onClick={() => setSelectedOpnameVariantIds([])}
                            className="px-3 py-1.5 rounded-lg bg-white hover:bg-slate-100 text-slate-600 border border-slate-200 font-bold cursor-pointer"
                          >
                            Reset Pilihan
                          </button>
                        </>
                      )}
                    </div>
                  </div>

                  {/* Full-Height Spacious Product Table */}
                  <div className="flex-1 overflow-y-auto px-5 py-3">
                    {isLoadingOpnameBalances ? (
                      <div className="py-16 text-center text-xs font-semibold text-slate-400">
                        Memuat daftar barang pada gudang terpilih...
                      </div>
                    ) : filteredWarehouseItems.length === 0 ? (
                      <div className="py-16 text-center text-xs text-slate-400">
                        {opnameWarehouseBalances.length === 0
                          ? 'Belum ada barang dengan saldo stok di gudang ini.'
                          : 'Tidak ada barang yang cocok dengan pencarian Anda.'}
                      </div>
                    ) : (
                      <table className="w-full text-left border-collapse text-xs">
                        <thead className="sticky top-0 bg-slate-100 text-slate-600 uppercase text-[11px] font-extrabold tracking-wider z-10">
                          <tr>
                            {isSelective && <th className="py-2.5 px-3 w-12 text-center">Pilih</th>}
                            <th className="py-2.5 px-3">Nama Produk</th>
                            <th className="py-2.5 px-3">SKU</th>
                            <th className="py-2.5 px-3 text-right">Stok Tersedia</th>
                            <th className="py-2.5 px-3 text-center">Satuan</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                          {filteredWarehouseItems.map((b) => {
                            const checked = selectedOpnameVariantIds.includes(b.product_variant_id);
                            return (
                              <tr
                                key={b.product_variant_id}
                                onClick={() => {
                                  if (!isSelective) return;
                                  setSelectedOpnameVariantIds((prev) =>
                                    checked
                                      ? prev.filter((id) => id !== b.product_variant_id)
                                      : [...prev, b.product_variant_id]
                                  );
                                }}
                                className={`transition-colors ${
                                  isSelective ? 'cursor-pointer' : ''
                                } ${checked && isSelective ? 'bg-teal-50/60' : 'hover:bg-slate-50'}`}
                              >
                                {isSelective && (
                                  <td className="py-2.5 px-3 text-center" onClick={(e) => e.stopPropagation()}>
                                    <input
                                      type="checkbox"
                                      checked={checked}
                                      onChange={() =>
                                        setSelectedOpnameVariantIds((prev) =>
                                          checked
                                            ? prev.filter((id) => id !== b.product_variant_id)
                                            : [...prev, b.product_variant_id]
                                        )
                                      }
                                      className="w-4 h-4 accent-[#0D9488] rounded cursor-pointer"
                                    />
                                  </td>
                                )}
                                <td className="py-2.5 px-3 font-bold text-slate-900">{b.product_name}</td>
                                <td className="py-2.5 px-3 font-mono text-slate-500">{b.sku}</td>
                                <td className="py-2.5 px-3 text-right font-black text-slate-800 tabular-nums">
                                  {Number(b.available_qty).toLocaleString('id-ID')}
                                </td>
                                <td className="py-2.5 px-3 text-center text-slate-500 font-semibold">{b.unit || 'Pcs'}</td>
                              </tr>
                            );
                          })}
                        </tbody>
                      </table>
                    )}
                  </div>
                </>
              );
            })()}
          </form>
        </div>
      )}

      {/* Modal 5: Lembar Hitung Fisik & Rekonsiliasi Variansi (Count Sheet) */}
      {isCountSheetModalOpen && selectedStockCount && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-3 sm:p-6 animate-fade-in">
          <div className="bg-white rounded-3xl shadow-2xl w-full max-w-6xl h-[92vh] flex flex-col overflow-hidden border border-slate-100">
            {/* Modal Header */}
            <div className="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between bg-teal-50/20">
              <div className="flex items-center space-x-3">
                <div className="w-10 h-10 rounded-2xl bg-teal-100 text-[#0D9488] flex items-center justify-center font-bold">
                  <ClipboardList className="w-5 h-5" />
                </div>
                <div>
                  <div className="flex items-center space-x-2">
                    <h3 className="text-base font-black text-slate-900 font-mono">
                      {selectedStockCount.count_number}
                    </h3>
                    {selectedStockCount.status === 'in_progress' && (
                      <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-teal-100 text-teal-800 border border-teal-200">
                        Sedang Dihitung
                      </span>
                    )}
                    {selectedStockCount.status === 'completed' && (
                      <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-amber-100 text-amber-800 border border-amber-200">
                        Siap Rekonsiliasi
                      </span>
                    )}
                    {selectedStockCount.status === 'adjusted' && (
                      <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-emerald-100 text-emerald-800 border border-emerald-200">
                        Selesai & Disesuaikan
                      </span>
                    )}
                  </div>
                  <p className="text-xs text-slate-500 mt-0.5">
                    {selectedStockCount.warehouse?.name} • Snapshot: {selectedStockCount.snapshot_time ? new Date(selectedStockCount.snapshot_time).toLocaleString('id-ID') : '-'}
                  </p>
                </div>
              </div>
              <button
                onClick={() => setIsCountSheetModalOpen(false)}
                className="p-1.5 text-slate-400 hover:text-slate-600 rounded-lg cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {/* KPI Selisih Real-Time */}
            {(() => {
              const items = selectedStockCount.items || [];
              let surplusCount = 0;
              let shortageCount = 0;
              let matchCount = 0;
              let netVarianceCost = 0;

              items.forEach((item) => {
                const counted = countSheetInputs[item.id] ?? item.system_qty;
                const diff = counted - Number(item.system_qty);
                const cost = diff * Number(item.unit_cost || 0);
                netVarianceCost += cost;

                if (diff > 0) surplusCount++;
                else if (diff < 0) shortageCount++;
                else matchCount++;
              });

              return (
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 p-4 bg-slate-50 border-b border-slate-200 text-xs">
                  <div className="bg-white p-3 rounded-xl border border-slate-200">
                    <span className="text-[10px] font-bold text-slate-400 block uppercase">Total Item Terdaftar</span>
                    <span className="text-sm font-black text-slate-800 tabular-nums">{items.length} SKU</span>
                  </div>
                  <div className="bg-white p-3 rounded-xl border border-slate-200">
                    <span className="text-[10px] font-bold text-emerald-600 block uppercase">Surplus (+)</span>
                    <span className="text-sm font-black text-emerald-700 tabular-nums">{surplusCount} SKU</span>
                  </div>
                  <div className="bg-white p-3 rounded-xl border border-slate-200">
                    <span className="text-[10px] font-bold text-rose-600 block uppercase">Shrinkage / Selisih (-)</span>
                    <span className="text-sm font-black text-rose-700 tabular-nums">{shortageCount} SKU</span>
                  </div>
                  <div className="bg-white p-3 rounded-xl border border-slate-200">
                    <span className="text-[10px] font-bold text-slate-400 block uppercase">Estimasi Nilai Selisih</span>
                    <span className={`text-sm font-black tabular-nums ${netVarianceCost < 0 ? 'text-rose-700' : netVarianceCost > 0 ? 'text-emerald-700' : 'text-slate-700'}`}>
                      Rp {netVarianceCost.toLocaleString('id-ID')}
                    </span>
                  </div>
                </div>
              );
            })()}

            {/* Search / Scan SKU Bar inside Count Sheet */}
            <div className="px-4 pt-3 pb-2 border-b border-slate-100 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div className="relative flex-1 max-w-md">
                <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
                <input
                  type="text"
                  value={countSheetSearch}
                  onChange={(e) => setCountSheetSearch(e.target.value)}
                  onKeyDown={(e) => {
                    if (e.key === 'Enter' && countSheetSearch.trim()) {
                      e.preventDefault();
                      const q = countSheetSearch.trim().toLowerCase();
                      const exact = (selectedStockCount.items || []).find(
                        (it) => (it.variant?.sku || '').toLowerCase() === q
                      );
                      if (exact && selectedStockCount.status !== 'adjusted') {
                        setCountSheetInputs((prev) => ({
                          ...prev,
                          [exact.id]: Number(prev[exact.id] ?? exact.system_qty) + 1,
                        }));
                        setCountSheetSearch('');
                      }
                    }
                  }}
                  placeholder="Cari nama produk / scan SKU lalu tekan Enter (+1)..."
                  className="w-full pl-9 pr-8 py-2 text-xs bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#0D9488]"
                />
                {countSheetSearch && (
                  <button
                    type="button"
                    onClick={() => setCountSheetSearch('')}
                    className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                  >
                    <X className="w-3.5 h-3.5" />
                  </button>
                )}
              </div>
              {Boolean((selectedStockCount as any).is_blind_count) && selectedStockCount.status === 'in_progress' && (
                <span className="px-2.5 py-1 rounded-lg bg-amber-50 border border-amber-200 text-amber-900 text-[11px] font-bold">
                  Mode Blind Count Aktif — Stok sistem disembunyikan hingga draf disimpan
                </span>
              )}
            </div>

            {/* Tabel Lembar Hitung */}
            <div className="flex-1 overflow-y-auto p-4">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-slate-100 border-b border-slate-200 text-slate-600 font-extrabold uppercase tracking-wider sticky top-0">
                    <th className="py-2.5 px-3">Produk &amp; SKU</th>
                    <th className="py-2.5 px-3 text-right">Stok Sistem (Snapshot)</th>
                    <th className="py-2.5 px-3 text-right w-36">Hasil Hitung Fisik</th>
                    <th className="py-2.5 px-3 text-right">Selisih (Variance)</th>
                    <th className="py-2.5 px-3 text-right">Biaya Satuan (FIFO)</th>
                    <th className="py-2.5 px-3 text-right">Dampak Biaya (Rp)</th>
                    <th className="py-2.5 px-3">Catatan Pemeriksa</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {(selectedStockCount.items || [])
                    .filter((item) => {
                      if (!countSheetSearch.trim()) return true;
                      const q = countSheetSearch.toLowerCase();
                      const pName = (
                        item.variant?.product?.product_name ||
                        item.variant?.product?.name ||
                        item.variant?.variant_name ||
                        ''
                      ).toLowerCase();
                      const skuStr = (item.variant?.sku || '').toLowerCase();
                      return pName.includes(q) || skuStr.includes(q);
                    })
                    .map((item) => {
                    const isBlindMask =
                      Boolean((selectedStockCount as any).is_blind_count) &&
                      selectedStockCount.status === 'in_progress';
                    const systemQty = Number(item.system_qty);
                    const countedQty = countSheetInputs[item.id] ?? (isBlindMask ? 0 : systemQty);
                    const diff = Number((countedQty - systemQty).toFixed(4));
                    const unitCost = Number(item.unit_cost || 0);
                    const varianceCost = diff * unitCost;
                    const isReadOnly = selectedStockCount.status === 'adjusted';

                    return (
                      <tr key={item.id} className="hover:bg-slate-50 transition-colors">
                        <td className="py-3 px-3">
                          <div className="font-bold text-slate-900">
                            {item.variant?.product?.product_name ||
                              item.variant?.product?.name ||
                              item.variant?.variant_name ||
                              `SKU #${item.product_variant_id}`}
                          </div>
                          <span className="text-[11px] text-slate-400 font-mono">
                            {item.variant?.sku || '-'}
                          </span>
                        </td>
                        <td className="py-3 px-3 text-right font-black text-slate-700 tabular-nums">
                          {isBlindMask ? <span className="text-slate-400">••• (Blind)</span> : systemQty.toLocaleString('id-ID')}
                        </td>
                        <td className="py-3 px-3 text-right">
                          {isReadOnly ? (
                            <span className="font-black text-slate-900 tabular-nums">
                              {countedQty.toLocaleString('id-ID')}
                            </span>
                          ) : (
                            <FormattedNumberInput
                              min={0}
                              value={countedQty}
                              onChange={(val) => {
                                setCountSheetInputs((prev) => ({ ...prev, [item.id]: val }));
                              }}
                              className="w-28 px-2.5 py-1 border border-slate-300 rounded-lg text-right font-black text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none tabular-nums bg-white"
                            />
                          )}
                        </td>
                        <td className="py-3 px-3 text-right tabular-nums">
                          {isBlindMask ? (
                            <span className="text-slate-400 text-[11px]">Menunggu Simpan</span>
                          ) : diff > 0 ? (
                            <span className="px-2 py-0.5 rounded-md text-[11px] font-black bg-emerald-50 text-emerald-700 border border-emerald-200">
                              +{diff.toLocaleString('id-ID')} (Surplus)
                            </span>
                          ) : diff < 0 ? (
                            <span className="px-2 py-0.5 rounded-md text-[11px] font-black bg-rose-50 text-rose-700 border border-rose-200">
                              {diff.toLocaleString('id-ID')} (Shrinkage)
                            </span>
                          ) : (
                            <span className="text-slate-400 font-mono">0 (Klop)</span>
                          )}
                        </td>
                        <td className="py-3 px-3 text-right text-slate-600 font-mono tabular-nums">
                          Rp {unitCost.toLocaleString('id-ID')}
                        </td>
                        <td className="py-3 px-3 text-right font-bold font-mono tabular-nums">
                          {isBlindMask ? (
                            <span className="text-slate-400">•••</span>
                          ) : (
                            <span className={varianceCost < 0 ? 'text-rose-600' : varianceCost > 0 ? 'text-emerald-600' : 'text-slate-400'}>
                              Rp {varianceCost.toLocaleString('id-ID')}
                            </span>
                          )}
                        </td>
                        <td className="py-3 px-3">
                          {isReadOnly ? (
                            <span className="text-slate-500 text-xs">{item.notes || '-'}</span>
                          ) : (
                            <input
                              type="text"
                              value={countSheetNotes[item.id] || ''}
                              onChange={(e) => {
                                const val = e.target.value;
                                setCountSheetNotes((prev) => ({ ...prev, [item.id]: val }));
                              }}
                              placeholder="Keterangan fisik..."
                              className="w-full px-2 py-1 border border-slate-200 rounded-lg text-xs focus:ring-1 focus:ring-[#0D9488] focus:outline-none"
                            />
                          )}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>

            {/* Modal Footer */}
            <div className="p-4 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-slate-50">
              <div className="text-xs text-slate-500">
                {selectedStockCount.status === 'adjusted' ? (
                  <span className="font-bold text-emerald-700 flex items-center space-x-1">
                    <CheckCheck className="w-4 h-4" />
                    <span>Sesi ini telah disesuaikan dan diposting ke kartu stok & jurnal akuntansi SAK EMKM.</span>
                  </span>
                ) : (
                  <span>Periksa hasil hitung fisik sebelum melakukan posting penyesuaian otomatis.</span>
                )}
              </div>

              <div className="flex items-center space-x-2 self-end sm:self-auto">
                <button
                  type="button"
                  onClick={() => setIsCountSheetModalOpen(false)}
                  className="px-4 py-2 border border-slate-200 text-slate-600 rounded-xl text-xs font-bold hover:bg-slate-100 cursor-pointer"
                >
                  Tutup
                </button>

                {selectedStockCount.status !== 'adjusted' && (
                  <>
                    <button
                      type="button"
                      disabled={isSubmittingCount}
                      onClick={handleSaveCountItems}
                      className="px-4 py-2 bg-slate-200 hover:bg-slate-300 text-slate-800 rounded-xl text-xs font-bold transition-all cursor-pointer"
                    >
                      {isSubmittingCount ? 'Menyimpan...' : 'Simpan Draf Hitung'}
                    </button>

                    <button
                      type="button"
                      disabled={isSubmittingCount}
                      onClick={handleAdjustStockCount}
                      className="px-4 py-2 bg-[#0D9488] hover:bg-[#0F766E] disabled:bg-slate-400 text-white rounded-xl text-xs font-bold shadow-md shadow-teal-900/20 transition-all flex items-center space-x-1.5 cursor-pointer"
                    >
                      <CheckCheck className="w-4 h-4" />
                      <span>{isSubmittingCount ? 'Memproses Penyesuaian...' : 'Rekonsiliasi & Sesuaikan Stok'}</span>
                    </button>
                  </>
                )}
              </div>
            </div>
          </div>
        </div>
      )}

      {/* Modal Konfirmasi In-App: Rekonsiliasi & Sesuaikan Stok */}
      {isReconcileConfirmOpen && selectedStockCount && (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in">
          <div className="bg-white rounded-2xl shadow-2xl border border-slate-200 max-w-md w-full p-5 space-y-4">
            <div className="flex items-start gap-3">
              <div className="w-10 h-10 rounded-xl bg-teal-50 border border-teal-200 text-[#0D9488] flex items-center justify-center shrink-0">
                <CheckCheck className="w-5 h-5" />
              </div>
              <div>
                <h3 className="text-sm font-black text-slate-900">
                  Konfirmasi Rekonsiliasi Stok Opname
                </h3>
                <p className="text-xs text-slate-600 mt-1 leading-relaxed">
                  Apakah Anda yakin ingin membukukan rekonsiliasi sesi{' '}
                  <span className="font-mono font-bold text-slate-900">{selectedStockCount.count_number}</span>?
                  Sistem akan otomatis mencatat selisih surplus (stok masuk) atau shrinkage (stok keluar) serta
                  memposting jurnal penyesuaian secara permanen.
                </p>
              </div>
            </div>
            <div className="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
              <button
                type="button"
                onClick={() => setIsReconcileConfirmOpen(false)}
                className="px-4 py-2 rounded-xl border border-slate-200 text-xs font-bold text-slate-600 hover:bg-slate-50 cursor-pointer"
              >
                Batal
              </button>
              <button
                type="button"
                onClick={executeReconcileStockCount}
                className="px-4 py-2 rounded-xl bg-[#0D9488] hover:bg-[#0F766E] text-white text-xs font-bold shadow-sm cursor-pointer flex items-center gap-1.5"
              >
                <CheckCheck className="w-4 h-4" />
                <span>Ya, Rekonsiliasi &amp; Sesuaikan</span>
              </button>
            </div>
          </div>
        </div>
      )}
      {/* Modal Tambah Stok Langsung */}
      <QuickAddStockModal
        isOpen={isQuickStockOpen}
        onClose={() => setIsQuickStockOpen(false)}
        products={catalogVariants}
        initialVariantId={quickStockVariantId}
        warehouseId={selectedWarehouseId !== 'all' ? selectedWarehouseId : adjustWarehouseId > 0 ? adjustWarehouseId : undefined}
        branchId={activeBranchId > 0 ? activeBranchId : undefined}
        onSuccess={async (msg) => {
          showAppNotice(msg);
          await loadData();
        }}
      />
      {/* Modal Pembelian Cepat */}
      <QuickPurchaseModal
        isOpen={isQuickPurchaseOpen}
        onClose={() => setIsQuickPurchaseOpen(false)}
        products={catalogVariants}
        backButtonLabel="Kembali ke Persediaan"
        onSuccess={async (res) => {
          showAppNotice(`Pembelian Cepat ${res.receipt_number} berhasil diproses.`);
          setQuickPurchaseRefreshKey((prev) => prev + 1);
          await loadData();
        }}
      />
    </div>
  );
};
