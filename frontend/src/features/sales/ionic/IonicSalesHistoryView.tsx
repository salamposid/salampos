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
import { apiClient } from '../../../services/api/apiClient';
import { posService } from '../../../services/api/posService';
import { usePosStore } from '../../../stores/usePosStore';

/**
 * Daftar Transaksi & Retur Penjualan versi Ionic untuk HP & Tablet.
 */
export const IonicSalesHistoryView: React.FC = () => {
  const { activeBranchId } = usePosStore();
  const [subTab, setSubTab] = useState<'sales' | 'returns'>('sales');
  const [sales, setSales] = useState<any[]>([]);
  const [returnsList, setReturnsList] = useState<any[]>([]);
  const [searchQuery, setSearchQuery] = useState('');
  const [isLoading, setIsLoading] = useState(true);
  const [selectedSale, setSelectedSale] = useState<any | null>(null);

  const loadData = useCallback(async () => {
    try {
      const params: Record<string, any> = {};
      if (activeBranchId && activeBranchId > 0) {
        params.branch_id = activeBranchId;
      }
      const [salesRes, returnsRes] = await Promise.all([
        apiClient.get('/pos/history', { params }).catch(() => null),
        posService.getSalesReturns().catch(() => []),
      ]);
      const rows = Array.isArray((salesRes as any)?.data)
        ? (salesRes as any).data
        : Array.isArray(salesRes)
        ? (salesRes as any)
        : [];
      setSales(rows);
      setReturnsList(Array.isArray(returnsRes) ? returnsRes : []);
    } finally {
      setIsLoading(false);
    }
  }, [activeBranchId]);

  useEffect(() => {
    setIsLoading(true);
    void loadData();
  }, [loadData]);

  const handleRefresh = async (event: CustomEvent) => {
    await loadData();
    event.detail.complete();
  };

  const filteredSales = useMemo(() => {
    const q = searchQuery.toLowerCase().trim();
    if (!q) return sales;
    return sales.filter(
      (s) =>
        String(s.invoice_number || '')
          .toLowerCase()
          .includes(q) ||
        String(s.customer?.name || s.customer_name || '')
          .toLowerCase()
          .includes(q)
    );
  }, [sales, searchQuery]);

  const filteredReturns = useMemo(() => {
    const q = searchQuery.toLowerCase().trim();
    if (!q) return returnsList;
    return returnsList.filter(
      (r) =>
        String(r.return_number || '')
          .toLowerCase()
          .includes(q) ||
        String(r.sale?.invoice_number || '')
          .toLowerCase()
          .includes(q)
    );
  }, [returnsList, searchQuery]);

  return (
    <IonContent className="bg-[#f8fafc]">
      <IonRefresher slot="fixed" onIonRefresh={handleRefresh}>
        <IonRefresherContent pullingText="Tarik untuk memperbarui" refreshingSpinner="crescent" />
      </IonRefresher>

      <div className="sticky top-0 z-10 bg-white border-b border-slate-200 px-2.5 pt-2 pb-1.5 space-y-1.5">
        <IonSearchbar
          value={searchQuery}
          debounce={0}
          placeholder="Cari nomor nota atau pelanggan..."
          onIonInput={(e) => setSearchQuery(String(e.detail.value ?? ''))}
          className="p-0"
        />

        <IonSegment
          value={subTab}
          onIonChange={(e) => {
            if (e.detail.value) setSubTab(e.detail.value as 'sales' | 'returns');
          }}
        >
          <IonSegmentButton value="sales">
            <IonLabel className="text-xs font-bold">Penjualan ({sales.length})</IonLabel>
          </IonSegmentButton>
          <IonSegmentButton value="returns">
            <IonLabel className="text-xs font-bold">Retur ({returnsList.length})</IonLabel>
          </IonSegmentButton>
        </IonSegment>
      </div>

      {isLoading && sales.length === 0 ? (
        <div className="h-56 flex flex-col items-center justify-center text-slate-500 gap-2">
          <IonSpinner name="crescent" color="primary" />
          <p className="text-xs font-semibold">Memuat riwayat transaksi...</p>
        </div>
      ) : subTab === 'sales' ? (
        filteredSales.length === 0 ? (
          <div className="py-12 px-4 text-center text-xs font-semibold text-slate-400">
            Belum ada transaksi penjualan.
          </div>
        ) : (
          <IonList lines="full" className="bg-white pb-6">
            {filteredSales.map((sale) => (
              <IonItem
                key={sale.id || sale.invoice_number}
                button
                detail
                onClick={() => setSelectedSale(sale)}
              >
                <IonLabel className="py-1.5">
                  <h3 className="text-xs font-mono font-extrabold text-slate-900">
                    {sale.invoice_number}
                  </h3>
                  <p className="text-[11px] text-slate-500 truncate mt-0.5">
                    {sale.customer?.name || sale.customer_name || 'Pelanggan Umum'} •{' '}
                    {sale.sale_date || sale.created_at
                      ? new Date(sale.sale_date || sale.created_at).toLocaleString('id-ID')
                      : '-'}
                  </p>
                </IonLabel>
                <div slot="end" className="text-right shrink-0">
                  <p className="text-xs font-black text-[#0D9488] tabular-nums">
                    Rp {Number(sale.grand_total || 0).toLocaleString('id-ID')}
                  </p>
                  <span className="inline-block mt-0.5 px-2 py-0.5 rounded-full text-[10px] font-bold bg-teal-50 text-[#0F766E]">
                    {String(sale.payment_status || 'paid').toUpperCase()}
                  </span>
                </div>
              </IonItem>
            ))}
          </IonList>
        )
      ) : filteredReturns.length === 0 ? (
        <div className="py-12 px-4 text-center text-xs font-semibold text-slate-400">
          Belum ada transaksi retur penjualan.
        </div>
      ) : (
        <IonList lines="full" className="bg-white pb-6">
          {filteredReturns.map((ret) => (
            <IonItem key={ret.id}>
              <IonLabel className="py-1.5">
                <h3 className="text-xs font-mono font-extrabold text-rose-700">
                  {ret.return_number}
                </h3>
                <p className="text-[11px] text-slate-500 mt-0.5">
                  Nota: {ret.sale?.invoice_number || '-'} • {ret.reason || 'Retur'}
                </p>
              </IonLabel>
              <div slot="end" className="text-right shrink-0">
                <p className="text-xs font-black text-rose-600 tabular-nums">
                  Rp {Number(ret.total_refund_amount || 0).toLocaleString('id-ID')}
                </p>
                <span className="inline-block mt-0.5 px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700">
                  {String(ret.status || 'completed').toUpperCase()}
                </span>
              </div>
            </IonItem>
          ))}
        </IonList>
      )}

      {/* Detail Transaksi Bottom Sheet */}
      <IonModal
        isOpen={Boolean(selectedSale)}
        onDidDismiss={() => setSelectedSale(null)}
        initialBreakpoint={0.75}
        breakpoints={[0, 0.5, 0.75, 0.92]}
      >
        <IonHeader>
          <IonToolbar>
            <IonTitle className="text-sm font-extrabold">
              {selectedSale?.invoice_number || 'Detail Transaksi'}
            </IonTitle>
            <IonButtons slot="end">
              <IonButton onClick={() => setSelectedSale(null)}>Tutup</IonButton>
            </IonButtons>
          </IonToolbar>
        </IonHeader>
        <IonContent>
          {selectedSale && (
            <div className="p-4 space-y-3">
              <div className="bg-slate-50 rounded-2xl p-3 border border-slate-200 space-y-1 text-xs">
                <div className="flex justify-between">
                  <span className="text-slate-500">Pelanggan</span>
                  <span className="font-bold text-slate-900">
                    {selectedSale.customer?.name || selectedSale.customer_name || 'Pelanggan Umum'}
                  </span>
                </div>
                <div className="flex justify-between">
                  <span className="text-slate-500">Kasir</span>
                  <span className="font-semibold text-slate-800">
                    {selectedSale.cashier?.name || selectedSale.cashier_name || '-'}
                  </span>
                </div>
                <div className="flex justify-between">
                  <span className="text-slate-500">Status</span>
                  <span className="font-bold text-[#0D9488] uppercase">
                    {selectedSale.payment_status || 'paid'}
                  </span>
                </div>
              </div>

              {Array.isArray(selectedSale.items) && selectedSale.items.length > 0 && (
                <IonList lines="full" className="border border-slate-200 rounded-2xl overflow-hidden">
                  {selectedSale.items.map((item: any, idx: number) => (
                    <IonItem key={item.id || idx}>
                      <IonLabel>
                        <h4 className="text-xs font-bold text-slate-900">
                          {item.product_name || item.variant?.product?.name || 'Produk'}
                        </h4>
                        <p className="text-[11px] text-slate-500 tabular-nums">
                          {Number(item.quantity)} x Rp{' '}
                          {Number(item.unit_price || 0).toLocaleString('id-ID')}
                        </p>
                      </IonLabel>
                      <span slot="end" className="text-xs font-extrabold text-slate-900 tabular-nums">
                        Rp {Number(item.subtotal || 0).toLocaleString('id-ID')}
                      </span>
                    </IonItem>
                  ))}
                </IonList>
              )}

              <div className="bg-teal-50/70 border border-teal-200 rounded-2xl p-3.5 flex items-center justify-between">
                <span className="text-xs font-bold text-slate-700">Total Pembayaran</span>
                <span className="text-lg font-black text-[#0D9488] tabular-nums">
                  Rp {Number(selectedSale.grand_total || 0).toLocaleString('id-ID')}
                </span>
              </div>
            </div>
          )}
        </IonContent>
      </IonModal>
    </IonContent>
  );
};
