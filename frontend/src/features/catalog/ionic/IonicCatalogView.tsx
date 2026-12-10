import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  IonButton,
  IonButtons,
  IonContent,
  IonHeader,
  IonIcon,
  IonItem,
  IonLabel,
  IonList,
  IonModal,
  IonRefresher,
  IonRefresherContent,
  IonSearchbar,
  IonSegment,
  IonSegmentButton,
  IonSpinner,
  IonTitle,
  IonToolbar,
} from '@ionic/react';
import { closeOutline, filterOutline } from 'ionicons/icons';
import { catalogService } from '../../../services/api/catalogService';
import { storeSettingsService, type StoreBranch } from '../../../services/api/storeSettingsService';
import type { OfflineProduct } from '../../../services/storage/offlineDb';

/**
 * Manajemen Produk versi Ionic untuk HP & Tablet.
 * Menggunakan catalogService yang sama dengan Desktop.
 */
export const IonicCatalogView: React.FC = () => {
  const [products, setProducts] = useState<OfflineProduct[]>([]);
  const [branches, setBranches] = useState<StoreBranch[]>([]);
  const [selectedBranchId, setSelectedBranchId] = useState<number>(0);
  const [selectedCategory, setSelectedCategory] = useState<string>('Semua');
  const [statusFilter, setStatusFilter] = useState<'all' | 'active' | 'low_stock'>('all');
  const [searchQuery, setSearchQuery] = useState('');
  const [isLoading, setIsLoading] = useState(true);
  const [isFilterModalOpen, setIsFilterModalOpen] = useState(false);
  const [selectedProduct, setSelectedProduct] = useState<OfflineProduct | null>(null);

  const loadCatalog = useCallback(async () => {
    try {
      const items = await catalogService.getManagementProducts(
        selectedBranchId > 0 ? selectedBranchId : undefined
      );
      setProducts(items);
    } catch {
      // keep existing state on transient error
    } finally {
      setIsLoading(false);
    }
  }, [selectedBranchId]);

  useEffect(() => {
    storeSettingsService
      .getAll()
      .then((bundle) => {
        if (Array.isArray(bundle?.branches)) {
          setBranches(bundle.branches);
        }
      })
      .catch(() => {});
  }, []);

  useEffect(() => {
    setIsLoading(true);
    void loadCatalog();
  }, [loadCatalog]);

  const handleRefresh = async (event: CustomEvent) => {
    await loadCatalog();
    event.detail.complete();
  };

  const categories = useMemo(
    () => ['Semua', ...Array.from(new Set(products.map((p) => p.category || 'Umum')))],
    [products]
  );

  const filtered = useMemo(() => {
    const q = searchQuery.toLowerCase().trim();
    return products.filter((item) => {
      if (selectedCategory !== 'Semua' && item.category !== selectedCategory) return false;
      const isActive = (item as any).is_active !== false && (item as any).is_active !== 0;
      if (statusFilter === 'active' && !isActive) return false;
      if (statusFilter === 'low_stock' && Number(item.stock_available) > 10) return false;
      if (!q) return true;
      return (
        item.product_name.toLowerCase().includes(q) ||
        item.sku.toLowerCase().includes(q) ||
        item.barcode.includes(q)
      );
    });
  }, [products, selectedCategory, statusFilter, searchQuery]);

  return (
    <IonContent className="bg-[#f8fafc]">
      <IonRefresher slot="fixed" onIonRefresh={handleRefresh}>
        <IonRefresherContent pullingText="Tarik untuk memperbarui" refreshingSpinner="crescent" />
      </IonRefresher>

      {/* Sticky Search & Filter Header */}
      <div className="sticky top-0 z-10 bg-white border-b border-slate-200 px-2.5 pt-2 pb-1.5 space-y-1.5">
        <div className="flex items-center gap-1.5">
          <div className="flex-1 min-w-0">
            <IonSearchbar
              value={searchQuery}
              debounce={0}
              placeholder="Cari nama produk, SKU, barcode..."
              onIonInput={(e) => setSearchQuery(String(e.detail.value ?? ''))}
              className="p-0"
            />
          </div>
          <IonButton
            fill={selectedBranchId > 0 || statusFilter !== 'all' ? 'solid' : 'outline'}
            color="primary"
            size="small"
            onClick={() => setIsFilterModalOpen(true)}
            aria-label="Filter produk"
            className="shrink-0 min-h-[40px]"
          >
            <IonIcon slot="icon-only" icon={filterOutline} />
          </IonButton>
        </div>

        {categories.length > 1 && (
          <IonSegment
            scrollable
            value={selectedCategory}
            onIonChange={(e) => {
              if (e.detail.value) setSelectedCategory(String(e.detail.value));
            }}
          >
            {categories.map((cat) => (
              <IonSegmentButton key={cat} value={cat}>
                <IonLabel className="text-xs font-bold capitalize">{cat}</IonLabel>
              </IonSegmentButton>
            ))}
          </IonSegment>
        )}
      </div>

      {/* Product List */}
      {isLoading && products.length === 0 ? (
        <div className="h-56 flex flex-col items-center justify-center text-slate-500 gap-2">
          <IonSpinner name="crescent" color="primary" />
          <p className="text-xs font-semibold">Memuat daftar produk...</p>
        </div>
      ) : filtered.length === 0 ? (
        <div className="py-12 px-4 text-center text-slate-400">
          <p className="text-xs font-bold text-slate-600">Tidak ada produk yang sesuai filter.</p>
        </div>
      ) : (
        <IonList lines="full" className="bg-white pb-6">
          {filtered.map((item) => {
            const stock = Number(item.stock_available || 0);
            const isLow = stock <= 10;
            const isInactive = (item as any).is_active === false || (item as any).is_active === 0;
            return (
              <IonItem
                key={item.product_variant_id}
                button
                detail
                onClick={() => setSelectedProduct(item)}
              >
                <IonLabel className="py-1.5">
                  <div className="flex items-center gap-1.5">
                    <h3 className="text-[13px] font-bold text-slate-900 truncate">
                      {item.product_name}
                    </h3>
                    {isInactive && (
                      <span className="px-1.5 py-0.5 rounded bg-slate-200 text-slate-600 text-[10px] font-bold">
                        Nonaktif
                      </span>
                    )}
                  </div>
                  <p className="text-[11px] text-slate-500 truncate mt-0.5">
                    {item.category || 'Umum'} • <span className="font-mono">{item.sku}</span>
                  </p>
                </IonLabel>
                <div slot="end" className="text-right shrink-0">
                  <p className="text-xs font-extrabold text-[#0D9488] tabular-nums">
                    Rp {Number(item.price).toLocaleString('id-ID')}
                  </p>
                  <span
                    className={`inline-block mt-0.5 px-2 py-0.5 rounded-full text-[10px] font-bold tabular-nums ${
                      isLow ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-800'
                    }`}
                  >
                    Stok: {stock.toLocaleString('id-ID')} {item.unit_symbol || 'Pcs'}
                  </span>
                </div>
              </IonItem>
            );
          })}
        </IonList>
      )}

      {/* Filter Bottom Sheet */}
      <IonModal
        isOpen={isFilterModalOpen}
        onDidDismiss={() => setIsFilterModalOpen(false)}
        initialBreakpoint={0.5}
        breakpoints={[0, 0.5, 0.75]}
      >
        <IonHeader>
          <IonToolbar>
            <IonTitle className="text-sm font-extrabold">Filter Produk</IonTitle>
            <IonButtons slot="end">
              <IonButton onClick={() => setIsFilterModalOpen(false)}>
                <IonIcon slot="icon-only" icon={closeOutline} />
              </IonButton>
            </IonButtons>
          </IonToolbar>
        </IonHeader>
        <IonContent>
          <div className="p-4 space-y-4">
            <div>
              <label className="block text-xs font-bold text-slate-700 mb-1.5">Status Produk</label>
              <IonSegment
                value={statusFilter}
                onIonChange={(e) => {
                  if (e.detail.value) setStatusFilter(e.detail.value as any);
                }}
              >
                <IonSegmentButton value="all">
                  <IonLabel className="text-xs">Semua</IonLabel>
                </IonSegmentButton>
                <IonSegmentButton value="active">
                  <IonLabel className="text-xs">Aktif</IonLabel>
                </IonSegmentButton>
                <IonSegmentButton value="low_stock">
                  <IonLabel className="text-xs">Stok Menipis</IonLabel>
                </IonSegmentButton>
              </IonSegment>
            </div>

            {branches.length > 0 && (
              <div>
                <label className="block text-xs font-bold text-slate-700 mb-1.5">Cabang</label>
                <select
                  value={selectedBranchId}
                  onChange={(e) => setSelectedBranchId(Number(e.target.value))}
                  className="w-full min-h-[44px] px-3 rounded-xl border border-slate-200 bg-white text-sm font-semibold"
                >
                  <option value={0}>Semua Cabang</option>
                  {branches.map((b) => (
                    <option key={b.id} value={b.id}>
                      {b.name}
                    </option>
                  ))}
                </select>
              </div>
            )}

            <IonButton
              expand="block"
              color="primary"
              onClick={() => setIsFilterModalOpen(false)}
              className="min-h-[48px] font-bold"
            >
              Terapkan Filter
            </IonButton>
          </div>
        </IonContent>
      </IonModal>

      {/* Product Detail Sheet */}
      <IonModal
        isOpen={Boolean(selectedProduct)}
        onDidDismiss={() => setSelectedProduct(null)}
        initialBreakpoint={0.5}
        breakpoints={[0, 0.5, 0.75]}
      >
        <IonHeader>
          <IonToolbar>
            <IonTitle className="text-sm font-extrabold">Detail Produk</IonTitle>
            <IonButtons slot="end">
              <IonButton onClick={() => setSelectedProduct(null)}>Tutup</IonButton>
            </IonButtons>
          </IonToolbar>
        </IonHeader>
        <IonContent>
          {selectedProduct && (
            <IonList lines="inset" className="py-2">
              <IonItem>
                <IonLabel>
                  <p className="text-[11px] text-slate-400">Nama Produk</p>
                  <h3 className="text-sm font-extrabold text-slate-900">
                    {selectedProduct.product_name}
                  </h3>
                </IonLabel>
              </IonItem>
              <IonItem>
                <IonLabel>
                  <p className="text-[11px] text-slate-400">SKU & Barcode</p>
                  <p className="text-xs font-mono font-bold text-slate-700">
                    {selectedProduct.sku} • {selectedProduct.barcode || '-'}
                  </p>
                </IonLabel>
              </IonItem>
              <IonItem>
                <IonLabel>
                  <p className="text-[11px] text-slate-400">Harga Jual</p>
                  <p className="text-sm font-black text-[#0D9488] tabular-nums">
                    Rp {Number(selectedProduct.price).toLocaleString('id-ID')} /{' '}
                    {selectedProduct.unit_symbol || 'Pcs'}
                  </p>
                </IonLabel>
              </IonItem>
              <IonItem>
                <IonLabel>
                  <p className="text-[11px] text-slate-400">Stok Tersedia</p>
                  <p className="text-sm font-bold text-slate-900 tabular-nums">
                    {Number(selectedProduct.stock_available || 0).toLocaleString('id-ID')}{' '}
                    {selectedProduct.unit_symbol || 'Pcs'}
                  </p>
                </IonLabel>
              </IonItem>
            </IonList>
          )}
        </IonContent>
      </IonModal>
    </IonContent>
  );
};
