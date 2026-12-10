import React, { useState, useEffect, useRef } from 'react';
import { catalogService } from '../../services/api/catalogService';
import { apiClient } from '../../services/api/apiClient';
import { getCachedStoreSettings, storeSettingsService, type StoreBranch } from '../../services/api/storeSettingsService';
import { usePosStore } from '../../stores/usePosStore';
import { useExperience } from '../../hooks/useExperience';
import {
  FormattedNumberInput,
  OptionalFormattedNumberInput,
} from '../../components/common/FormattedNumberInput';
import { QuickAddStockModal } from '../inventory/QuickAddStockModal';
import { PriceListManagementPanel } from './PriceListManagementPanel';
import { DataImportExportModal } from '../../components/common/DataImportExportModal';
import type { ImportExportEntity } from '../../services/api/importExportService';
import type { OfflineProduct } from '../../services/storage/offlineDb';
import {
  Package,
  Search,
  Plus,
  Barcode,
  RefreshCw,
  CheckCircle2,
  LayoutGrid,
  List,
  Copy,
  Check,
  X,
  Store,
  Pencil,
  Camera,
  ImagePlus,
  PackagePlus,
  ChevronDown,
  ChevronUp,
  Loader2,
  Trash2,
  Power,
  Tags,
  FileSpreadsheet,
} from 'lucide-react';

export const CatalogManagementScreen: React.FC = () => {
  const { activeBranchId } = usePosStore();
  const { mode: experienceMode, hasFeature } = useExperience();
  const isSimpleMode = experienceMode === 'simple';
  const canBranchPricing = hasFeature('catalog.branch_pricing');

  const [products, setProducts] = useState<OfflineProduct[]>([]);
  const [branches, setBranches] = useState<StoreBranch[]>(() => getCachedStoreSettings()?.branches || []);
  const [tenantCategories, setTenantCategories] = useState<Array<{ id: number; name: string; slug: string }>>([]);
  const [tenantUnits, setTenantUnits] = useState<Array<{ id: number; unit_symbol: string; unit_name: string }>>([]);
  const [selectedBranchId, setSelectedBranchId] = useState<number>(() => (activeBranchId > 0 ? activeBranchId : 0));
  const [search, setSearch] = useState('');
  const [selectedCategory, setSelectedCategory] = useState<string>('Semua');
  const [viewMode, setViewMode] = useState<'grid' | 'list'>('grid');
  const [isLoading, setIsLoading] = useState(false);
  const [isAddModalOpen, setIsAddModalOpen] = useState(false);
  const [catalogTab, setCatalogTab] = useState<'products' | 'price_lists'>('products');
  const [isImportModalOpen, setIsImportModalOpen] = useState(false);
  const [importEntity, setImportEntity] = useState<ImportExportEntity>('products');
  const [notification, setNotification] = useState<string | null>(null);
  const [copiedBarcode, setCopiedBarcode] = useState<string | null>(null);

  // Quick Restock Modal (Tambah Stok Langsung)
  const [isQuickStockOpen, setIsQuickStockOpen] = useState(false);
  const [quickStockVariantId, setQuickStockVariantId] = useState<number | null>(null);

  // Branch Price Override Modal
  const [branchPriceTarget, setBranchPriceTarget] = useState<any | null>(null);
  const [branchPriceInput, setBranchPriceInput] = useState<number>(0);
  const [isSavingBranchPrice, setIsSavingBranchPrice] = useState(false);

  // Edit & Delete Product Modal
  const [editTarget, setEditTarget] = useState<OfflineProduct | null>(null);
  const [editName, setEditName] = useState('');
  const [editPrice, setEditPrice] = useState<number>(0);
  const [editSku, setEditSku] = useState('');
  const [editBarcode, setEditBarcode] = useState('');
  const [editCategoryId, setEditCategoryId] = useState<string>('');
  const [editUnitId, setEditUnitId] = useState<string>('');
  const [isSavingEdit, setIsSavingEdit] = useState(false);
  const [deleteTarget, setDeleteTarget] = useState<OfflineProduct | null>(null);
  const [isDeletingProduct, setIsDeletingProduct] = useState(false);

  // Form New Product
  const nameInputRef = useRef<HTMLInputElement | null>(null);
  const [name, setName] = useState('');
  const [categoryId, setCategoryId] = useState<string>('');
  const [unitId, setUnitId] = useState<string>('');
  const [price, setPrice] = useState<number>(10000);
  const [costPrice, setCostPrice] = useState<number | null>(null);
  const [initialStock, setInitialStock] = useState<number>(0);
  const [minStockQty, setMinStockQty] = useState<number | null>(null);
  const [description, setDescription] = useState('');
  const [barcode, setBarcode] = useState('');
  const [sku, setSku] = useState('');
  const [newImageFile, setNewImageFile] = useState<File | null>(null);
  const [newImagePreview, setNewImagePreview] = useState<string | null>(null);
  const [showMoreOptions, setShowMoreOptions] = useState(false);
  const [isCreatingProduct, setIsCreatingProduct] = useState(false);
  const [createdProductName, setCreatedProductName] = useState<string | null>(null);

  // Quick Upload Foto Produk yang Sudah Ada
  const quickImageInputRef = useRef<HTMLInputElement | null>(null);
  const [uploadingProductId, setUploadingProductId] = useState<number | null>(null);
  const [quickUploadTargetId, setQuickUploadTargetId] = useState<number | null>(null);

  const loadProducts = async (branchIdOverride?: number) => {
    setIsLoading(true);
    try {
      const targetBranch = branchIdOverride ?? selectedBranchId;
      const items = await catalogService.getManagementProducts(targetBranch > 0 ? targetBranch : undefined);
      setProducts(items);
    } finally {
      setIsLoading(false);
    }
  };

  useEffect(() => {
    catalogService
      .getFormOptions()
      .then((opts) => {
        if (opts.categories?.length) {
          setTenantCategories(opts.categories);
          setCategoryId((prev) => prev || String(opts.categories[0].id));
        }
        if (opts.units?.length) {
          setTenantUnits(opts.units);
          setUnitId((prev) => prev || String(opts.units[0].id));
        }
        if (opts.branches?.length) {
          setBranches(opts.branches as any);
          setSelectedBranchId((prev) => {
            if (prev > 0 && opts.branches.some((b) => b.id === prev)) return prev;
            if (activeBranchId > 0 && opts.branches.some((b) => b.id === activeBranchId)) return activeBranchId;
            const main = opts.branches.find((b) => b.is_main_branch) || opts.branches[0];
            return main.id;
          });
        }
      })
      .catch(() => {
        if (branches.length === 0) {
          storeSettingsService
            .getAll()
            .then((b) => {
              if (b?.branches?.length) {
                setBranches(b.branches);
                const main = b.branches.find((br) => br.is_main_branch) || b.branches[0];
                setSelectedBranchId((prev) => (prev > 0 ? prev : main.id));
              }
            })
            .catch(() => {});
        }
      });
  }, []);

  useEffect(() => {
    loadProducts(selectedBranchId > 0 ? selectedBranchId : undefined);
  }, [selectedBranchId]);

  const resetProductForm = () => {
    setName('');
    setPrice(10000);
    setCostPrice(null);
    setInitialStock(0);
    setMinStockQty(null);
    setDescription('');
    setBarcode('');
    setSku('');
    setNewImageFile(null);
    setNewImagePreview(null);
    setShowMoreOptions(false);
    setCreatedProductName(null);
    if (tenantCategories.length > 0) setCategoryId(String(tenantCategories[0].id));
    if (tenantUnits.length > 0) setUnitId(String(tenantUnits[0].id));
  };

  const openAddProductModal = () => {
    resetProductForm();
    setIsAddModalOpen(true);
  };

  const handleSaveBranchPrice = async (overrideNull = false) => {
    if (!branchPriceTarget) return;
    setIsSavingBranchPrice(true);
    try {
      await catalogService.saveBranchPrice({
        branch_id: selectedBranchId,
        product_variant_id: branchPriceTarget.product_variant_id,
        branch_price: overrideNull ? null : branchPriceInput,
      });
      setNotification(
        overrideNull
          ? `Harga "${branchPriceTarget.product_name}" dikembalikan ke harga master pusat.`
          : `Harga khusus cabang untuk "${branchPriceTarget.product_name}" berhasil disimpan.`
      );
      setBranchPriceTarget(null);
      await loadProducts(selectedBranchId > 0 ? selectedBranchId : undefined);
      setTimeout(() => setNotification(null), 4000);
    } catch (err: any) {
      alert(err.message || 'Gagal menyimpan harga khusus cabang');
    } finally {
      setIsSavingBranchPrice(false);
    }
  };

  const openEditProductModal = (item: OfflineProduct) => {
    setEditTarget(item);
    setEditName(item.product_name || '');
    setEditPrice(Number(item.price || 0));
    setEditSku(item.sku || '');
    setEditBarcode(item.barcode || '');
    const matchedCat = tenantCategories.find((c) => c.name === item.category);
    setEditCategoryId(matchedCat ? String(matchedCat.id) : '');
    const matchedUnit = tenantUnits.find((u) => u.unit_symbol === item.unit_symbol);
    setEditUnitId(matchedUnit ? String(matchedUnit.id) : '');
  };

  const handleUpdateProduct = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editTarget || !editName.trim() || editPrice < 0) return;
    setIsSavingEdit(true);
    try {
      await apiClient.put(`/catalog/products/${editTarget.product_id}`, {
        product_name: editName.trim(),
        selling_price: editPrice,
        sku: editSku.trim() || null,
        barcode: editBarcode.trim() || null,
        ...(editCategoryId ? { product_category_id: Number(editCategoryId) } : {}),
        ...(editUnitId ? { base_unit_id: Number(editUnitId) } : {}),
      });
      setNotification(`Produk "${editName.trim()}" berhasil diperbarui.`);
      setEditTarget(null);
      await loadProducts(selectedBranchId > 0 ? selectedBranchId : undefined);
      setTimeout(() => setNotification(null), 4000);
    } catch (err: any) {
      setNotification(err?.response?.data?.message || err.message || 'Gagal memperbarui produk.');
      setTimeout(() => setNotification(null), 5000);
    } finally {
      setIsSavingEdit(false);
    }
  };

  const handleToggleProductStatus = async (item: OfflineProduct) => {
    try {
      const res = await apiClient.patch(`/catalog/products/${item.product_id}/status`);
      const nextActive = res.data?.data?.is_active;
      setNotification(
        nextActive === false
          ? `Produk "${item.product_name}" dinonaktifkan.`
          : `Produk "${item.product_name}" diaktifkan kembali.`
      );
      await loadProducts(selectedBranchId > 0 ? selectedBranchId : undefined);
      setTimeout(() => setNotification(null), 4000);
    } catch (err: any) {
      setNotification(err?.response?.data?.message || err.message || 'Gagal mengubah status produk.');
      setTimeout(() => setNotification(null), 5000);
    }
  };

  const handleDeleteProduct = async () => {
    if (!deleteTarget) return;
    setIsDeletingProduct(true);
    try {
      await apiClient.delete(`/catalog/products/${deleteTarget.product_id}`);
      setNotification(`Produk "${deleteTarget.product_name}" berhasil dihapus.`);
      setDeleteTarget(null);
      await loadProducts(selectedBranchId > 0 ? selectedBranchId : undefined);
      setTimeout(() => setNotification(null), 4000);
    } catch (err: any) {
      setNotification(
        err?.response?.data?.message ||
          err.message ||
          'Produk tidak dapat dihapus karena sudah dipakai di transaksi historis. Gunakan nonaktifkan.'
      );
      setDeleteTarget(null);
      setTimeout(() => setNotification(null), 6000);
    } finally {
      setIsDeletingProduct(false);
    }
  };

  const handleCreateProduct = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!name.trim() || isCreatingProduct) return;

    setIsCreatingProduct(true);
    try {
      const formData = new FormData();
      formData.append('product_name', name.trim());
      formData.append('product_type', 'goods');
      formData.append('selling_price', String(Number(price)));
      if (categoryId) formData.append('product_category_id', categoryId);
      if (unitId) formData.append('base_unit_id', unitId);
      if (costPrice !== null && costPrice > 0) formData.append('cost_price', String(costPrice));
      if (initialStock > 0) formData.append('initial_stock', String(initialStock));
      if (minStockQty !== null && minStockQty >= 0) formData.append('min_stock_qty', String(minStockQty));
      if (description.trim()) formData.append('description', description.trim());
      if (sku.trim()) formData.append('sku', sku.trim());
      if (barcode.trim()) formData.append('barcode', barcode.trim());
      if (selectedBranchId > 0) formData.append('branch_id', String(selectedBranchId));
      if (newImageFile) formData.append('image', newImageFile);

      await apiClient.post('/catalog/products', formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });

      const savedName = name.trim();
      setNotification(`Barang "${savedName}" berhasil ditambahkan.`);
      await loadProducts(selectedBranchId > 0 ? selectedBranchId : undefined);
      setTimeout(() => setNotification(null), 4000);

      if (isSimpleMode) {
        setCreatedProductName(savedName);
      } else {
        setIsAddModalOpen(false);
        resetProductForm();
      }
    } catch (err: any) {
      alert(
        err?.response?.data?.detail ||
          err?.response?.data?.message ||
          err.message ||
          'Gagal menambahkan barang'
      );
    } finally {
      setIsCreatingProduct(false);
    }
  };

  const triggerQuickImageUpload = (productId?: number) => {
    if (!productId) return;
    setQuickUploadTargetId(productId);
    if (quickImageInputRef.current) {
      quickImageInputRef.current.value = '';
      quickImageInputRef.current.click();
    }
  };

  const handleQuickImageFileChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    const targetId = quickUploadTargetId;
    if (!file || !targetId) return;

    setUploadingProductId(targetId);
    try {
      const formData = new FormData();
      formData.append('image', file);
      await apiClient.post(`/catalog/products/${targetId}/image`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });
      setNotification('Gambar produk berhasil diunggah.');
      await loadProducts();
      setTimeout(() => setNotification(null), 3500);
    } catch (err: any) {
      alert(err?.response?.data?.detail || err?.response?.data?.message || err.message || 'Gagal mengunggah gambar produk');
    } finally {
      setUploadingProductId(null);
      setQuickUploadTargetId(null);
    }
  };

  const handleCopyBarcode = (bc: string) => {
    navigator.clipboard.writeText(bc);
    setCopiedBarcode(bc);
    setTimeout(() => setCopiedBarcode(null), 2000);
  };

  const categories = ['Semua', ...Array.from(new Set(products.map((p) => p.category || 'Umum')))];

  const filtered = products.filter((p) => {
    const q = search.toLowerCase();
    const matchesCategory = selectedCategory === 'Semua' || p.category === selectedCategory;
    const matchesSearch =
      p.product_name.toLowerCase().includes(q) ||
      p.sku.toLowerCase().includes(q) ||
      p.barcode.includes(q) ||
      p.category.toLowerCase().includes(q);

    return matchesCategory && matchesSearch;
  });

  return (
    <div className="flex-1 flex flex-col h-full bg-slate-50 p-4 sm:p-6 lg:p-8 overflow-y-auto">
      <div className="max-w-7xl mx-auto w-full space-y-6">
        {/* Header */}
        <div className="flex flex-col sm:flex-row sm:items-center justify-between pb-4 border-b border-slate-200 gap-4">
          <div>
            <h1 className="text-xl sm:text-2xl font-black text-slate-900 tracking-tight flex items-center space-x-2">
              <Package className="w-6 h-6 text-[#0D9488]" />
              <span>{isSimpleMode ? 'Barang' : 'Master Data Produk (Katalog)'}</span>
            </h1>
            <p className="text-xs sm:text-sm text-slate-500 mt-1">
              {isSimpleMode
                ? 'Kelola daftar barang dagangan, harga jual, dan tambah stok toko Anda dengan cepat.'
                : 'Daftar seluruh SKU produk toko, penetapan harga jual retail, stok fisik, dan kode barcode.'}
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-2 self-start sm:self-auto">
            {/* View Mode Switcher: Grid vs List */}
            <div className="flex bg-slate-200/80 p-0.5 rounded-xl">
              <button
                onClick={() => setViewMode('grid')}
                className={`p-2 rounded-lg text-xs font-bold flex items-center space-x-1 transition-all ${
                  viewMode === 'grid'
                    ? 'bg-white text-teal-900 shadow-xs'
                    : 'text-slate-600 hover:text-slate-900'
                }`}
                title="Tampilan Grid Kartu (2 Kolom Mobile)"
              >
                <LayoutGrid className="w-4 h-4" />
                <span className="hidden sm:inline">Grid</span>
              </button>
              <button
                onClick={() => setViewMode('list')}
                className={`p-2 rounded-lg text-xs font-bold flex items-center space-x-1 transition-all ${
                  viewMode === 'list'
                    ? 'bg-white text-teal-900 shadow-xs'
                    : 'text-slate-600 hover:text-slate-900'
                }`}
                title="Tampilan Tabel / List"
              >
                <List className="w-4 h-4" />
                <span className="hidden sm:inline">Tabel</span>
              </button>
            </div>

            <button
              onClick={() => loadProducts(selectedBranchId > 0 ? selectedBranchId : undefined)}
              className="p-2.5 bg-white border border-slate-200 hover:border-teal-400 rounded-xl text-slate-600 transition-colors shadow-xs"
              title="Perbarui Data"
            >
              <RefreshCw className={`w-4 h-4 ${isLoading ? 'animate-spin text-[#0D9488]' : ''}`} />
            </button>

            <button
              type="button"
              onClick={() => {
                setImportEntity('products');
                setIsImportModalOpen(true);
              }}
              className="px-3.5 py-2.5 bg-white border border-slate-200 hover:border-teal-600 text-slate-700 hover:text-teal-700 rounded-xl text-xs font-bold shadow-xs flex items-center space-x-1.5 transition-all cursor-pointer"
            >
              <FileSpreadsheet className="w-4 h-4 text-teal-600" />
              <span>Import / Export</span>
            </button>

            <button
              type="button"
              onClick={() => {
                setQuickStockVariantId(products[0]?.product_variant_id ?? null);
                setIsQuickStockOpen(true);
              }}
              className="px-3.5 py-2.5 bg-white border border-teal-600/30 hover:border-[#0D9488] text-[#0D9488] hover:bg-teal-50 rounded-xl text-xs font-bold shadow-xs flex items-center space-x-1.5 transition-all cursor-pointer"
            >
              <PackagePlus className="w-4 h-4" />
              <span>Tambah Stok</span>
            </button>

            <button
              type="button"
              onClick={openAddProductModal}
              className="px-4 py-2.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl text-xs font-bold shadow-md shadow-teal-900/20 flex items-center space-x-2 transition-all cursor-pointer"
            >
              <Plus className="w-4 h-4" />
              <span>{isSimpleMode ? 'Tambah Barang' : 'Tambah Produk Baru'}</span>
            </button>
          </div>
        </div>

        {notification && (
          <div className="p-3 bg-teal-50 border border-teal-200 rounded-xl text-xs font-semibold text-teal-800 flex items-center space-x-2 animate-fade-in">
            <CheckCircle2 className="w-4 h-4 text-teal-600" />
            <span>{notification}</span>
          </div>
        )}

        {/* Sub-tab Switcher: Produk | Customer Price List */}
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="inline-flex bg-white p-1 rounded-2xl border border-slate-200 shadow-2xs">
            <button
              type="button"
              onClick={() => setCatalogTab('products')}
              className={`px-4 py-2 rounded-xl text-xs font-bold flex items-center space-x-2 transition-all cursor-pointer ${
                catalogTab === 'products'
                  ? 'bg-[#0D9488] text-white shadow-xs'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              <Package className="w-4 h-4" />
              <span>Master Produk</span>
            </button>
            <button
              type="button"
              onClick={() => setCatalogTab('price_lists')}
              className={`px-4 py-2 rounded-xl text-xs font-bold flex items-center space-x-2 transition-all cursor-pointer ${
                catalogTab === 'price_lists'
                  ? 'bg-[#0D9488] text-white shadow-xs'
                  : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              <Tags className="w-4 h-4" />
              <span>Customer Price List</span>
            </button>
          </div>
          {catalogTab === 'products' && (
            <div className="flex items-center gap-2 text-xs">
              <span className="text-slate-500 font-medium">Import/Export:</span>
              <select
                value={importEntity}
                onChange={(e) => setImportEntity(e.target.value as ImportExportEntity)}
                className="px-2.5 py-1.5 bg-white border border-slate-200 rounded-lg text-xs font-semibold text-slate-700"
              >
                <option value="products">Produk</option>
                <option value="categories">Kategori</option>
                <option value="variants">Varian Produk</option>
                <option value="opening_stock">Persediaan Awal</option>
              </select>
              <button
                type="button"
                onClick={() => setIsImportModalOpen(true)}
                className="px-3 py-1.5 rounded-lg bg-teal-50 text-teal-700 hover:bg-teal-100 font-semibold"
              >
                Buka CSV
              </button>
            </div>
          )}
        </div>

        {catalogTab === 'price_lists' ? (
          <PriceListManagementPanel />
        ) : (
        <>
        {/* Filter & Search Bar */}
        <div className="bg-white p-4 rounded-2xl border border-slate-200 shadow-xs space-y-3">
          <div className="flex flex-col sm:flex-row gap-3">
            <div className="relative flex-1">
              <Search className="w-4 h-4 text-slate-400 absolute left-3.5 top-3 pointer-events-none" />
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Cari berdasarkan nama produk, SKU, barcode, atau kategori..."
                className="w-full pl-10 pr-8 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs sm:text-sm focus:outline-none focus:ring-2 focus:ring-[#0D9488] focus:bg-white"
              />
              {search && (
                <button
                  type="button"
                  onClick={() => setSearch('')}
                  aria-label="Hapus pencarian"
                  className="absolute right-2.5 top-2.5 p-0.5 rounded-full text-slate-400 hover:text-slate-700 hover:bg-slate-200 cursor-pointer"
                >
                  <X className="w-3.5 h-3.5" />
                </button>
              )}
            </div>

            {(!isSimpleMode || branches.length > 1) && branches.length > 0 && (
              <div className="flex items-center space-x-2 shrink-0">
                <Store className="w-4 h-4 text-[#0D9488]" />
                <select
                  value={selectedBranchId}
                  onChange={(e) => setSelectedBranchId(Number(e.target.value))}
                  className="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-800 focus:outline-none focus:ring-2 focus:ring-[#0D9488]"
                  title="Lihat & Atur Harga per Cabang"
                >
                  {branches.map((b) => (
                    <option key={b.id} value={b.id}>
                      Harga: {b.name} {b.is_main_branch ? '(Utama)' : ''}
                    </option>
                  ))}
                </select>
              </div>
            )}
          </div>

          {/* Category Filter Pills (Dokumen Induk 13) */}
          <div className="flex space-x-2 overflow-x-auto pb-1 scrollbar-none">
            {categories.map((cat) => (
              <button
                key={cat}
                onClick={() => setSelectedCategory(cat)}
                className={`px-3 py-1.5 rounded-xl text-xs font-bold whitespace-nowrap transition-all ${
                  selectedCategory === cat
                    ? 'bg-[#0D9488] text-white shadow-xs'
                    : 'bg-slate-100 text-slate-600 hover:bg-slate-200'
                }`}
              >
                {cat}
              </button>
            ))}
          </div>
        </div>

        {/* 1. GRID VIEW: Default 2 Kolom Mobile, 3 Kolom Tablet, 4 Kolom Desktop (Dokumen Induk Bagian 13) */}
        {viewMode === 'grid' && (
          <div className="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-4 gap-3 sm:gap-4">
            {filtered.map((item) => (
              <div
                key={item.product_variant_id}
                className="bg-white border border-slate-200 rounded-2xl p-4 flex flex-col justify-between hover:border-[#0D9488] hover:shadow-md transition-all group"
              >
                <div>
                  <div className="flex justify-between items-start mb-2">
                    <span className="text-[10px] font-black uppercase tracking-wider px-2 py-0.5 rounded-md bg-teal-50 text-teal-800 border border-teal-200">
                      {item.category}
                    </span>
                    <span
                      className={`text-[10px] font-black px-2 py-0.5 rounded-md ${
                        Number(item.stock_available) <= 10
                          ? 'bg-rose-50 text-rose-700 border border-rose-200'
                          : 'bg-emerald-50 text-emerald-800'
                      }`}
                    >
                      Stok: {item.stock_available}
                    </span>
                  </div>

                  {/* Product Thumbnail / Icon + Quick Upload */}
                  <div className="relative w-full h-28 bg-gradient-to-br from-slate-100 to-slate-200/60 rounded-xl mb-3 flex items-center justify-center text-slate-400 group-hover:from-teal-50 group-hover:to-teal-100/50 transition-colors overflow-hidden">
                    {item.image_url ? (
                      <img
                        src={item.image_url}
                        alt={item.product_name}
                        className="w-full h-full object-cover"
                      />
                    ) : (
                      <Package className="w-8 h-8 text-slate-400 group-hover:text-[#0D9488] transition-colors" />
                    )}
                    <button
                      type="button"
                      onClick={() => triggerQuickImageUpload(item.product_id)}
                      disabled={uploadingProductId === item.product_id}
                      className="absolute bottom-1.5 right-1.5 px-2 py-1 rounded-lg bg-white/90 hover:bg-white text-slate-700 hover:text-[#0D9488] border border-slate-200/90 shadow-xs text-[10px] font-bold flex items-center gap-1 transition-all cursor-pointer"
                      title="Unggah / Ganti Foto Produk"
                    >
                      <Camera className="w-3 h-3" />
                      <span>{uploadingProductId === item.product_id ? '...' : item.image_url ? 'Ganti' : 'Foto'}</span>
                    </button>
                  </div>

                  <h3 className="text-xs sm:text-sm font-black text-slate-900 line-clamp-2 group-hover:text-[#0D9488] transition-colors">
                    {item.product_name}
                  </h3>
                  {((item as any).is_active === false || (item as any).is_active === 0) && (
                    <span className="inline-block mt-1 px-1.5 py-0.5 rounded bg-slate-200 text-slate-600 text-[10px] font-bold">
                      Nonaktif
                    </span>
                  )}
                  {item.variant_name && (
                    <p className="text-[11px] text-slate-500 mt-0.5">{item.variant_name}</p>
                  )}

                  {/* SKU & Barcode */}
                  <div className="mt-2 space-y-0.5 text-[10px] font-mono text-slate-500">
                    <div className="text-slate-400">SKU: {item.sku}</div>
                    <div className="flex items-center justify-between text-slate-500">
                      <span className="flex items-center space-x-1">
                        <Barcode className="w-3 h-3" />
                        <span>{item.barcode}</span>
                      </span>
                      <button
                        onClick={() => handleCopyBarcode(item.barcode)}
                        className="text-slate-400 hover:text-teal-600 p-0.5"
                        title="Salin Barcode"
                      >
                        {copiedBarcode === item.barcode ? (
                          <Check className="w-3 h-3 text-teal-600" />
                        ) : (
                          <Copy className="w-3 h-3" />
                        )}
                      </button>
                    </div>
                  </div>
                </div>

                <div className="mt-3 pt-2.5 border-t border-slate-100 flex items-center justify-between gap-2">
                  <div>
                    <div className="flex items-center space-x-1.5">
                      <span className="text-[10px] text-slate-400 font-bold block">Harga Jual</span>
                      {Number((item as any).has_branch_price) === 1 && (
                        <span className="px-1.5 py-0.2 rounded bg-amber-50 text-amber-800 border border-amber-200 text-[9px] font-bold">
                          Khusus Cabang
                        </span>
                      )}
                    </div>
                    <span className="text-sm font-black text-[#0D9488] tabular-nums">
                      Rp {Number(item.price).toLocaleString('id-ID')}
                    </span>
                  </div>
                  <div className="flex items-center space-x-1.5">
                    <span className="text-[11px] font-bold text-slate-400">
                      /{item.unit_symbol || 'PCS'}
                    </span>
                    <button
                      type="button"
                      onClick={() => {
                        setQuickStockVariantId(item.product_variant_id);
                        setIsQuickStockOpen(true);
                      }}
                      className="px-2 py-1 rounded-lg bg-teal-50 hover:bg-[#0D9488] text-[#0F766E] hover:text-white border border-teal-200 text-[10px] font-extrabold flex items-center gap-1 transition-colors cursor-pointer"
                      title="Tambah Stok Langsung"
                    >
                      <Plus className="w-3 h-3" />
                      <span>Stok</span>
                    </button>
                    {!isSimpleMode && canBranchPricing && (
                      <button
                        type="button"
                        onClick={() => {
                          setBranchPriceTarget(item);
                          setBranchPriceInput(Number(item.price || 0));
                        }}
                        className="p-1.5 rounded-lg bg-slate-100 hover:bg-teal-50 text-slate-600 hover:text-[#0D9488] cursor-pointer"
                        title="Atur Harga Cabang Ini"
                      >
                        <Store className="w-3.5 h-3.5" />
                      </button>
                    )}
                    <button
                      type="button"
                      onClick={() => openEditProductModal(item)}
                      className="p-1.5 rounded-lg bg-slate-100 hover:bg-teal-50 text-slate-600 hover:text-[#0D9488] cursor-pointer"
                      title="Edit Produk"
                    >
                      <Pencil className="w-3.5 h-3.5" />
                    </button>
                    <button
                      type="button"
                      onClick={() => handleToggleProductStatus(item)}
                      className="p-1.5 rounded-lg bg-slate-100 hover:bg-amber-50 text-slate-600 hover:text-amber-700 cursor-pointer"
                      title="Aktifkan / Nonaktifkan Produk"
                    >
                      <Power className="w-3.5 h-3.5" />
                    </button>
                    <button
                      type="button"
                      onClick={() => setDeleteTarget(item)}
                      className="p-1.5 rounded-lg bg-slate-100 hover:bg-rose-50 text-slate-600 hover:text-rose-600 cursor-pointer"
                      title="Hapus Produk"
                    >
                      <Trash2 className="w-3.5 h-3.5" />
                    </button>
                  </div>
                </div>
              </div>
            ))}
          </div>
        )}

        {/* 2. LIST / TABLE VIEW: Mobile Card List + Desktop/Tablet Detail Table */}
        {viewMode === 'list' && (
          <div className="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
            {/* Mobile Card List (< 768px) */}
            <div className="md:hidden divide-y divide-slate-100">
              {filtered.map((item) => (
                <div key={`m-${item.product_variant_id}`} className="p-3.5 space-y-2.5">
                  <div className="flex items-start justify-between gap-3">
                    <div className="flex items-center gap-3 min-w-0 flex-1">
                      <button
                        type="button"
                        onClick={() => triggerQuickImageUpload(item.product_id)}
                        className="w-12 h-12 rounded-xl bg-slate-100 border border-slate-200 flex items-center justify-center overflow-hidden shrink-0"
                        title="Unggah / Ganti Foto Produk"
                      >
                        {item.image_url ? (
                          <img src={item.image_url} alt={item.product_name} className="w-full h-full object-cover" />
                        ) : (
                          <Camera className="w-4 h-4 text-slate-400" />
                        )}
                      </button>
                      <div className="min-w-0 flex-1">
                        <div className="flex items-center gap-1.5 flex-wrap">
                          <h4 className="text-xs font-extrabold text-slate-900 truncate">{item.product_name}</h4>
                          {((item as any).is_active === false || (item as any).is_active === 0) && (
                            <span className="px-1.5 py-0.5 rounded bg-slate-200 text-slate-600 text-[10px] font-bold">
                              Nonaktif
                            </span>
                          )}
                        </div>
                        <p className="text-[11px] text-slate-500 truncate mt-0.5">
                          {item.category} {item.variant_name ? `• ${item.variant_name}` : ''}
                        </p>
                        <p className="text-[10px] font-mono text-slate-400 truncate mt-0.5">{item.sku}</p>
                      </div>
                    </div>

                    <div className="text-right shrink-0">
                      <p className="text-xs font-black text-[#0D9488] tabular-nums">
                        Rp {Number(item.price).toLocaleString('id-ID')}
                      </p>
                      <p className="text-[10px] font-semibold text-slate-400">
                        / {item.unit_symbol || 'PCS'}
                      </p>
                    </div>
                  </div>

                  <div className="flex items-center justify-between gap-2 pt-1">
                    <div className="flex items-center gap-2">
                      <span
                        className={`px-2.5 py-1 rounded-full font-bold text-[10px] tabular-nums ${
                          Number(item.stock_available) <= 10
                            ? 'bg-rose-50 text-rose-700 border border-rose-200'
                            : 'bg-emerald-50 text-emerald-800'
                        }`}
                      >
                        Stok: {item.stock_available}
                      </span>
                      <button
                        type="button"
                        onClick={() => {
                          setQuickStockVariantId(item.product_variant_id);
                          setIsQuickStockOpen(true);
                        }}
                        className="min-h-[36px] px-2.5 py-1 rounded-xl bg-teal-50 text-[#0F766E] border border-teal-200 text-[11px] font-extrabold active:scale-95 transition-transform"
                      >
                        + Stok
                      </button>
                    </div>

                    <div className="flex items-center gap-1.5">
                      <button
                        type="button"
                        onClick={() => openEditProductModal(item)}
                        className="w-10 h-10 rounded-xl bg-slate-100 text-slate-600 flex items-center justify-center active:scale-95 transition-transform"
                        title="Edit Produk"
                      >
                        <Pencil className="w-4 h-4" />
                      </button>
                      <button
                        type="button"
                        onClick={() => handleToggleProductStatus(item)}
                        className="w-10 h-10 rounded-xl bg-slate-100 text-slate-600 flex items-center justify-center active:scale-95 transition-transform"
                        title="Aktifkan / Nonaktifkan Produk"
                      >
                        <Power className="w-4 h-4" />
                      </button>
                      <button
                        type="button"
                        onClick={() => setDeleteTarget(item)}
                        className="w-10 h-10 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center active:scale-95 transition-transform"
                        title="Hapus Produk"
                      >
                        <Trash2 className="w-4 h-4" />
                      </button>
                    </div>
                  </div>
                </div>
              ))}
            </div>

            <div className="hidden md:block overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead>
                  <tr className="bg-slate-50 border-b border-slate-200 text-slate-600 font-extrabold uppercase tracking-wider">
                    <th className="py-3.5 px-4">Nama Produk & Varian</th>
                    <th className="py-3.5 px-4">Kategori</th>
                    <th className="py-3.5 px-4">SKU & Barcode</th>
                    <th className="py-3.5 px-4 text-right">Harga Retail</th>
                    <th className="py-3.5 px-4 text-center">Stok Fisik</th>
                    <th className="py-3.5 px-4 text-center">Satuan</th>
                    <th className="py-3.5 px-4 text-center">Aksi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {filtered.map((item) => (
                    <tr key={item.product_variant_id} className="hover:bg-slate-50/70 transition-colors">
                      <td className="py-3.5 px-4 font-bold text-slate-900">
                        <div className="flex items-center gap-3">
                          <button
                            type="button"
                            onClick={() => triggerQuickImageUpload(item.product_id)}
                            className="w-10 h-10 rounded-xl bg-slate-100 border border-slate-200 flex items-center justify-center overflow-hidden shrink-0 hover:border-[#0D9488] cursor-pointer relative group/thumb"
                            title="Unggah / Ganti Foto Produk"
                          >
                            {item.image_url ? (
                              <img src={item.image_url} alt={item.product_name} className="w-full h-full object-cover" />
                            ) : (
                              <Camera className="w-4 h-4 text-slate-400 group-hover/thumb:text-[#0D9488]" />
                            )}
                          </button>
                          <div>
                            <div className="flex items-center gap-2">
                              <span>{item.product_name}</span>
                              {((item as any).is_active === false || (item as any).is_active === 0) && (
                                <span className="px-1.5 py-0.5 rounded bg-slate-200 text-slate-600 text-[10px] font-bold">
                                  Nonaktif
                                </span>
                              )}
                            </div>
                            {item.variant_name && (
                              <span className="text-[11px] text-slate-400 font-normal">
                                {item.variant_name}
                              </span>
                            )}
                          </div>
                        </div>
                      </td>
                      <td className="py-3.5 px-4">
                        <span className="px-2 py-0.5 rounded-md text-[10px] font-bold bg-slate-100 text-slate-700">
                          {item.category}
                        </span>
                      </td>
                      <td className="py-3.5 px-4 font-mono text-[11px] text-slate-500">
                        <div>{item.sku}</div>
                        <div className="text-slate-400 flex items-center space-x-1 mt-0.5">
                          <Barcode className="w-3 h-3" />
                          <span>{item.barcode}</span>
                        </div>
                      </td>
                      <td className="py-3.5 px-4 text-right font-black text-[#0D9488] tabular-nums">
                        <div className="inline-flex items-center space-x-2">
                          {Number((item as any).has_branch_price) === 1 && (
                            <span className="px-1.5 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200 text-[10px] font-bold">
                              Khusus
                            </span>
                          )}
                          <span>Rp {Number(item.price).toLocaleString('id-ID')}</span>
                          {canBranchPricing && (
                            <button
                              type="button"
                              onClick={() => {
                                setBranchPriceTarget(item);
                                setBranchPriceInput(Number(item.price || 0));
                              }}
                              className="p-1 rounded-lg bg-slate-100 hover:bg-teal-50 text-slate-500 hover:text-[#0D9488] cursor-pointer"
                              title="Atur Harga Cabang Ini"
                            >
                              <Pencil className="w-3 h-3" />
                            </button>
                          )}
                        </div>
                      </td>
                      <td className="py-3.5 px-4 text-center">
                        <div className="inline-flex items-center gap-2">
                          <span
                            className={`px-2.5 py-0.5 rounded-full font-bold text-[10px] ${
                              Number(item.stock_available) <= 10
                                ? 'bg-rose-50 text-rose-700 border border-rose-200'
                                : 'bg-emerald-50 text-emerald-800'
                            }`}
                          >
                            {item.stock_available}
                          </span>
                          <button
                            type="button"
                            onClick={() => {
                              setQuickStockVariantId(item.product_variant_id);
                              setIsQuickStockOpen(true);
                            }}
                            className="px-2 py-0.5 rounded-lg bg-teal-50 hover:bg-[#0D9488] text-[#0F766E] hover:text-white border border-teal-200 text-[10px] font-extrabold cursor-pointer"
                            title="Tambah Stok Langsung"
                          >
                            + Stok
                          </button>
                        </div>
                      </td>
                      <td className="py-3.5 px-4 text-center font-bold text-slate-500">
                        {item.unit_symbol || 'PCS'}
                      </td>
                      <td className="py-3.5 px-4 text-center">
                        <div className="inline-flex items-center gap-1.5">
                          <button
                            type="button"
                            onClick={() => openEditProductModal(item)}
                            className="p-1.5 rounded-lg bg-slate-100 hover:bg-teal-50 text-slate-600 hover:text-[#0D9488] cursor-pointer"
                            title="Edit Produk"
                          >
                            <Pencil className="w-3.5 h-3.5" />
                          </button>
                          <button
                            type="button"
                            onClick={() => handleToggleProductStatus(item)}
                            className="p-1.5 rounded-lg bg-slate-100 hover:bg-amber-50 text-slate-600 hover:text-amber-700 cursor-pointer"
                            title="Aktifkan / Nonaktifkan Produk"
                          >
                            <Power className="w-3.5 h-3.5" />
                          </button>
                          <button
                            type="button"
                            onClick={() => setDeleteTarget(item)}
                            className="p-1.5 rounded-lg bg-slate-100 hover:bg-rose-50 text-slate-600 hover:text-rose-600 cursor-pointer"
                            title="Hapus Produk"
                          >
                            <Trash2 className="w-3.5 h-3.5" />
                          </button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        )}

        {filtered.length === 0 && (
          <div className="p-12 text-center text-slate-400 bg-white rounded-2xl border border-slate-200">
            <Package className="w-12 h-12 mx-auto stroke-1 text-slate-300 mb-2" />
            <p className="text-sm font-bold text-slate-600">Tidak ada produk yang cocok dengan pencarian.</p>
            <p className="text-xs text-slate-400 mt-0.5">Silakan ganti kata kunci atau pilih kategori lain.</p>
          </div>
        )}
        </>
        )}
      </div>

      <DataImportExportModal
        isOpen={isImportModalOpen}
        onClose={() => setIsImportModalOpen(false)}
        entity={importEntity}
        title="Import / Export Katalog & Stok"
        onImportCompleted={() => loadProducts(selectedBranchId)}
      />

      {/* Modal Add Product (Simple Mode: Tambah Barang Cepat + Pengaturan Lainnya; Business/Pro: Master Produk) */}
      {isAddModalOpen && (
        <div className="fixed inset-0 z-50 flex items-start sm:items-center justify-center bg-slate-900/60 backdrop-blur-xs p-3 sm:p-4 overflow-y-auto animate-fade-in">
          <div className="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden p-5 sm:p-6 border border-slate-100 my-2 sm:my-6">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
              <h3 className="text-base font-black text-slate-900 flex items-center space-x-2">
                <Plus className="w-5 h-5 text-[#0D9488]" />
                <span>{isSimpleMode ? 'Tambah Barang' : 'Tambah Master Produk Baru'}</span>
              </h3>
              <button
                type="button"
                onClick={() => {
                  setIsAddModalOpen(false);
                  resetProductForm();
                }}
                className="p-1 text-slate-400 hover:text-slate-600 rounded-lg cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {createdProductName ? (
              <div className="py-4 text-center space-y-4 text-xs">
                <div className="w-14 h-14 rounded-2xl bg-emerald-100 text-emerald-600 flex items-center justify-center mx-auto">
                  <CheckCircle2 className="w-8 h-8" />
                </div>
                <div>
                  <h4 className="text-base font-black text-slate-900">Barang Berhasil Ditambahkan!</h4>
                  <p className="text-slate-600 mt-1">
                    <strong>{createdProductName}</strong> sudah masuk ke daftar barang dan siap dijual di Kasir.
                  </p>
                </div>
                <div className="flex flex-col sm:flex-row gap-2 pt-2">
                  <button
                    type="button"
                    onClick={() => {
                      resetProductForm();
                      setTimeout(() => nameInputRef.current?.focus(), 50);
                    }}
                    className="flex-1 py-2.5 px-4 bg-[#0D9488] hover:bg-[#0F766E] text-white font-extrabold rounded-xl flex items-center justify-center gap-1.5 cursor-pointer"
                  >
                    <Plus className="w-4 h-4" />
                    <span>Tambah Barang Berikutnya</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setIsAddModalOpen(false);
                      resetProductForm();
                    }}
                    className="py-2.5 px-5 border border-slate-200 text-slate-700 hover:bg-slate-50 font-bold rounded-xl cursor-pointer"
                  >
                    Selesai
                  </button>
                </div>
              </div>
            ) : (
              <form onSubmit={handleCreateProduct} className="space-y-4 text-xs">
                <div>
                  <label className="block font-bold text-slate-700 mb-1">
                    {isSimpleMode ? 'Nama Barang' : 'Nama Produk'} <span className="text-rose-500">*</span>
                  </label>
                  <input
                    ref={nameInputRef}
                    type="text"
                    required
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    placeholder="Contoh: Es Teh Manis Jumbo / Teh Botol 450ml"
                    className="w-full px-3 py-2.5 border border-slate-300 rounded-xl focus:ring-2 focus:ring-[#0D9488] focus:outline-none"
                    autoFocus
                  />
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label className="block font-bold text-slate-700 mb-1">
                      Harga Jual (Rp) <span className="text-rose-500">*</span>
                    </label>
                    <FormattedNumberInput
                      required
                      min={0}
                      value={price}
                      onChange={(val) => setPrice(val)}
                      className="w-full px-3 py-2.5 border border-slate-300 rounded-xl font-black text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none"
                    />
                  </div>

                  <div>
                    <label className="block font-bold text-slate-700 mb-1">
                      Harga Modal (Opsional, Disarankan)
                    </label>
                    <OptionalFormattedNumberInput
                      min={0}
                      value={costPrice}
                      onChange={(val) => setCostPrice(val)}
                      placeholder="Mis. 3.000"
                      className="w-full px-3 py-2.5 border border-slate-300 rounded-xl font-bold text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none"
                    />
                  </div>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label className="block font-bold text-slate-700 mb-1">Stok Awal</label>
                    <FormattedNumberInput
                      min={0}
                      value={initialStock}
                      onChange={(val) => setInitialStock(val)}
                      className="w-full px-3 py-2.5 border border-slate-300 rounded-xl font-bold text-slate-900 focus:ring-2 focus:ring-[#0D9488] focus:outline-none"
                    />
                    <p className="text-[10px] text-slate-400 mt-1">Default 0 jika belum ada stok</p>
                  </div>

                  {!isSimpleMode && (
                    <div>
                      <label className="block font-bold text-slate-700 mb-1">Kategori</label>
                      <select
                        value={categoryId}
                        onChange={(e) => setCategoryId(e.target.value)}
                        className="w-full px-3 py-2.5 border border-slate-300 rounded-xl focus:ring-2 focus:ring-[#0D9488] focus:outline-none bg-white font-bold"
                      >
                        {tenantCategories.map((cat) => (
                          <option key={cat.id} value={cat.id}>
                            {cat.name}
                          </option>
                        ))}
                      </select>
                    </div>
                  )}
                </div>

                {/* Upload Foto Produk */}
                <div>
                  <label className="block font-bold text-slate-700 mb-1">
                    {isSimpleMode ? 'Foto Barang (Opsional)' : 'Gambar Produk (Opsional)'}
                  </label>
                  <div className="flex items-center gap-3 p-2.5 border border-dashed border-slate-300 rounded-xl bg-slate-50/70">
                    <div className="w-12 h-12 rounded-xl bg-white border border-slate-200 flex items-center justify-center overflow-hidden shrink-0">
                      {newImagePreview ? (
                        <img src={newImagePreview} alt="Preview" className="w-full h-full object-cover" />
                      ) : (
                        <ImagePlus className="w-5 h-5 text-slate-400" />
                      )}
                    </div>
                    <div className="flex-1 min-w-0">
                      <input
                        type="file"
                        accept="image/jpeg,image/png,image/webp"
                        onChange={(e) => {
                          const file = e.target.files?.[0] || null;
                          setNewImageFile(file);
                          setNewImagePreview(file ? URL.createObjectURL(file) : null);
                        }}
                        className="block w-full text-[11px] text-slate-600 file:mr-2.5 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-[11px] file:font-bold file:bg-teal-50 file:text-[#0F766E] hover:file:bg-teal-100 cursor-pointer"
                      />
                      <p className="text-[10px] text-slate-400 mt-0.5">Format JPG, PNG, WebP (maks. 2 MB)</p>
                    </div>
                    {newImageFile && (
                      <button
                        type="button"
                        onClick={() => {
                          setNewImageFile(null);
                          setNewImagePreview(null);
                        }}
                        className="p-1 text-slate-400 hover:text-rose-600 cursor-pointer"
                        title="Hapus gambar"
                      >
                        <X className="w-4 h-4" />
                      </button>
                    )}
                  </div>
                </div>

                {/* Pengaturan Lainnya: Tertutup secara default pada Simple, terbuka atau bisa dibuka di Business/Pro */}
                <div className="border border-slate-200 rounded-2xl overflow-hidden">
                  <button
                    type="button"
                    onClick={() => setShowMoreOptions((prev) => !prev)}
                    className="w-full px-3.5 py-2.5 bg-slate-50 hover:bg-slate-100 flex items-center justify-between text-xs font-extrabold text-slate-700 cursor-pointer"
                  >
                    <span>Pengaturan Lainnya (Kategori, Satuan, SKU, Barcode, Min. Stok)</span>
                    {showMoreOptions ? (
                      <ChevronUp className="w-4 h-4 text-slate-500" />
                    ) : (
                      <ChevronDown className="w-4 h-4 text-slate-500" />
                    )}
                  </button>

                  {showMoreOptions && (
                    <div className="p-3.5 space-y-3 bg-white border-t border-slate-200">
                      <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        {isSimpleMode && (
                          <div>
                            <label className="block font-bold text-slate-700 mb-1">Kategori</label>
                            <select
                              value={categoryId}
                              onChange={(e) => setCategoryId(e.target.value)}
                              className="w-full px-3 py-2 border border-slate-300 rounded-xl focus:ring-2 focus:ring-[#0D9488] focus:outline-none bg-white font-bold"
                            >
                              {tenantCategories.map((cat) => (
                                <option key={cat.id} value={cat.id}>
                                  {cat.name}
                                </option>
                              ))}
                            </select>
                          </div>
                        )}

                        <div>
                          <label className="block font-bold text-slate-700 mb-1">Satuan</label>
                          <select
                            value={unitId}
                            onChange={(e) => setUnitId(e.target.value)}
                            className="w-full px-3 py-2 border border-slate-300 rounded-xl focus:ring-2 focus:ring-[#0D9488] focus:outline-none bg-white font-bold"
                          >
                            {tenantUnits.map((u) => (
                              <option key={u.id} value={u.id}>
                                {u.unit_name} ({u.unit_symbol})
                              </option>
                            ))}
                          </select>
                        </div>

                        <div>
                          <label className="block font-bold text-slate-700 mb-1">Stok Minimum</label>
                          <OptionalFormattedNumberInput
                            min={0}
                            value={minStockQty}
                            onChange={(val) => setMinStockQty(val)}
                            placeholder="Mis. 5"
                            className="w-full px-3 py-2 border border-slate-300 rounded-xl focus:ring-2 focus:ring-[#0D9488] focus:outline-none"
                          />
                        </div>
                      </div>

                      <div className="grid grid-cols-2 gap-3">
                        <div>
                          <label className="block font-bold text-slate-700 mb-1">SKU</label>
                          <input
                            type="text"
                            value={sku}
                            onChange={(e) => setSku(e.target.value)}
                            placeholder="Otomatis"
                            className="w-full px-3 py-2 border border-slate-300 rounded-xl focus:ring-2 focus:ring-[#0D9488] focus:outline-none font-mono"
                          />
                        </div>

                        <div>
                          <label className="block font-bold text-slate-700 mb-1">Barcode</label>
                          <input
                            type="text"
                            value={barcode}
                            onChange={(e) => setBarcode(e.target.value)}
                            placeholder="Scan barcode"
                            className="w-full px-3 py-2 border border-slate-300 rounded-xl focus:ring-2 focus:ring-[#0D9488] focus:outline-none font-mono"
                          />
                        </div>
                      </div>

                      <div>
                        <label className="block font-bold text-slate-700 mb-1">Deskripsi (Opsional)</label>
                        <textarea
                          rows={2}
                          value={description}
                          onChange={(e) => setDescription(e.target.value)}
                          placeholder="Catatan singkat tentang barang..."
                          className="w-full px-3 py-2 border border-slate-300 rounded-xl focus:ring-2 focus:ring-[#0D9488] focus:outline-none"
                        />
                      </div>
                    </div>
                  )}
                </div>

                <div className="flex items-center justify-end space-x-2 pt-3 border-t border-slate-100">
                  <button
                    type="button"
                    disabled={isCreatingProduct}
                    onClick={() => {
                      setIsAddModalOpen(false);
                      resetProductForm();
                    }}
                    className="px-4 py-2 border border-slate-200 text-slate-600 rounded-xl font-bold hover:bg-slate-50 cursor-pointer"
                  >
                    Batal
                  </button>
                  <button
                    type="submit"
                    disabled={isCreatingProduct}
                    className="px-5 py-2 bg-[#0D9488] text-white rounded-xl font-extrabold hover:bg-[#0F766E] shadow-md shadow-teal-900/20 flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
                  >
                    {isCreatingProduct && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                    <span>{isSimpleMode ? 'Simpan Barang' : 'Simpan Produk'}</span>
                  </button>
                </div>
              </form>
            )}
          </div>
        </div>
      )}

      {/* Modal Tambah Stok Langsung */}
      <QuickAddStockModal
        isOpen={isQuickStockOpen}
        onClose={() => setIsQuickStockOpen(false)}
        products={products}
        initialVariantId={quickStockVariantId}
        branchId={selectedBranchId > 0 ? selectedBranchId : undefined}
        onSuccess={async (msg) => {
          setNotification(msg);
          await loadProducts(selectedBranchId > 0 ? selectedBranchId : undefined);
          setTimeout(() => setNotification(null), 4000);
        }}
      />

      {/* Modal Edit Produk */}
      {editTarget && (
        <div className="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4">
          <div className="bg-white rounded-3xl shadow-2xl max-w-md w-full overflow-hidden border border-slate-200 animate-scale-in">
            <div className="bg-gradient-to-r from-[#115E59] to-[#0D9488] p-5 text-white flex items-center justify-between">
              <h3 className="text-base font-black">Edit Produk</h3>
              <button
                type="button"
                onClick={() => setEditTarget(null)}
                className="p-1.5 rounded-full hover:bg-white/20 text-white cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>
            <form onSubmit={handleUpdateProduct} className="p-6 space-y-4 text-xs">
              <div>
                <label className="block font-bold text-slate-700 mb-1">Nama Produk *</label>
                <input
                  type="text"
                  required
                  value={editName}
                  onChange={(e) => setEditName(e.target.value)}
                  className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-bold text-slate-900 focus:outline-none focus:ring-2 focus:ring-[#0D9488]"
                />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block font-bold text-slate-700 mb-1">SKU</label>
                  <input
                    type="text"
                    value={editSku}
                    onChange={(e) => setEditSku(e.target.value)}
                    className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-mono text-slate-900 focus:outline-none focus:ring-2 focus:ring-[#0D9488]"
                  />
                </div>
                <div>
                  <label className="block font-bold text-slate-700 mb-1">Barcode</label>
                  <input
                    type="text"
                    value={editBarcode}
                    onChange={(e) => setEditBarcode(e.target.value)}
                    className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-mono text-slate-900 focus:outline-none focus:ring-2 focus:ring-[#0D9488]"
                  />
                </div>
              </div>
              <div>
                <label className="block font-bold text-slate-700 mb-1">Harga Jual (Rp) *</label>
                <FormattedNumberInput
                  min={0}
                  value={editPrice}
                  onChange={(val) => setEditPrice(val)}
                  className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-black text-[#0D9488] tabular-nums focus:outline-none focus:ring-2 focus:ring-[#0D9488]"
                />
              </div>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="block font-bold text-slate-700 mb-1">Kategori</label>
                  <select
                    value={editCategoryId}
                    onChange={(e) => setEditCategoryId(e.target.value)}
                    className="w-full px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-bold text-slate-800"
                  >
                    <option value="">Tetap</option>
                    {tenantCategories.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.name}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="block font-bold text-slate-700 mb-1">Satuan Dasar</label>
                  <select
                    value={editUnitId}
                    onChange={(e) => setEditUnitId(e.target.value)}
                    className="w-full px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-bold text-slate-800"
                  >
                    <option value="">Tetap</option>
                    {tenantUnits.map((u) => (
                      <option key={u.id} value={u.id}>
                        {u.unit_symbol} - {u.unit_name}
                      </option>
                    ))}
                  </select>
                </div>
              </div>
              <div className="flex justify-end gap-2 pt-2">
                <button
                  type="button"
                  onClick={() => setEditTarget(null)}
                  className="px-4 py-2 rounded-xl text-slate-600 hover:bg-slate-100 font-bold cursor-pointer"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={isSavingEdit}
                  className="px-4 py-2 rounded-xl bg-[#0D9488] hover:bg-[#0F766E] text-white font-bold cursor-pointer disabled:opacity-50"
                >
                  {isSavingEdit ? 'Menyimpan...' : 'Simpan Perubahan'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Modal Konfirmasi Hapus Produk */}
      {deleteTarget && (
        <div className="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4">
          <div className="bg-white rounded-3xl shadow-2xl max-w-sm w-full p-6 border border-slate-200 animate-scale-in space-y-4">
            <h3 className="text-base font-black text-slate-900">Hapus Produk?</h3>
            <p className="text-xs text-slate-600 leading-relaxed">
              Produk <strong>{deleteTarget.product_name}</strong> akan dihapus permanen. Jika produk sudah memiliki riwayat transaksi, sistem akan menolak penghapusan dan Anda dapat menonaktifkannya.
            </p>
            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setDeleteTarget(null)}
                className="px-4 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-100 cursor-pointer"
              >
                Batal
              </button>
              <button
                type="button"
                disabled={isDeletingProduct}
                onClick={handleDeleteProduct}
                className="px-4 py-2 rounded-xl text-xs font-bold bg-rose-600 hover:bg-rose-700 text-white cursor-pointer disabled:opacity-50"
              >
                {isDeletingProduct ? 'Menghapus...' : 'Hapus Permanen'}
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Modal Atur Harga Khusus Cabang */}
      {canBranchPricing && branchPriceTarget && (
        <div className="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4">
          <div className="bg-white rounded-3xl shadow-2xl max-w-md w-full overflow-hidden border border-slate-200 animate-scale-in">
            <div className="bg-gradient-to-r from-[#115E59] to-[#0D9488] p-5 text-white flex items-center justify-between">
              <div>
                <h3 className="text-base font-black">Atur Harga Cabang</h3>
                <p className="text-xs text-teal-100 mt-0.5 truncate max-w-[260px]">
                  {branchPriceTarget.product_name}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setBranchPriceTarget(null)}
                className="p-1.5 rounded-full hover:bg-white/20 text-white cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="p-6 space-y-4 text-xs">
              <div className="p-3 bg-slate-50 rounded-xl border border-slate-200 flex justify-between">
                <span className="text-slate-500">Harga Master Pusat:</span>
                <span className="font-black text-slate-800 tabular-nums">
                  Rp {Number(branchPriceTarget.base_price ?? branchPriceTarget.price ?? 0).toLocaleString('id-ID')}
                </span>
              </div>

              <div>
                <label className="block font-bold text-slate-700 mb-1">
                  Harga Khusus Cabang ({branches.find((b) => b.id === selectedBranchId)?.name || `Cabang #${selectedBranchId}`})
                </label>
                <FormattedNumberInput
                  min={0}
                  value={branchPriceInput}
                  onChange={(val) => setBranchPriceInput(val)}
                  className="w-full p-2.5 bg-slate-50 border border-slate-200 rounded-xl font-black text-sm tabular-nums"
                />
              </div>

              <div className="flex items-center justify-between pt-3 border-t border-slate-100 gap-2">
                <button
                  type="button"
                  disabled={isSavingBranchPrice}
                  onClick={() => handleSaveBranchPrice(true)}
                  className="px-3 py-2 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 font-bold cursor-pointer"
                >
                  Ikut Harga Pusat
                </button>
                <div className="flex items-center space-x-2">
                  <button
                    type="button"
                    onClick={() => setBranchPriceTarget(null)}
                    className="px-3 py-2 rounded-xl text-slate-600 hover:bg-slate-100 font-bold cursor-pointer"
                  >
                    Batal
                  </button>
                  <button
                    type="button"
                    disabled={isSavingBranchPrice}
                    onClick={() => handleSaveBranchPrice(false)}
                    className="px-4 py-2 rounded-xl bg-[#0D9488] hover:bg-[#0F766E] text-white font-bold cursor-pointer disabled:opacity-50"
                  >
                    {isSavingBranchPrice ? 'Menyimpan...' : 'Simpan Harga'}
                  </button>
                </div>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* Hidden input untuk upload cepat foto produk pada kartu/tabel */}
      <input
        ref={quickImageInputRef}
        type="file"
        accept="image/jpeg,image/png,image/webp"
        onChange={handleQuickImageFileChange}
        className="hidden"
      />
    </div>
  );
};
