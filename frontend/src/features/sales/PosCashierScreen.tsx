import React, { useState, useEffect } from 'react';
import { usePosStore } from '../../stores/usePosStore';
import { useExperience } from '../../hooks/useExperience';
import { getCachedStoreSettings, getEffectiveTaxConfig } from '../../services/api/storeSettingsService';
import { crmService } from '../../services/api/crmService';
import { ProductCatalogGrid } from './ProductCatalogGrid';
import { CartSidebar } from './CartSidebar';
import { CustomerSelectModal } from './CustomerSelectModal';
import { RecipientSelectModal } from './RecipientSelectModal';
import { DiscountModal } from './DiscountModal';
import { HeldOrdersModal } from './HeldOrdersModal';
import { TableSelectModal } from './TableSelectModal';
import {
  ShoppingBag,
  CreditCard,
  Barcode,
  Search,
  Plus,
  Minus,
  Trash2,
  X,
  User,
  Percent,
  Clock,
  ArrowRight,
} from 'lucide-react';

export const PosCashierScreen: React.FC = () => {
  const {
    cart,
    updateQuantity,
    removeItem,
    clearCart,
    customerName,
    recipientName,
    recipientMode,
    enableRecipients,
    setRecipientMode,
    getSubtotal,
    getTotalDiscounts,
    getTaxAmount,
    getRoundingAmount,
    disableRounding,
    setDisableRounding,
    getGrandTotal,
    setIsPaymentModalOpen,
    holdCurrentOrder,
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

  const subtotal = getSubtotal();
  const discounts = getTotalDiscounts();
  const tax = getTaxAmount();
  const rounding = getRoundingAmount();
  const grandTotal = getGrandTotal();
  const totalItemCount = cart.reduce((a, b) => a + b.quantity, 0);

  return (
    <div className="flex-1 flex flex-col h-full bg-slate-50 overflow-hidden relative">
      {/* Mobile Quick Action Bar (Desktop controls live in Search Bar & CartSidebar) */}
      <div className="flex lg:hidden bg-white border-b border-slate-200 px-4 py-2 items-center justify-between shrink-0 shadow-2xs">
        <div className="flex items-center px-2.5 py-1.5 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-xl text-slate-700 text-xs font-bold transition-colors min-w-0">
          <button
            type="button"
            onClick={() => setIsCustomerModalOpen(true)}
            className="flex items-center space-x-1.5 truncate max-w-[140px]"
          >
            <User className="w-3.5 h-3.5 text-[#0D9488]" />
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

        <button
          type="button"
          onClick={() => setIsHeldOrdersModalOpen(true)}
          className="px-2.5 py-1.5 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-xl text-slate-700 text-xs font-bold flex items-center space-x-1.5 transition-colors relative"
        >
          <Clock className="w-3.5 h-3.5 text-teal-700" />
          <span>Ditahan</span>
          {heldOrders.length > 0 && (
            <span className="w-4 h-4 rounded-full bg-[#0D9488] text-white text-[10px] flex items-center justify-center font-bold">
              {heldOrders.length}
            </span>
          )}
        </button>
      </div>

      {/* Main Workspace */}
      <div className="flex-1 flex flex-col lg:flex-row h-[calc(100%-49px)] lg:h-full overflow-hidden">
        <ProductCatalogGrid />
        <CartSidebar
          onOpenCustomerModal={() => setIsCustomerModalOpen(true)}
          onOpenRecipientModal={() => setIsRecipientModalOpen(true)}
          onOpenDiscountModal={() => setIsDiscountModalOpen(true)}
        />
      </div>

      {/* MOBILE STAGED FLOW: Floating Cart Bar on Small Screens */}
      {cart.length > 0 && !isMobileCartOpen && (
        <div className="lg:hidden fixed bottom-18 left-3 right-3 z-30 animate-slide-up">
          <button
            onClick={() => setIsMobileCartOpen(true)}
            className="w-full p-3.5 bg-gradient-to-r from-teal-700 to-[#115E59] text-white rounded-2xl shadow-xl flex items-center justify-between border border-teal-500/40"
          >
            <div className="flex items-center space-x-2.5">
              <div className="w-9 h-9 rounded-xl bg-white/20 flex items-center justify-center text-white font-bold">
                <ShoppingBag className="w-5 h-5" />
              </div>
              <div className="text-left">
                <p className="text-xs font-bold text-teal-100">{totalItemCount} Item di Keranjang</p>
                <p className="text-sm font-black text-white">Rp {grandTotal.toLocaleString('id-ID')}</p>
              </div>
            </div>

            <div className="flex items-center space-x-1.5 text-xs font-black bg-white text-[#0D9488] px-3.5 py-2 rounded-xl shadow-xs">
              <span>Buka Keranjang</span>
              <ArrowRight className="w-3.5 h-3.5" />
            </div>
          </button>
        </div>
      )}

      {/* Mobile Cart Fullsheet Drawer */}
      {isMobileCartOpen && (
        <div className="fixed inset-0 z-50 flex flex-col bg-white lg:hidden animate-fade-in">
          <div className="p-4 border-b border-slate-200 flex items-center justify-between bg-slate-50">
            <div className="flex items-center space-x-2">
              <ShoppingBag className="w-5 h-5 text-[#0D9488]" />
              <h3 className="font-extrabold text-slate-900 text-sm tabular-nums">
                Keranjang Belanja ({totalItemCount} Item)
              </h3>
            </div>
            <button
              onClick={() => setIsMobileCartOpen(false)}
              className="p-1.5 text-slate-400 hover:text-slate-700 rounded-lg"
            >
              <X className="w-5 h-5" />
            </button>
          </div>

          <div className="px-4 py-2.5 border-b border-slate-100 bg-slate-50/70 flex items-center gap-2 overflow-x-auto">
            <button
              type="button"
              onClick={() => setIsCustomerModalOpen(true)}
              className="min-h-[38px] px-3 py-1.5 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 flex items-center gap-1.5 shrink-0"
            >
              <User className="w-3.5 h-3.5 text-[#0D9488]" />
              <span>{customerName}</span>
            </button>
            <button
              type="button"
              onClick={() => setIsDiscountModalOpen(true)}
              className={`min-h-[38px] px-3 py-1.5 rounded-xl border text-xs font-bold flex items-center gap-1.5 shrink-0 ${
                discounts > 0
                  ? 'bg-lime-100 border-lime-300 text-lime-900'
                  : 'bg-white border-slate-200 text-slate-700'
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
              className="min-h-[38px] px-3 py-1.5 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 flex items-center gap-1.5 shrink-0"
            >
              <Clock className="w-3.5 h-3.5 text-amber-600" />
              <span className="tabular-nums">
                Tahan{heldOrders.length > 0 ? ` (${heldOrders.length})` : ''}
              </span>
            </button>
          </div>

          <div className="flex-1 overflow-y-auto p-4 space-y-3">
            {cart.map((item) => (
              <div
                key={item.product_variant_id}
                className="flex items-center justify-between p-3 rounded-2xl border border-slate-200 bg-slate-50"
              >
                <div className="flex-1 min-w-0 pr-2">
                  <h4 className="text-xs font-bold text-slate-900 truncate">{item.product_name}</h4>
                  <p className="text-xs text-slate-500 mt-0.5 tabular-nums">
                    Rp {item.unit_price.toLocaleString('id-ID')} • Subtotal:{' '}
                    <span className="font-bold text-slate-800">
                      Rp {item.subtotal.toLocaleString('id-ID')}
                    </span>
                  </p>
                </div>

                <div className="flex items-center space-x-2">
                  <div className="flex items-center bg-white border border-slate-200 rounded-xl shadow-2xs">
                    <button
                      onClick={() => updateQuantity(item.product_variant_id, -1)}
                      aria-label={`Kurangi jumlah ${item.product_name}`}
                      className="w-9 h-9 flex items-center justify-center text-slate-500"
                    >
                      <Minus className="w-3.5 h-3.5" />
                    </button>
                    <span className="w-8 text-center text-xs font-bold text-slate-900 tabular-nums">
                      {item.quantity}
                    </span>
                    <button
                      onClick={() => updateQuantity(item.product_variant_id, 1)}
                      aria-label={`Tambah jumlah ${item.product_name}`}
                      className="w-9 h-9 flex items-center justify-center text-[#0D9488]"
                    >
                      <Plus className="w-3.5 h-3.5" />
                    </button>
                  </div>

                  <button
                    onClick={() => removeItem(item.product_variant_id)}
                    aria-label={`Hapus ${item.product_name}`}
                    className="w-9 h-9 flex items-center justify-center text-slate-400 hover:text-rose-600"
                  >
                    <Trash2 className="w-4 h-4" />
                  </button>
                </div>
              </div>
            ))}
          </div>

          <div className="p-4 border-t border-slate-200 bg-slate-50 space-y-3">
            <div className="space-y-1 text-xs">
              <div className="flex justify-between text-slate-600">
                <span>Subtotal</span>
                <span className="tabular-nums font-semibold">Rp {subtotal.toLocaleString('id-ID')}</span>
              </div>
              {discounts > 0 && (
                <div className="flex justify-between text-[#0D9488] font-bold">
                  <span>Diskon</span>
                  <span className="tabular-nums">-Rp {discounts.toLocaleString('id-ID')}</span>
                </div>
              )}
              {getEffectiveTaxConfig().taxEnabled && (
                <div className="flex justify-between text-slate-600">
                  <span>
                    {getEffectiveTaxConfig().taxLabel}
                    {getEffectiveTaxConfig().taxInclusive ? ' (Termasuk Harga)' : ''}
                  </span>
                  <span className="tabular-nums font-semibold">Rp {tax.toLocaleString('id-ID')}</span>
                </div>
              )}
              {!isSimpleMode && (getEffectiveTaxConfig().roundingMode > 0 || rounding !== 0) && (
                <div className="flex justify-between items-center text-slate-600">
                  <div className="flex items-center gap-1.5">
                    <span>{getEffectiveTaxConfig().roundingLabel}</span>
                    <button
                      type="button"
                      onClick={() => setDisableRounding(!disableRounding)}
                      className={`px-2 py-0.5 rounded-full text-[10px] font-bold border transition-colors cursor-pointer ${
                        disableRounding
                          ? 'bg-slate-100 text-slate-500 border-slate-300'
                          : 'bg-teal-50 text-[#0F766E] border-teal-200'
                      }`}
                    >
                      {disableRounding ? 'Nonaktif' : 'Aktif'}
                    </button>
                  </div>
                  <span className="tabular-nums">
                    {rounding >= 0 ? '' : '-'}Rp {Math.abs(rounding).toLocaleString('id-ID')}
                  </span>
                </div>
              )}
              <div className="pt-2 border-t border-slate-200 flex justify-between items-baseline">
                <span className="text-sm font-bold text-slate-900">Total Pembayaran</span>
                <span className="text-xl font-black text-[#0D9488] tabular-nums">
                  Rp {grandTotal.toLocaleString('id-ID')}
                </span>
              </div>
            </div>

            <button
              onClick={() => {
                if (recipientMode === 'required' && !recipientName.trim()) {
                  setIsMobileCartOpen(false);
                  setIsRecipientModalOpen(true);
                  return;
                }
                setIsMobileCartOpen(false);
                setIsPaymentModalOpen(true);
              }}
              className="w-full min-h-[48px] py-3.5 bg-[#0D9488] hover:bg-[#0F766E] text-white rounded-xl font-bold text-sm flex items-center justify-center space-x-2 shadow-lg shadow-teal-900/20"
            >
              <CreditCard className="w-4 h-4" />
              <span>{isSimpleMode ? 'Bayar' : 'Lanjut ke Pembayaran'}</span>
            </button>
          </div>
        </div>
      )}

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
