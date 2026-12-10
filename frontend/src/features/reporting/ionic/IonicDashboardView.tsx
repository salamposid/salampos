import React, { useCallback, useEffect, useState } from 'react';
import {
  IonButton,
  IonCard,
  IonCardContent,
  IonCardHeader,
  IonCardTitle,
  IonContent,
  IonIcon,
  IonItem,
  IonLabel,
  IonList,
  IonRefresher,
  IonRefresherContent,
  IonSegment,
  IonSegmentButton,
  IonSpinner,
} from '@ionic/react';
import {
  alertCircleOutline,
  cartOutline,
  trendingUpOutline,
} from 'ionicons/icons';
import {
  dashboardService,
  type ExecutiveDashboardData,
} from '../../../services/api/dashboardService';
import { usePosStore } from '../../../stores/usePosStore';
import { useExperience } from '../../../hooks/useExperience';

interface IonicDashboardViewProps {
  onOpenPos: () => void;
  onNavigateToReport?: () => void;
}

/**
 * Beranda (Executive Dashboard) versi Ionic untuk HP & Tablet.
 * Menggunakan dashboardService yang sama dengan Desktop.
 */
export const IonicDashboardView: React.FC<IonicDashboardViewProps> = ({
  onOpenPos,
  onNavigateToReport,
}) => {
  const { activeBranchId } = usePosStore();
  const { mode: experienceMode } = useExperience();
  const isSimpleMode = experienceMode === 'simple';

  const [period, setPeriod] = useState<'today' | '7d' | '30d'>('today');
  const [data, setData] = useState<ExecutiveDashboardData | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const loadData = useCallback(async () => {
    setError(null);
    try {
      const res = await dashboardService.getExecutiveDashboard(
        period,
        activeBranchId && activeBranchId > 0 ? activeBranchId : undefined
      );
      setData(res);
    } catch (e: any) {
      setError(e?.message || 'Gagal memuat ringkasan beranda.');
    } finally {
      setIsLoading(false);
    }
  }, [period, activeBranchId]);

  useEffect(() => {
    setIsLoading(true);
    void loadData();
  }, [loadData]);

  const handleRefresh = async (event: CustomEvent) => {
    await loadData();
    event.detail.complete();
  };

  const kpis = data?.kpis;

  return (
    <IonContent className="bg-[#f8fafc]">
      <IonRefresher slot="fixed" onIonRefresh={handleRefresh}>
        <IonRefresherContent pullingText="Tarik untuk memperbarui" refreshingSpinner="crescent" />
      </IonRefresher>

      <div className="p-3 sm:p-4 space-y-3 pb-6">
        {/* Period Switcher + Quick POS Button */}
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
          <IonSegment
            value={period}
            onIonChange={(e) => {
              if (e.detail.value) {
                setPeriod(e.detail.value as 'today' | '7d' | '30d');
              }
            }}
            className="bg-white rounded-xl border border-slate-200"
          >
            <IonSegmentButton value="today">
              <IonLabel className="text-xs font-bold">Hari Ini</IonLabel>
            </IonSegmentButton>
            <IonSegmentButton value="7d">
              <IonLabel className="text-xs font-bold">7 Hari</IonLabel>
            </IonSegmentButton>
            <IonSegmentButton value="30d">
              <IonLabel className="text-xs font-bold">30 Hari</IonLabel>
            </IonSegmentButton>
          </IonSegment>

          <IonButton
            color="primary"
            onClick={onOpenPos}
            className="min-h-[44px] font-bold shrink-0"
          >
            <IonIcon slot="start" icon={cartOutline} />
            Buka Kasir (POS)
          </IonButton>
        </div>

        {isLoading && !data ? (
          <div className="h-48 flex flex-col items-center justify-center text-slate-500 gap-2">
            <IonSpinner name="crescent" color="primary" />
            <p className="text-xs font-semibold">Memuat ringkasan usaha...</p>
          </div>
        ) : error ? (
          <IonCard className="m-0 rounded-2xl border border-rose-200 shadow-2xs">
            <IonCardContent className="text-center space-y-2 py-5">
              <p className="text-xs font-bold text-rose-700">{error}</p>
              <IonButton size="small" color="primary" onClick={() => void loadData()}>
                Coba Lagi
              </IonButton>
            </IonCardContent>
          </IonCard>
        ) : (
          <>
            {/* KPI Summary Cards */}
            <div className="grid grid-cols-2 md:grid-cols-4 gap-2.5">
              <IonCard className="m-0 rounded-2xl border border-slate-200/80 shadow-2xs">
                <IonCardContent className="p-3.5">
                  <p className="text-[11px] font-bold text-slate-500 uppercase">Omzet Bersih</p>
                  <p className="text-base sm:text-lg font-black text-[#0D9488] tabular-nums mt-1">
                    Rp {Number(kpis?.net_sales || 0).toLocaleString('id-ID')}
                  </p>
                  <p className="text-[10px] text-slate-400 mt-0.5 tabular-nums">
                    Bruto: Rp {Number(kpis?.gross_sales || 0).toLocaleString('id-ID')}
                  </p>
                </IonCardContent>
              </IonCard>

              <IonCard className="m-0 rounded-2xl border border-slate-200/80 shadow-2xs">
                <IonCardContent className="p-3.5">
                  <p className="text-[11px] font-bold text-slate-500 uppercase">Transaksi</p>
                  <p className="text-base sm:text-lg font-black text-slate-900 tabular-nums mt-1">
                    {Number(kpis?.total_orders || 0).toLocaleString('id-ID')}
                  </p>
                  <p className="text-[10px] text-slate-400 mt-0.5 tabular-nums">
                    Rata-rata: Rp {Number(kpis?.average_order_value || 0).toLocaleString('id-ID')}
                  </p>
                </IonCardContent>
              </IonCard>

              {!isSimpleMode && (
                <>
                  <IonCard className="m-0 rounded-2xl border border-slate-200/80 shadow-2xs">
                    <IonCardContent className="p-3.5">
                      <p className="text-[11px] font-bold text-slate-500 uppercase">Laba Kotor</p>
                      <p className="text-base sm:text-lg font-black text-emerald-700 tabular-nums mt-1">
                        Rp {Number(kpis?.gross_profit || 0).toLocaleString('id-ID')}
                      </p>
                      <p className="text-[10px] text-slate-400 mt-0.5 tabular-nums">
                        Margin: {Number(kpis?.margin_percent || 0).toFixed(1)}%
                      </p>
                    </IonCardContent>
                  </IonCard>

                  <IonCard className="m-0 rounded-2xl border border-slate-200/80 shadow-2xs">
                    <IonCardContent className="p-3.5">
                      <p className="text-[11px] font-bold text-slate-500 uppercase">Stok Menipis</p>
                      <p className="text-base sm:text-lg font-black text-amber-600 tabular-nums mt-1">
                        {Number(data?.low_stock_count ?? data?.low_stock_alerts?.length ?? 0).toLocaleString('id-ID')}
                      </p>
                      <p className="text-[10px] text-slate-400 mt-0.5">Item perlu restock</p>
                    </IonCardContent>
                  </IonCard>
                </>
              )}
            </div>

            {/* Top Products & Low Stock Alerts */}
            <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
              <IonCard className="m-0 rounded-2xl border border-slate-200/80 shadow-2xs">
                <IonCardHeader className="pb-2 flex flex-row items-center justify-between">
                  <IonCardTitle className="text-sm font-extrabold text-slate-900 flex items-center gap-1.5">
                    <IonIcon icon={trendingUpOutline} className="text-[#0D9488]" />
                    <span>Produk Terlaris</span>
                  </IonCardTitle>
                  {onNavigateToReport && (
                    <button
                      type="button"
                      onClick={onNavigateToReport}
                      className="text-xs font-bold text-[#0D9488]"
                    >
                      Lihat Laporan
                    </button>
                  )}
                </IonCardHeader>
                <IonCardContent className="p-0">
                  {!data?.top_products?.length ? (
                    <p className="px-4 pb-4 text-xs text-slate-400">
                      Belum ada penjualan pada periode ini.
                    </p>
                  ) : (
                    <IonList lines="full">
                      {data.top_products.slice(0, 5).map((item) => (
                        <IonItem key={item.variant_id}>
                          <IonLabel>
                            <h4 className="text-xs font-bold text-slate-900 truncate">
                              {item.product_name}
                            </h4>
                            <p className="text-[11px] text-slate-500 tabular-nums">
                              Terjual {Number(item.quantity_sold).toLocaleString('id-ID')} unit
                            </p>
                          </IonLabel>
                          <span
                            slot="end"
                            className="text-xs font-extrabold text-[#0F766E] tabular-nums"
                          >
                            Rp {Number(item.net_sales).toLocaleString('id-ID')}
                          </span>
                        </IonItem>
                      ))}
                    </IonList>
                  )}
                </IonCardContent>
              </IonCard>

              <IonCard className="m-0 rounded-2xl border border-slate-200/80 shadow-2xs">
                <IonCardHeader className="pb-2">
                  <IonCardTitle className="text-sm font-extrabold text-slate-900 flex items-center gap-1.5">
                    <IonIcon icon={alertCircleOutline} className="text-amber-600" />
                    <span>Peringatan Stok Menipis</span>
                  </IonCardTitle>
                </IonCardHeader>
                <IonCardContent className="p-0">
                  {!data?.low_stock_alerts?.length ? (
                    <p className="px-4 pb-4 text-xs text-slate-400">
                      Seluruh stok berada di atas batas aman.
                    </p>
                  ) : (
                    <IonList lines="full">
                      {data.low_stock_alerts.slice(0, 5).map((alert: any, idx: number) => (
                        <IonItem key={`${alert.warehouse_id}-${alert.sku || idx}`}>
                          <IonLabel>
                            <h4 className="text-xs font-bold text-slate-900 truncate">
                              {alert.product_name}
                            </h4>
                            <p className="text-[11px] text-slate-500 truncate">
                              {alert.warehouse_name || 'Gudang'} • {alert.sku || '-'}
                            </p>
                          </IonLabel>
                          <span
                            slot="end"
                            className="px-2 py-0.5 rounded-full bg-rose-50 border border-rose-200 text-rose-700 text-[11px] font-bold tabular-nums"
                          >
                            Sisa {Number(alert.available_qty ?? 0).toLocaleString('id-ID')}
                          </span>
                        </IonItem>
                      ))}
                    </IonList>
                  )}
                </IonCardContent>
              </IonCard>
            </div>
          </>
        )}
      </div>
    </IonContent>
  );
};
