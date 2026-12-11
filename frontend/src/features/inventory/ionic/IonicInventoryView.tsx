import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  IonButton,
  IonButtons,
  IonContent,
  IonHeader,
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
import { inventoryService } from '../../../services/api/inventoryService';

/**
 * Stok & Inventori versi Ionic untuk HP & Tablet.
 * Menggunakan inventoryService yang sama dengan Desktop.
 */
export const IonicInventoryView: React.FC = () => {
  const [subTab, setSubTab] = useState<'balances' | 'mutations'>('balances');
  const [balances, setBalances] = useState<any[]>([]);
  const [mutations, setMutations] = useState<any[]>([]);
  const [searchQuery, setSearchQuery] = useState('');
  const [isLoading, setIsLoading] = useState(true);
  const [selectedBalance, setSelectedBalance] = useState<any | null>(null);

  const loadData = useCallback(async () => {
    try {
      const [balRes, txRes] = await Promise.all([
        inventoryService.getBalances().catch(() => []),
        inventoryService.getTransactions(50).catch(() => []),
      ]);
      setBalances(Array.isArray(balRes) ? balRes : []);
      setMutations(Array.isArray(txRes) ? txRes : []);
    } finally {
      setIsLoading(false);
    }
  }, []);

  useEffect(() => {
    setIsLoading(true);
    void loadData();
  }, [loadData]);

  const handleRefresh = async (event: CustomEvent) => {
    await loadData();
    event.detail.complete();
  };

  const getBalanceName = (b: any) =>
    b.product_name || b.variant?.product?.name || b.variant?.product?.product_name || 'Produk';
  const getBalanceSku = (b: any) => b.sku || b.variant?.sku || '-';
  const getBalanceWarehouse = (b: any) => b.warehouse_name || b.warehouse?.name || 'Gudang';
  const getBalanceUnit = (b: any) =>
    b.unit || b.variant?.base_unit?.symbol || b.variant?.unit_symbol || 'pcs';

  const filteredBalances = useMemo(() => {
    const q = searchQuery.toLowerCase().trim();
    if (!q) return balances;
    return balances.filter(
      (b) =>
        String(getBalanceName(b)).toLowerCase().includes(q) ||
        String(getBalanceSku(b)).toLowerCase().includes(q) ||
        String(getBalanceWarehouse(b)).toLowerCase().includes(q)
    );
  }, [balances, searchQuery]);

  const filteredMutations = useMemo(() => {
    const q = searchQuery.toLowerCase().trim();
    if (!q) return mutations;
    return mutations.filter(
      (m) =>
        String(m.product_name || m.variant?.product?.name || '')
          .toLowerCase()
          .includes(q) ||
        String(m.reference_number || m.transaction_type || '')
          .toLowerCase()
          .includes(q)
    );
  }, [mutations, searchQuery]);

  return (
    <IonContent className="bg-[#f1f5f9]">
      <IonRefresher slot="fixed" onIonRefresh={handleRefresh}>
        <IonRefresherContent pullingText="Tarik untuk memperbarui" refreshingSpinner="crescent" />
      </IonRefresher>

      <div className="sticky top-0 z-10 bg-white/90 backdrop-blur-md border-b border-slate-200/80 px-3 pt-2.5 pb-2 space-y-2">
        <IonSearchbar
          value={searchQuery}
          debounce={0}
          placeholder="Cari produk, SKU, atau gudang..."
          onIonInput={(e) => setSearchQuery(String(e.detail.value ?? ''))}
          className="p-0"
        />

        <IonSegment
          value={subTab}
          onIonChange={(e) => {
            if (e.detail.value) setSubTab(e.detail.value as 'balances' | 'mutations');
          }}
        >
          <IonSegmentButton value="balances">
            <IonLabel className="text-xs font-bold">Saldo Stok ({balances.length})</IonLabel>
          </IonSegmentButton>
          <IonSegmentButton value="mutations">
            <IonLabel className="text-xs font-bold">Mutasi ({mutations.length})</IonLabel>
          </IonSegmentButton>
        </IonSegment>
      </div>

      {isLoading && balances.length === 0 ? (
        <div className="h-56 flex flex-col items-center justify-center text-slate-500 gap-2">
          <IonSpinner name="crescent" color="primary" />
          <p className="text-xs font-semibold">Memuat data stok...</p>
        </div>
      ) : subTab === 'balances' ? (
        filteredBalances.length === 0 ? (
          <div className="py-12 px-4 text-center text-xs font-semibold text-slate-400">
            Belum ada saldo stok.
          </div>
        ) : (
          <div className="p-3.5 space-y-2.5 pb-24 md:pb-6">
            {filteredBalances.map((b) => {
              const available = Number(b.available_qty || 0);
              const needsReorder = available <= Number(b.reorder_point_qty || 10);
              return (
                <button
                  key={b.id}
                  type="button"
                  onClick={() => setSelectedBalance(b)}
                  className="w-full salampos-card-elevated p-3.5 flex items-center justify-between gap-3 text-left active:scale-[0.98] transition-transform"
                >
                  <div className="min-w-0 flex-1">
                    <h3 className="text-[13px] font-bold text-slate-900 truncate">
                      {getBalanceName(b)}
                    </h3>
                    <p className="text-[11px] text-slate-500 truncate mt-0.5">
                      {getBalanceWarehouse(b)} • <span className="font-mono">{getBalanceSku(b)}</span>
                    </p>
                  </div>
                  <div className="text-right shrink-0">
                    <p className="text-xs font-black text-[#0D9488] tabular-nums">
                      {available.toLocaleString('id-ID')} {getBalanceUnit(b)}
                    </p>
                    <span
                      className={`inline-block mt-1 px-2 py-0.5 rounded-full text-[10px] font-bold ${
                        needsReorder
                          ? 'bg-rose-50 text-rose-700'
                          : 'bg-emerald-50 text-emerald-700'
                      }`}
                    >
                      {needsReorder ? 'Reorder' : 'Aman'}
                    </span>
                  </div>
                </button>
              );
            })}
          </div>
        )
      ) : filteredMutations.length === 0 ? (
        <div className="py-12 px-4 text-center text-xs font-semibold text-slate-400">
          Belum ada mutasi stok.
        </div>
      ) : (
        <div className="p-3.5 space-y-2.5 pb-24 md:pb-6">
          {filteredMutations.map((m, idx) => {
            const qty = Number(m.quantity_change ?? m.quantity ?? 0);
            const isOut = qty < 0 || String(m.transaction_type || '').includes('out');
            return (
              <div key={m.id || idx} className="salampos-card-elevated p-3.5 flex items-center justify-between gap-3">
                <div className="min-w-0 flex-1">
                  <h3 className="text-xs font-bold text-slate-900 truncate">
                    {m.product_name || m.variant?.product?.name || 'Mutasi Stok'}
                  </h3>
                  <p className="text-[11px] text-slate-500 truncate mt-0.5">
                    {m.transaction_type || '-'} • {m.reference_number || '-'}
                  </p>
                </div>
                <span
                  className={`text-xs font-black tabular-nums shrink-0 ${
                    isOut ? 'text-rose-600' : 'text-emerald-700'
                  }`}
                >
                  {qty > 0 ? `+${qty.toLocaleString('id-ID')}` : qty.toLocaleString('id-ID')}
                </span>
              </div>
            );
          })}
        </div>
      )}

      {/* Detail Saldo Stok Sheet */}
      <IonModal
        isOpen={Boolean(selectedBalance)}
        onDidDismiss={() => setSelectedBalance(null)}
        initialBreakpoint={0.5}
        breakpoints={[0, 0.5, 0.75]}
      >
        <IonHeader className="salampos-sheet-header">
          <div className="pt-2.5 pb-1 flex justify-center bg-white">
            <div className="w-10 h-1.5 rounded-full bg-slate-300" />
          </div>
          <IonToolbar className="salampos-sheet-toolbar">
            <IonTitle className="text-sm font-extrabold text-slate-900">Rincian Stok Gudang</IonTitle>
            <IonButtons slot="end">
              <IonButton onClick={() => setSelectedBalance(null)}>Tutup</IonButton>
            </IonButtons>
          </IonToolbar>
        </IonHeader>
        <IonContent>
          {selectedBalance && (
            <IonList lines="inset" className="py-2">
              <IonItem>
                <IonLabel>
                  <p className="text-[11px] text-slate-400">Produk</p>
                  <h3 className="text-sm font-extrabold text-slate-900">
                    {getBalanceName(selectedBalance)}
                  </h3>
                </IonLabel>
              </IonItem>
              <IonItem>
                <IonLabel>
                  <p className="text-[11px] text-slate-400">Gudang</p>
                  <p className="text-xs font-bold text-slate-800">
                    {getBalanceWarehouse(selectedBalance)} ({selectedBalance.warehouse_code || selectedBalance.warehouse?.code || '-'})
                  </p>
                </IonLabel>
              </IonItem>
              <IonItem>
                <IonLabel>
                  <p className="text-[11px] text-slate-400">Fisik / Tercadangkan / Siap Jual</p>
                  <p className="text-xs font-extrabold text-[#0D9488] tabular-nums">
                    {Number(selectedBalance.on_hand_qty || 0).toLocaleString('id-ID')} /{' '}
                    {Number(selectedBalance.reserved_qty || 0).toLocaleString('id-ID')} /{' '}
                    {Number(selectedBalance.available_qty || 0).toLocaleString('id-ID')}{' '}
                    {getBalanceUnit(selectedBalance)}
                  </p>
                </IonLabel>
              </IonItem>
              <IonItem>
                <IonLabel>
                  <p className="text-[11px] text-slate-400">Min Stock / Reorder Point</p>
                  <p className="text-xs font-bold text-slate-800 tabular-nums">
                    Min {selectedBalance.min_stock_qty} • ROP {selectedBalance.reorder_point_qty}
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
