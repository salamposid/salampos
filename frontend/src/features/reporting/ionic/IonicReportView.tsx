import React, { useCallback, useEffect, useState } from 'react';
import {
  IonButton,
  IonCard,
  IonCardContent,
  IonContent,
  IonItem,
  IonLabel,
  IonList,
  IonRefresher,
  IonRefresherContent,
  IonSegment,
  IonSegmentButton,
  IonSpinner,
} from '@ionic/react';
import { apiClient } from '../../../services/api/apiClient';
import { usePosStore } from '../../../stores/usePosStore';
import { useExperience } from '../../../hooks/useExperience';

type QuickReportGroup = 'sales' | 'inventory' | 'finance';

const GROUP_DEFAULT_REPORT: Record<QuickReportGroup, string> = {
  sales: 'sales_summary',
  inventory: 'inventory_valuation',
  finance: 'finance_pnl',
};

/**
 * Ringkasan Pusat Laporan versi Ionic untuk HP & Tablet.
 * Menggunakan endpoint /reporting/center yang sama dengan Desktop.
 */
export const IonicReportView: React.FC = () => {
  const { activeBranchId } = usePosStore();
  const { hasFeature } = useExperience();
  const canFinanceReport = hasFeature('accounting.profit_loss');
  const [group, setGroup] = useState<QuickReportGroup>('sales');
  const [payload, setPayload] = useState<any | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const loadReport = useCallback(async () => {
    setError(null);
    try {
      const today = new Date().toISOString().slice(0, 10);
      const params: Record<string, any> = {
        group,
        report: GROUP_DEFAULT_REPORT[group],
        start_date: today,
        end_date: today,
      };
      if (activeBranchId && activeBranchId > 0) {
        params.branch_id = activeBranchId;
      }
      const res: any = await apiClient.get('/reporting/center', { params });
      setPayload(res?.data ?? res);
    } catch (e: any) {
      setError(e?.message || 'Gagal memuat laporan.');
    } finally {
      setIsLoading(false);
    }
  }, [group, activeBranchId]);

  useEffect(() => {
    setIsLoading(true);
    void loadReport();
  }, [loadReport]);

  const handleRefresh = async (event: CustomEvent) => {
    await loadReport();
    event.detail.complete();
  };

  const formatKpi = (value: number, format: string) => {
    if (format === 'currency') return `Rp ${Number(value || 0).toLocaleString('id-ID')}`;
    if (format === 'percent') return `${Number(value || 0).toFixed(1)}%`;
    return Number(value || 0).toLocaleString('id-ID');
  };

  const kpis: any[] = Array.isArray(payload?.kpis) ? payload.kpis : [];
  const columns: any[] = Array.isArray(payload?.columns) ? payload.columns : [];
  const rows: any[] = Array.isArray(payload?.rows) ? payload.rows : [];

  return (
    <IonContent className="bg-[#f8fafc]">
      <IonRefresher slot="fixed" onIonRefresh={handleRefresh}>
        <IonRefresherContent pullingText="Tarik untuk memperbarui" refreshingSpinner="crescent" />
      </IonRefresher>

      <div className="p-3 sm:p-4 space-y-3 pb-6">
        <IonSegment
          value={group}
          onIonChange={(e) => {
            if (e.detail.value) setGroup(e.detail.value as QuickReportGroup);
          }}
          className="bg-white rounded-xl border border-slate-200"
        >
          <IonSegmentButton value="sales">
            <IonLabel className="text-xs font-bold">Penjualan</IonLabel>
          </IonSegmentButton>
          <IonSegmentButton value="inventory">
            <IonLabel className="text-xs font-bold">Stok</IonLabel>
          </IonSegmentButton>
          {canFinanceReport && (
            <IonSegmentButton value="finance">
              <IonLabel className="text-xs font-bold">Keuangan</IonLabel>
            </IonSegmentButton>
          )}
        </IonSegment>

        {isLoading && !payload ? (
          <div className="h-48 flex flex-col items-center justify-center text-slate-500 gap-2">
            <IonSpinner name="crescent" color="primary" />
            <p className="text-xs font-semibold">Menyiapkan laporan...</p>
          </div>
        ) : error ? (
          <IonCard className="m-0 rounded-2xl border border-rose-200">
            <IonCardContent className="text-center space-y-2 py-5">
              <p className="text-xs font-bold text-rose-700">{error}</p>
              <IonButton size="small" color="primary" onClick={() => void loadReport()}>
                Muat Ulang
              </IonButton>
            </IonCardContent>
          </IonCard>
        ) : (
          <>
            {payload?.title && (
              <div className="px-1">
                <h3 className="text-sm font-extrabold text-slate-900">{payload.title}</h3>
                {payload.subtitle && (
                  <p className="text-[11px] text-slate-500">{payload.subtitle}</p>
                )}
              </div>
            )}

            {kpis.length > 0 && (
              <div className="grid grid-cols-2 md:grid-cols-4 gap-2.5">
                {kpis.map((kpi, idx) => (
                  <IonCard key={idx} className="m-0 rounded-2xl border border-slate-200/80 shadow-2xs">
                    <IonCardContent className="p-3">
                      <p className="text-[10.5px] font-bold text-slate-500 uppercase truncate">
                        {kpi.label}
                      </p>
                      <p className="text-sm sm:text-base font-black text-[#0D9488] tabular-nums mt-1">
                        {formatKpi(kpi.value, kpi.format)}
                      </p>
                    </IonCardContent>
                  </IonCard>
                ))}
              </div>
            )}

            <IonCard className="m-0 rounded-2xl border border-slate-200/80 shadow-2xs overflow-hidden">
              {rows.length === 0 ? (
                <IonCardContent className="text-center py-8 text-xs text-slate-400">
                  Belum ada data baris laporan pada periode ini.
                </IonCardContent>
              ) : (
                <IonList lines="full">
                  {rows.slice(0, 30).map((row, rIdx) => {
                    const primaryCol = columns[0];
                    const valueCol = columns[columns.length - 1];
                    const secondaryCol = columns.length > 2 ? columns[1] : null;
                    return (
                      <IonItem key={rIdx}>
                        <IonLabel className="py-1">
                          <h4 className="text-xs font-bold text-slate-900 truncate">
                            {primaryCol ? String(row[primaryCol.key] ?? '-') : '-'}
                          </h4>
                          {secondaryCol && (
                            <p className="text-[11px] text-slate-500 truncate">
                              {secondaryCol.label}: {String(row[secondaryCol.key] ?? '-')}
                            </p>
                          )}
                        </IonLabel>
                        {valueCol && valueCol !== primaryCol && (
                          <span
                            slot="end"
                            className="text-xs font-extrabold text-[#0F766E] tabular-nums"
                          >
                            {valueCol.format
                              ? formatKpi(Number(row[valueCol.key] || 0), valueCol.format)
                              : String(row[valueCol.key] ?? '-')}
                          </span>
                        )}
                      </IonItem>
                    );
                  })}
                </IonList>
              )}
            </IonCard>
          </>
        )}
      </div>
    </IonContent>
  );
};
