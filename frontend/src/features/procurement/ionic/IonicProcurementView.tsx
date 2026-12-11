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
import { procurementService } from '../../../services/api/procurementService';

/**
 * Pembelian & Penerimaan Barang versi Ionic untuk HP & Tablet.
 */
export const IonicProcurementView: React.FC = () => {
  const [subTab, setSubTab] = useState<'orders' | 'receipts' | 'suppliers'>('orders');
  const [orders, setOrders] = useState<any[]>([]);
  const [receipts, setReceipts] = useState<any[]>([]);
  const [suppliers, setSuppliers] = useState<any[]>([]);
  const [searchQuery, setSearchQuery] = useState('');
  const [isLoading, setIsLoading] = useState(true);
  const [selectedPo, setSelectedPo] = useState<any | null>(null);

  const loadData = useCallback(async () => {
    try {
      const [poRes, grnRes, supRes] = await Promise.all([
        procurementService.getPurchaseOrders().catch(() => []),
        procurementService.getGoodsReceipts().catch(() => []),
        procurementService.getSuppliers().catch(() => []),
      ]);
      setOrders(Array.isArray(poRes) ? poRes : []);
      setReceipts(Array.isArray(grnRes) ? grnRes : []);
      setSuppliers(Array.isArray(supRes) ? supRes : []);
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

  const q = searchQuery.toLowerCase().trim();
  const filteredOrders = useMemo(
    () =>
      !q
        ? orders
        : orders.filter(
            (po) =>
              String(po.po_number || '')
                .toLowerCase()
                .includes(q) ||
              String(po.supplier?.name || '')
                .toLowerCase()
                .includes(q)
          ),
    [orders, q]
  );

  const filteredReceipts = useMemo(
    () =>
      !q
        ? receipts
        : receipts.filter(
            (r) =>
              String(r.receipt_number || '')
                .toLowerCase()
                .includes(q) ||
              String(r.supplier?.name || '')
                .toLowerCase()
                .includes(q)
          ),
    [receipts, q]
  );

  const filteredSuppliers = useMemo(
    () =>
      !q
        ? suppliers
        : suppliers.filter(
            (s) =>
              String(s.name || '')
                .toLowerCase()
                .includes(q) ||
              String(s.company_name || '')
                .toLowerCase()
                .includes(q)
          ),
    [suppliers, q]
  );

  return (
    <IonContent className="bg-[#f1f5f9]">
      <IonRefresher slot="fixed" onIonRefresh={handleRefresh}>
        <IonRefresherContent pullingText="Tarik untuk memperbarui" refreshingSpinner="crescent" />
      </IonRefresher>

      <div className="sticky top-0 z-10 bg-white/90 backdrop-blur-md border-b border-slate-200/80 px-3 pt-2.5 pb-2 space-y-2">
        <IonSearchbar
          value={searchQuery}
          debounce={0}
          placeholder="Cari PO, GRN, atau supplier..."
          onIonInput={(e) => setSearchQuery(String(e.detail.value ?? ''))}
          className="p-0"
        />

        <IonSegment
          value={subTab}
          onIonChange={(e) => {
            if (e.detail.value) setSubTab(e.detail.value as 'orders' | 'receipts' | 'suppliers');
          }}
        >
          <IonSegmentButton value="orders">
            <IonLabel className="text-xs font-bold">PO ({orders.length})</IonLabel>
          </IonSegmentButton>
          <IonSegmentButton value="receipts">
            <IonLabel className="text-xs font-bold">GRN ({receipts.length})</IonLabel>
          </IonSegmentButton>
          <IonSegmentButton value="suppliers">
            <IonLabel className="text-xs font-bold">Supplier ({suppliers.length})</IonLabel>
          </IonSegmentButton>
        </IonSegment>
      </div>

      {isLoading && orders.length === 0 ? (
        <div className="h-56 flex flex-col items-center justify-center text-slate-500 gap-2">
          <IonSpinner name="crescent" color="primary" />
          <p className="text-xs font-semibold">Memuat data pengadaan...</p>
        </div>
      ) : subTab === 'orders' ? (
        <div className="p-3.5 space-y-2.5 pb-24 md:pb-6">
          {filteredOrders.length === 0 ? (
            <div className="py-12 px-4 text-center text-xs text-slate-400">
              Belum ada Purchase Order.
            </div>
          ) : (
            filteredOrders.map((po) => (
              <button
                key={po.id}
                type="button"
                onClick={() => setSelectedPo(po)}
                className="w-full salampos-card-elevated p-3.5 flex items-center justify-between gap-3 text-left active:scale-[0.98] transition-transform"
              >
                <div className="min-w-0 flex-1">
                  <h3 className="text-xs font-mono font-extrabold text-slate-900">
                    {po.po_number}
                  </h3>
                  <p className="text-[11px] text-slate-500 truncate mt-0.5">
                    {po.supplier?.name || `Supplier #${po.supplier_id}`} • {po.items?.length || 0} item
                  </p>
                </div>
                <div className="text-right shrink-0">
                  <p className="text-xs font-black text-[#0D9488] tabular-nums">
                    Rp {Number(po.total_amount || 0).toLocaleString('id-ID')}
                  </p>
                  <span className="inline-block mt-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-700 uppercase">
                    {String(po.status || 'draft').replace('_', ' ')}
                  </span>
                </div>
              </button>
            ))
          )}
        </div>
      ) : subTab === 'receipts' ? (
        <div className="p-3.5 space-y-2.5 pb-24 md:pb-6">
          {filteredReceipts.length === 0 ? (
            <div className="py-12 px-4 text-center text-xs text-slate-400">
              Belum ada penerimaan barang (GRN).
            </div>
          ) : (
            filteredReceipts.map((r) => (
              <div key={r.id} className="salampos-card-elevated p-3.5 flex items-center justify-between gap-3">
                <div className="min-w-0 flex-1">
                  <h3 className="text-xs font-mono font-extrabold text-slate-900">
                    {r.receipt_number}
                  </h3>
                  <p className="text-[11px] text-slate-500 truncate mt-0.5">
                    {r.supplier?.name || '-'} • PO: {r.purchase_order?.po_number || '-'}
                  </p>
                </div>
                <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 shrink-0">
                  Diterima
                </span>
              </div>
            ))
          )}
        </div>
      ) : (
        <div className="p-3.5 space-y-2.5 pb-24 md:pb-6">
          {filteredSuppliers.length === 0 ? (
            <div className="py-12 px-4 text-center text-xs text-slate-400">
              Belum ada data supplier.
            </div>
          ) : (
            filteredSuppliers.map((s) => (
              <div key={s.id} className="salampos-card-elevated p-3.5">
                <h3 className="text-[13px] font-bold text-slate-900 truncate">{s.name}</h3>
                <p className="text-[11px] text-slate-500 truncate mt-0.5">
                  {s.phone || '-'} {s.company_name ? `• ${s.company_name}` : ''}
                </p>
              </div>
            ))
          )}
        </div>
      )}

      {/* PO Detail Sheet */}
      <IonModal
        isOpen={Boolean(selectedPo)}
        onDidDismiss={() => setSelectedPo(null)}
        initialBreakpoint={0.65}
        breakpoints={[0, 0.65, 0.9]}
      >
        <IonHeader className="salampos-sheet-header">
          <div className="pt-2.5 pb-1 flex justify-center bg-white">
            <div className="w-10 h-1.5 rounded-full bg-slate-300" />
          </div>
          <IonToolbar className="salampos-sheet-toolbar">
            <IonTitle className="text-sm font-extrabold text-slate-900">
              {selectedPo?.po_number || 'Detail PO'}
            </IonTitle>
            <IonButtons slot="end">
              <IonButton onClick={() => setSelectedPo(null)}>Tutup</IonButton>
            </IonButtons>
          </IonToolbar>
        </IonHeader>
        <IonContent>
          {selectedPo && (
            <div className="p-4 space-y-3">
              <div className="bg-slate-50 rounded-2xl p-3 border border-slate-200 space-y-1 text-xs">
                <div className="flex justify-between">
                  <span className="text-slate-500">Supplier</span>
                  <span className="font-bold text-slate-900">
                    {selectedPo.supplier?.name || '-'}
                  </span>
                </div>
                <div className="flex justify-between">
                  <span className="text-slate-500">Status</span>
                  <span className="font-bold text-[#0D9488] uppercase">
                    {String(selectedPo.status || 'draft').replace('_', ' ')}
                  </span>
                </div>
                <div className="flex justify-between">
                  <span className="text-slate-500">Total Tagihan</span>
                  <span className="font-black text-slate-900 tabular-nums">
                    Rp {Number(selectedPo.total_amount || 0).toLocaleString('id-ID')}
                  </span>
                </div>
              </div>
            </div>
          )}
        </IonContent>
      </IonModal>
    </IonContent>
  );
};
