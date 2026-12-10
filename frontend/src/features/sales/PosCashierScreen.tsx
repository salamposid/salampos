import React, { useState, useEffect } from 'react';
import { usePosStore } from '../../stores/usePosStore';
import { useExperience } from '../../hooks/useExperience';
import { getCachedStoreSettings, getEffectiveTaxConfig } from '../../services/api/storeSettingsService';
import { crmService } from '../../services/api/crmService';
import { ProductCatalogGrid } from './ProductCatalogGrid';
import { CartSidebar } from './CartSidebar';
import { MobileCartBottomSheet } from './components/MobileCartBottomSheet';
import { CustomerSelectModal } from './CustomerSelectModal';
import { RecipientSelectModal } from './RecipientSelectModal';
import { DiscountModal } from './DiscountModal';
import { HeldOrdersModal } from './HeldOrdersModal';
import { TableSelectModal } from './TableSelectModal';
import {
  ShoppingBag,
  Trash2,
  User,
  Percent,
  Clock,
  ArrowRight,
} from 'lucide-react';

export const PosCashierScreen: React.FC = () => {
  const {
    cart,
    customerName,
    recipientName,
    recipientMode,
    enableRecipients,
    setRecipientMode,
    getTotalDiscounts,
    getGrandTotal,
    setIsPaymentModalOpen,
    heldOrders,
    setIsHeldOrdersModalOpen,
  } = usePosStore();

  const [isCustomerModalOpen, setIsCustomerModalOpen] = useState(false);
  const [isRecipientModalOpen, setIsRecipientModalOpen] = useState(false);
  const [isDiscountModalOpen, setIsDiscountModalOpen] = useState(false);
  const [isMobileCartOpen, setIsMobileCartOpen] = useState(false);
  const [, setSettingsTick] = useState(0);
  const { mode: experienceMode, hasFeature } = useExperience();
  const isSimpleMode = experienceMode === 'simple';
  const canFnbTables = hasFeature('pos.fnb_tables');

  useEffect(() => {
    const syncCachedPosPolicy = () => {
      const cachedPos = getCachedStoreSettings()?.pos_settings;
      if (cachedPos) {
        usePosStore.getState().syncStorePosSettings(cachedPos);
      }
    };
    syncCachedPosPolicy();
    const handleSettingsUpdated = () => {
      syncCachedPosPolicy();
      setSettingsTick((t) => t + 1);
    };
    window.addEventListener('salampos:store-settings-updated', handleSettingsUpdated);
    return () => window.removeEventListener('salampos:store-settings-updated', handleSettingsUpdated);
  }, []);

  // Sinkronkan pengaturan CRM (termasuk mode penerima) dari server saat kasir dibuka
  useEffect(() => {
    let active = true;
    crmService
      .getSettings()
      .then((remote) => {
        if (!active || !remote) return;
        try {
          localStorage.setItem('salampos_crm_settings', JSON.stringify(remote));
        } catch {
          // ignore storage quota errors
        }
        if (remote.recipientMode) {
          setRecipientMode(remote.recipientMode);
        }
      })
      .catch(() => {
        // tetap gunakan pengaturan lokal saat offline
      });
    return () => {
      active = false;
    };
  }, [setRecipientMode]);

  // Global Keyboard Shortcuts (Dokumen Induk & Best Practice POS)
  useEffect(() => {
    const handleKeyDown = (e: KeyboardEvent) => {
      // Don't intercept if an input is focused and key is not F2-F9
      if (e.key === 'F2') {
        e.preventDefault();
        const input = document.getElementById('pos-search-input') as HTMLInputElement | null;
        if (input) {
          input.focus();
          input.select();
        }
      } else if (e.key === 'F3') {
        e.preventDefault();
        setIsCustomerModalOpen(true);
      } else if (e.key === 'F4') {
        e.preventDefault();
        setIsDiscountModalOpen(true);
      } else if (e.key === 'F8') {
        e.preventDefault();
        if (cart.length > 0) {
          if (recipientMode === 'required' && !recipientName.trim()) {
            setIsRecipientModalOpen(true);
            return;
          }
          setIsPaymentModalOpen(true);
        }
      } else if (e.key === 'F9') {
        e.preventDefault();
        setIsHeldOrdersModalOpen(true);
      } else if (e.key === 'Escape') {
        setIsCustomerModalOpen(false);
        setIsRecipientModalOpen(false);
        setIsDiscountModalOpen(false);
        setIsHeldOrdersModalOpen(false);
        setIsMobileCartOpen(false);
      }
    };

    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [cart.length, recipientMode, recipientName, setIsPaymentModalOpen, setIsHeldOrdersModalOpen]);

  const discounts = getTotalDiscounts();
  const grandTotal = getGrandTotal();
  const totalItemCount = cart.reduce((a, b) => a + b.quantity, 0);

  return (
    <div className="flex-1 flex flex-col h-full bg-slate-50 overflow-hidden relative">
      {/* Mobile Quick Action Bar (< 768px; Tablet & Desktop controls live in Search Bar & CartSidebar) */}
      <div className="flex md:hidden bg-white border-b border-slate-200 px-3 py-2 items-center justify-between gap-2 shrink-0 shadow-2xs">
        <div className="flex items-center px-2.5 py-1.5 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-xl text-slate-700 text-xs font-bold transition-colors min-w-0">
          <button
            type="button"
            onClick={() => setIsCustomerModalOpen(true)}
            className="flex items-center space-x-1.5 truncate max-w-[130px] min-h-[28px]"
          >
            <User className="w-3.5 h-3.5 text-[#0D9488] shrink-0" />
            <span className="truncate">{customerName}</span>
          </button>
          {customerName !== 'Pelanggan Umum' && (
            <button
              type="button"
              onClick={() => {
                const { removeCustomer } = usePosStore.getState();
                removeCustomer();
              }}
              className="p-1 text-slate-400 hover:text-rose-600 ml-1"
              title="Hapus Pelanggan"
            >
              <Trash2 className="w-3.5 h-3.5" />
            </button>
          )}
        </div>

        <div className="flex items-center gap-1.5 shrink-0">
          <button
            type="button"
            onClick={() => setIsDiscountModalOpen(true)}
            className={`px-2.5 py-1.5 rounded-xl border text-xs font-bold flex items-center space-x-1 transition-colors min-h-[36px] ${
              discounts > 0
                ? 'bg-teal-50 border-teal-300 text-[#0F766E]'
                : 'bg-slate-50 hover:bg-slate-100 border-slate-200 text-slate-700'
            }`}
          >
            <Percent className="w-3.5 h-3.5 text-[#0D9488]" />
            <span className="tabular-nums">
              {discounts > 0 ? `-Rp ${discounts.toLocaleString('id-ID')}` : 'Diskon'}
            </span>
          </button>

          <button
            type="button"
            onClick={() => setIsHeldOrdersModalOpen(true)}
            className="px-2.5 py-1.5 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-xl text-slate-700 text-xs font-bold flex items-center space-x-1.5 transition-colors relative min-h-[36px]"
          >
            <Clock className="w-3.5 h-3.5 text-teal-700" />
            <span>Ditahan</span>
            {heldOrders.length > 0 && (
              <span className="w-4 h-4 rounded-full bg-[#0D9488] text-white text-[10px] flex items-center justify-center font-bold tabular-nums">
                {heldOrders.length}
              </span>
            )}
          </button>
        </div>
      </div>

      {/* Main Workspace (2-Column persistent pada Tablet >= 768px & Desktop) */}
      <div
        className={`flex-1 flex flex-col md:flex-row h-[calc(100%-53px)] md:h-full overflow-hidden ${
          cart.length > 0 ? 'pb-20 md:pb-0' : ''
        }`}
      >
        <ProductCatalogGrid />
        <CartSidebar
          onOpenCustomerModal={() => setIsCustomerModalOpen(true)}
          onOpenRecipientModal={() => setIsRecipientModalOpen(true)}
          onOpenDiscountModal={() => setIsDiscountModalOpen(true)}
        />
      </div>

      {/* MOBILE APK STICKY CHECKOUT BAR (< 768px) */}
      {cart.length > 0 && !isMobileCartOpen && (
        <div className="md:hidden fixed bottom-3 left-3 right-3 z-30 pb-[env(safe-area-inset-bottom,0px)] animate-slide-up">
          <button
            type="button"
            onClick={() => setIsMobileCartOpen(true)}
            className="w-full min-h-[56px] px-3.5 py-2.5 bg-gradient-to-r from-[#0D9488] to-[#115E59] text-white rounded-2xl shadow-xl shadow-teal-900/25 flex items-center justify-between border border-teal-400/30 active:scale-[0.99] transition-transform"
          >
            <div className="flex items-center space-x-2.5">
              <div className="w-9 h-9 rounded-xl bg-white/20 flex items-center justify-center text-white font-bold">
                <ShoppingBag className="w-5 h-5" />
              </div>
              <div className="text-left">
                <p className="text-[11px] font-bold text-teal-100 tabular-nums">
                  {totalItemCount} Item di Keranjang
                </p>
                <p className="text-sm font-black text-white tabular-nums">
                  Rp {grandTotal.toLocaleString('id-ID')}
                </p>
              </div>
            </div>

            <div className="flex items-center space-x-1.5 text-xs font-black bg-white text-[#0D9488] px-3.5 py-2 rounded-xl shadow-xs">
              <span>Buka Keranjang</span>
              <ArrowRight className="w-3.5 h-3.5" />
            </div>
          </button>
        </div>
      )}

      {/* Mobile Cart Bottom Sheet (< 768px) */}
      <MobileCartBottomSheet
        isOpen={isMobileCartOpen}
        onClose={() => setIsMobileCartOpen(false)}
        onOpenCustomerModal={() => setIsCustomerModalOpen(true)}
        onOpenDiscountModal={() => setIsDiscountModalOpen(true)}
        onOpenHeldOrdersModal={() => setIsHeldOrdersModalOpen(true)}
        onProceedPayment={() => {
          if (recipientMode === 'required' && !recipientName.trim()) {
            setIsMobileCartOpen(false);
            setIsRecipientModalOpen(true);
            return;
          }
          setIsMobileCartOpen(false);
          setIsPaymentModalOpen(true);
        }}
      />

      {/* Auxiliary Modals */}
      <CustomerSelectModal
        isOpen={isCustomerModalOpen}
        onClose={() => setIsCustomerModalOpen(false)}
        onCustomerSelected={async (cust) => {
          if (
            cust.recipientAlreadyChosen ||
            cust.isGuest ||
            cust.isNewlyCreated ||
            cust.id == null ||
            recipientMode === 'off' ||
            !enableRecipients
          ) {
            return;
          }

          try {
            const data = await crmService.getRecipients(cust.id);
            const list = Array.isArray(data) ? data : [];

            const store = usePosStore.getState();
            if (store.customerId !== cust.id || store.recipientMode === 'off') {
              return;
            }

            store.setCustomerRecipients(list);

            if (list.length === 1) {
              const only = list[0];
              store.setRecipient({
                id: only.id,
                name: only.name,
                phone: only.phone || '',
                notes: only.notes || '',
              });
            } else if (list.length > 1) {
              setIsRecipientModalOpen(true);
            }
          } catch {
            // Jika gagal memuat daftar penerima, lanjutkan tanpa penerima & tanpa popup
          }
        }}
      />
      {recipientMode !== 'off' && enableRecipients && (
        <RecipientSelectModal
          isOpen={isRecipientModalOpen}
          onClose={() => setIsRecipientModalOpen(false)}
        />
      )}
      <DiscountModal
        isOpen={isDiscountModalOpen}
        onClose={() => setIsDiscountModalOpen(false)}
      />
      <HeldOrdersModal />
      {canFnbTables && <TableSelectModal />}
    </div>
  );
};
