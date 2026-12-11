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
  IonSpinner,
  IonTitle,
  IonToolbar,
} from '@ionic/react';
import { crmService } from '../../../services/api/crmService';

/**
 * Daftar & Detail Pelanggan CRM versi Ionic untuk HP & Tablet.
 */
export const IonicCustomerCrmView: React.FC = () => {
  const [customers, setCustomers] = useState<any[]>([]);
  const [searchQuery, setSearchQuery] = useState('');
  const [isLoading, setIsLoading] = useState(true);
  const [selectedCustomer, setSelectedCustomer] = useState<any | null>(null);

  const loadCustomers = useCallback(async () => {
    try {
      const res = await crmService.getCustomers();
      setCustomers(Array.isArray(res) ? res : []);
    } finally {
      setIsLoading(false);
    }
  }, []);

  useEffect(() => {
    setIsLoading(true);
    void loadCustomers();
  }, [loadCustomers]);

  const handleRefresh = async (event: CustomEvent) => {
    await loadCustomers();
    event.detail.complete();
  };

  const filtered = useMemo(() => {
    const q = searchQuery.toLowerCase().trim();
    if (!q) return customers;
    return customers.filter(
      (c) =>
        String(c.name || '')
          .toLowerCase()
          .includes(q) ||
        String(c.phone || '').includes(q) ||
        String(c.customer_code || '')
          .toLowerCase()
          .includes(q)
    );
  }, [customers, searchQuery]);

  return (
    <IonContent className="bg-[#f1f5f9]">
      <IonRefresher slot="fixed" onIonRefresh={handleRefresh}>
        <IonRefresherContent pullingText="Tarik untuk memperbarui" refreshingSpinner="crescent" />
      </IonRefresher>

      <div className="sticky top-0 z-10 bg-white/90 backdrop-blur-md border-b border-slate-200/80 px-3 py-2.5">
        <IonSearchbar
          value={searchQuery}
          debounce={0}
          placeholder="Cari nama, nomor HP, atau kode pelanggan..."
          onIonInput={(e) => setSearchQuery(String(e.detail.value ?? ''))}
          className="p-0"
        />
      </div>

      {isLoading && customers.length === 0 ? (
        <div className="h-56 flex flex-col items-center justify-center text-slate-500 gap-2">
          <IonSpinner name="crescent" color="primary" />
          <p className="text-xs font-semibold">Memuat daftar pelanggan...</p>
        </div>
      ) : filtered.length === 0 ? (
        <div className="py-12 px-4 text-center text-xs font-semibold text-slate-400">
          Tidak ada data pelanggan yang sesuai.
        </div>
      ) : (
        <div className="p-3.5 space-y-2.5 pb-24 md:pb-6">
          {filtered.map((c) => (
            <button
              key={c.id}
              type="button"
              onClick={() => setSelectedCustomer(c)}
              className="w-full salampos-card-elevated p-3.5 flex items-center justify-between gap-3 text-left active:scale-[0.98] transition-transform"
            >
              <div className="min-w-0 flex-1">
                <div className="flex items-center gap-1.5">
                  <h3 className="text-[13px] font-bold text-slate-900 truncate">{c.name}</h3>
                  <span className="px-1.5 py-0.5 rounded bg-amber-50 text-amber-800 text-[10px] font-bold shrink-0">
                    {c.tier?.name || c.loyalty_tier || 'Reguler'}
                  </span>
                </div>
                <p className="text-[11px] text-slate-500 mt-0.5 tabular-nums truncate">
                  {c.phone || '-'} • <span className="font-mono">{c.customer_code}</span>
                </p>
              </div>
              <div className="text-right shrink-0">
                <p className="text-xs font-extrabold text-[#0D9488] tabular-nums">
                  {Number(c.loyalty_points ?? c.points ?? 0).toLocaleString('id-ID')} Poin
                </p>
                {Number(c.credit_limit || 0) > 0 && (
                  <p className="text-[10px] text-slate-500 tabular-nums">
                    Plafon Rp {Number(c.credit_limit).toLocaleString('id-ID')}
                  </p>
                )}
              </div>
            </button>
          ))}
        </div>
      )}

      {/* Detail Pelanggan Sheet */}
      <IonModal
        isOpen={Boolean(selectedCustomer)}
        onDidDismiss={() => setSelectedCustomer(null)}
        initialBreakpoint={0.55}
        breakpoints={[0, 0.55, 0.8]}
      >
        <IonHeader className="salampos-sheet-header">
          <div className="pt-2.5 pb-1 flex justify-center bg-white">
            <div className="w-10 h-1.5 rounded-full bg-slate-300" />
          </div>
          <IonToolbar className="salampos-sheet-toolbar">
            <IonTitle className="text-sm font-extrabold text-slate-900">Detail Pelanggan</IonTitle>
            <IonButtons slot="end">
              <IonButton onClick={() => setSelectedCustomer(null)}>Tutup</IonButton>
            </IonButtons>
          </IonToolbar>
        </IonHeader>
        <IonContent>
          {selectedCustomer && (
            <IonList lines="inset" className="py-2">
              <IonItem>
                <IonLabel>
                  <p className="text-[11px] text-slate-400">Nama & Kode</p>
                  <h3 className="text-sm font-extrabold text-slate-900">
                    {selectedCustomer.name}
                  </h3>
                  <p className="text-xs font-mono text-slate-500">
                    {selectedCustomer.customer_code}
                  </p>
                </IonLabel>
              </IonItem>
              <IonItem>
                <IonLabel>
                  <p className="text-[11px] text-slate-400">Kontak</p>
                  <p className="text-xs font-bold text-slate-800 tabular-nums">
                    {selectedCustomer.phone || '-'} {selectedCustomer.email ? `• ${selectedCustomer.email}` : ''}
                  </p>
                </IonLabel>
              </IonItem>
              <IonItem>
                <IonLabel>
                  <p className="text-[11px] text-slate-400">Poin & Store Credit</p>
                  <p className="text-xs font-extrabold text-[#0D9488] tabular-nums">
                    {Number(selectedCustomer.loyalty_points ?? selectedCustomer.points ?? 0).toLocaleString('id-ID')}{' '}
                    Poin • Saldo Kredit: Rp{' '}
                    {Number(selectedCustomer.store_credit_balance || 0).toLocaleString('id-ID')}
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
