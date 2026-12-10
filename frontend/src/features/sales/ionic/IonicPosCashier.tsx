import React, { useEffect, useMemo, useState } from 'react';
import {
  IonButton,
  IonChip,
  IonIcon,
  IonItem,
  IonLabel,
  IonList,
  IonSearchbar,
  IonSegment,
  IonSegmentButton,
  IonSpinner,
} from '@ionic/react';
import {
  addOutline,
  alertCircleOutline,
  arrowForwardOutline,
  bagHandleOutline,
  checkmarkCircleOutline,
  personOutline,
  pricetagOutline,
  refreshOutline,
  timeOutline,
} from 'ionicons/icons';
import { useDeviceMode } from '../../../hooks/useDeviceMode';
import { useExperience } from '../../../hooks/useExperience';
import { usePosStore } from '../../../stores/usePosStore';
import { getCachedStoreSettings } from '../../../services/api/storeSettingsService';
import { crmService } from '../../../services/api/crmService';
import { usePosCatalog } from '../hooks/usePosCatalog';
import { IonicPosCartSheet } from './IonicPosCartSheet';
import { CartSidebar } from '../CartSidebar';
import { CustomerSelectModal } from '../CustomerSelectModal';
import { RecipientSelectModal } from '../RecipientSelectModal';
import { DiscountModal } from '../DiscountModal';
import { HeldOrdersModal } from '../HeldOrdersModal';
import { TableSelectModal } from '../TableSelectModal';

/**
 * Presentation Layer Kasir POS berbasis komponen Ionic asli
 * khusus untuk perangkat Mobile (< 768px) dan Tablet (768px–1023px).
 * Seluruh business logic tetap menggunakan usePosStore, usePosCatalog, dan service yang ada.
 */
export const IonicPosCashier: React.FC = () => {
  const { isMobile } = useDeviceMode();
  const { mode: experienceMode, hasFeature } = useExperience();
  const isSimpleMode = experienceMode === 'simple';
  const canFnbTables = hasFeature('pos.fnb_tables');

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

  const {
    categories,
    filteredProducts,
    selectedCategory,
    setSelectedCategory,
    searchQuery,
    setSearchQuery,
    scanNotification,
    stockWarning,
    setStockWarning,
    allowNegativeStock,
    isLoading,
    isSyncing,
    errorMessage,
    loadProducts,
    handleBarcodeLookup,
    handleAddProduct,
  } = usePosCatalog();

  const [isCustomerModalOpen, setIsCustomerModalOpen] = useState(false);
  const [isRecipientModalOpen, setIsRecipientModalOpen] = useState(false);
  const [isDiscountModalOpen, setIsDiscountModalOpen] = useState(false);
  const [isMobileCartOpen, setIsMobileCartOpen] = useState(false);
  const [, setSettingsTick] = useState(0);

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

  useEffect(() => {
    let active = true;
    crmService
      .getSettings()
      .then((remote) => {
        if (!active || !remote) return;
        try {
          localStorage.setItem('salampos_crm_settings', JSON.stringify(remote));
        } catch {
          // ignore
        }
        if (remote.recipientMode) {
          setRecipientMode(remote.recipientMode);
        }
      })
      .catch(() => {});
    return () => {
      active = false;
    };
  }, [setRecipientMode]);

  const cartQtyByVariant = useMemo(() => {
    const map = new Map<number, number>();
    for (const item of cart) {
      map.set(item.product_variant_id, (map.get(item.product_variant_id) || 0) + item.quantity);
    }
    return map;
  }, [cart]);

  const discounts = getTotalDiscounts();
  const grandTotal = getGrandTotal();
  const totalItemCount = cart.reduce((a, b) => a + b.quantity, 0);

  return (
    <div className="flex-1 flex flex-col md:flex-row h-full bg-[#f8fafc] overflow-hidden relative">
      {/* Katalog Area (HP: full width compact list | Tablet: left pane 2-col workspace) */}
      <div className="flex-1 min-w-0 flex flex-col h-full overflow-hidden">
        {/* Search & Quick Filter Bar */}
        <div className="bg-white border-b border-slate-200 px-2.5 pt-2 pb-1.5 shrink-0 space-y-1.5">
          <div className="flex items-center gap-1.5">
            <div className="flex-1 min-w-0">
              <IonSearchbar
                value={searchQuery}
                debounce={0}
                placeholder="Cari produk atau scan barcode..."
                onIonInput={(e) => setSearchQuery(String(e.detail.value ?? ''))}
                onKeyDown={(e) => {
                  if (e.key === 'Enter') {
                    e.preventDefault();
                    void handleBarcodeLookup();
                  }
                }}
                className="p-0"
              />
            </div>
            <IonButton
              fill="clear"
              color="primary"
              onClick={() => void loadProducts(true)}
              aria-label="Segarkan katalog"
              className="shrink-0"
            >
              {isLoading || isSyncing ? (
                <IonSpinner name="crescent" className="w-5 h-5" />
              ) : (
                <IonIcon slot="icon-only" icon={refreshOutline} />
              )}
            </IonButton>
          </div>

          {/* Category Segment */}
          {categories.length > 1 && (
            <IonSegment
              scrollable
              value={selectedCategory}
              onIonChange={(e) => {
                if (e.detail.value) {
                  setSelectedCategory(String(e.detail.value));
                }
              }}
            >
              {categories.map((cat) => (
                <IonSegmentButton key={cat} value={cat}>
                  <IonLabel className="text-xs font-bold capitalize">{cat}</IonLabel>
                </IonSegmentButton>
              ))}
            </IonSegment>
          )}

          {/* Mobile Quick Chips (Pelanggan, Diskon, Ditahan) */}
          {isMobile && (
            <div className="flex items-center gap-1.5 overflow-x-auto pb-0.5">
              <IonChip
                outline
                color="primary"
                onClick={() => setIsCustomerModalOpen(true)}
                className="m-0 h-8 text-xs font-bold shrink-0"
              >
                <IonIcon icon={personOutline} />
                <IonLabel className="max-w-[115px] truncate">{customerName}</IonLabel>
              </IonChip>

              <IonChip
                outline={discounts <= 0}
                color="primary"
                onClick={() => setIsDiscountModalOpen(true)}
                className="m-0 h-8 text-xs font-bold shrink-0"
              >
                <IonIcon icon={pricetagOutline} />
                <IonLabel className="tabular-nums">
                  {discounts > 0 ? `-Rp ${discounts.toLocaleString('id-ID')}` : 'Diskon'}
                </IonLabel>
              </IonChip>

              <IonChip
                outline
                color="medium"
                onClick={() => setIsHeldOrdersModalOpen(true)}
                className="m-0 h-8 text-xs font-bold shrink-0"
              >
                <IonIcon icon={timeOutline} />
                <IonLabel className="tabular-nums">
                  Ditahan{heldOrders.length > 0 ? ` (${heldOrders.length})` : ''}
                </IonLabel>
              </IonChip>
            </div>
          )}

          {/* Feedback Banners */}
          {scanNotification && (
            <div className="text-xs font-semibold text-teal-800 bg-teal-50 border border-teal-200 px-3 py-1.5 rounded-xl flex items-center gap-1.5">
              <IonIcon icon={checkmarkCircleOutline} className="text-[#0F766E] shrink-0" />
              <span className="truncate">{scanNotification}</span>
            </div>
          )}
          {stockWarning && (
            <div
              role="alert"
              className="text-xs font-semibold text-amber-900 bg-amber-50 border border-amber-200 px-3 py-1.5 rounded-xl flex items-center justify-between gap-2"
            >
              <div className="flex items-center gap-1.5 min-w-0">
                <IonIcon icon={alertCircleOutline} className="text-amber-600 shrink-0" />
                <span className="truncate">{stockWarning}</span>
              </div>
              <button
                type="button"
                onClick={() => setStockWarning(null)}
                className="text-[11px] font-bold text-amber-700 shrink-0"
              >
                Tutup
              </button>
            </div>
          )}
        </div>

        {/* Scrollable Product Catalog */}
        <div
          className={`flex-1 overflow-y-auto ${
            isMobile && cart.length > 0 ? 'pb-24' : 'pb-4'
          }`}
        >
          {isLoading ? (
            <div className="h-56 flex flex-col items-center justify-center text-slate-500 gap-2">
              <IonSpinner name="crescent" color="primary" />
              <p className="text-xs font-semibold">Memuat katalog produk...</p>
            </div>
          ) : errorMessage ? (
            <div className="m-4 p-5 bg-rose-50 border border-rose-200 rounded-2xl text-center space-y-3">
              <p className="text-xs font-bold text-rose-700">{errorMessage}</p>
              <IonButton size="small" color="primary" onClick={() => void loadProducts(true)}>
                Muat Ulang
              </IonButton>
            </div>
          ) : filteredProducts.length === 0 ? (
            <div className="py-12 px-4 text-center text-slate-500">
              <p className="text-sm font-bold text-slate-700">
                {searchQuery
                  ? `Tidak ada produk cocok dengan "${searchQuery}".`
                  : 'Belum ada produk aktif di katalog.'}
              </p>
            </div>
          ) : isMobile ? (
            /* HP: Compact Product List (IonList) */
            <IonList lines="full" className="bg-white">
              {filteredProducts.map((product) => {
                const stock = Number(product.stock_available);
                const isLowStock = stock <= 10 && stock > 0;
                const isOutOfStock = stock <= 0;
                const inCartQty = cartQtyByVariant.get(product.product_variant_id) || 0;

                return (
                  <IonItem
                    key={product.product_variant_id}
                    button
                    detail={false}
                    onClick={() => handleAddProduct(product)}
                    className={isOutOfStock && !allowNegativeStock ? 'opacity-60' : ''}
                  >
                    <IonLabel className="py-1.5">
                      <div className="flex items-center gap-1.5">
                        <h3 className="text-[13px] font-bold text-slate-900 truncate">
                          {product.product_name}
                        </h3>
                        {inCartQty > 0 && (
                          <span className="px-1.5 py-0.5 rounded-full bg-[#0D9488] text-white text-[10px] font-extrabold tabular-nums shrink-0">
                            {inCartQty}x
                          </span>
                        )}
                      </div>
                      <div className="flex items-center gap-2 mt-0.5 text-[11px] text-slate-500">
                        <span className="font-extrabold text-[#0F766E] tabular-nums">
                          Rp {Number(product.price).toLocaleString('id-ID')} /{' '}
                          {product.unit_symbol || 'Pcs'}
                        </span>
                        <span>•</span>
                        <span
                          className={`font-bold tabular-nums ${
                            isOutOfStock
                              ? 'text-rose-600'
                              : isLowStock
                              ? 'text-amber-700'
                              : 'text-slate-500'
                          }`}
                        >
                          {isOutOfStock
                            ? 'Habis'
                            : `Stok ${Number(stock).toLocaleString('id-ID')}`}
                        </span>
                      </div>
                    </IonLabel>

                    <div
                      slot="end"
                      className="w-10 h-10 rounded-xl bg-teal-50 text-[#0D9488] flex items-center justify-center shrink-0"
                    >
                      <IonIcon icon={addOutline} className="text-xl" />
                    </div>
                  </IonItem>
                );
              })}
            </IonList>
          ) : (
            /* TABLET: Compact 2/3-Column Touch Product Grid */
            <div className="p-3 grid grid-cols-2 lg:grid-cols-3 gap-2.5">
              {filteredProducts.map((product) => {
                const stock = Number(product.stock_available);
                const isLowStock = stock <= 10 && stock > 0;
                const isOutOfStock = stock <= 0;
                const inCartQty = cartQtyByVariant.get(product.product_variant_id) || 0;

                return (
                  <button
                    key={product.product_variant_id}
                    type="button"
                    onClick={() => handleAddProduct(product)}
                    className={`bg-white border border-slate-200 rounded-2xl p-3 flex flex-col justify-between text-left active:scale-[0.98] transition-all cursor-pointer min-h-[104px] ${
                      isOutOfStock && !allowNegativeStock
                        ? 'opacity-60 hover:border-rose-300'
                        : 'hover:border-[#0D9488] shadow-2xs'
                    }`}
                  >
                    <div>
                      <div className="flex items-center justify-between gap-1 mb-1.5">
                        <span className="text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 truncate max-w-[60%]">
                          {product.category || 'Umum'}
                        </span>
                        <span
                          className={`text-[10px] font-bold px-1.5 py-0.5 rounded tabular-nums shrink-0 ${
                            isOutOfStock
                              ? 'bg-rose-100 text-rose-800'
                              : isLowStock
                              ? 'bg-amber-50 text-amber-800'
                              : 'bg-teal-50 text-[#0F766E]'
                          }`}
                        >
                          {isOutOfStock ? 'Habis' : `Stok: ${Number(stock).toLocaleString('id-ID')}`}
                        </span>
                      </div>

                      <h4 className="text-xs font-bold text-slate-900 line-clamp-2 leading-snug">
                        {product.product_name}
                      </h4>
                      {!isSimpleMode && (
                        <p className="text-[10px] font-mono text-slate-400 mt-0.5 truncate">
                          {product.sku}
                        </p>
                      )}
                    </div>

                    <div className="mt-2.5 pt-2 border-t border-slate-100 flex items-center justify-between gap-1">
                      <div className="min-w-0">
                        <span className="text-[13px] font-extrabold text-[#0F766E] tabular-nums">
                          Rp {Number(product.price).toLocaleString('id-ID')}
                        </span>
                        <span className="text-[10px] text-slate-500 ml-1">
                          /{product.unit_symbol || 'Pcs'}
                        </span>
                      </div>
                      <div className="flex items-center gap-1 shrink-0">
                        {inCartQty > 0 && (
                          <span className="px-1.5 py-0.5 rounded-full bg-[#0D9488] text-white text-[10px] font-extrabold tabular-nums">
                            {inCartQty}
                          </span>
                        )}
                        <div className="w-7 h-7 rounded-lg bg-teal-50 text-[#0F766E] flex items-center justify-center">
                          <IonIcon icon={addOutline} />
                        </div>
                      </div>
                    </div>
                  </button>
                );
              })}
            </div>
          )}
        </div>
      </div>

      {/* TABLET: Keranjang Persisten di Sisi Kanan (memakai CartSidebar existing) */}
      {!isMobile && (
        <CartSidebar
          onOpenCustomerModal={() => setIsCustomerModalOpen(true)}
          onOpenRecipientModal={() => setIsRecipientModalOpen(true)}
          onOpenDiscountModal={() => setIsDiscountModalOpen(true)}
        />
      )}

      {/* HP: Sticky Bottom Checkout Bar */}
      {isMobile && cart.length > 0 && !isMobileCartOpen && (
        <div className="fixed bottom-3 left-3 right-3 z-30 pb-[env(safe-area-inset-bottom,0px)]">
          <button
            type="button"
            onClick={() => setIsMobileCartOpen(true)}
            className="w-full min-h-[56px] px-3.5 py-2.5 bg-gradient-to-r from-[#0D9488] to-[#115E59] text-white rounded-2xl shadow-xl shadow-teal-900/25 flex items-center justify-between border border-teal-400/30 active:scale-[0.99] transition-transform"
          >
            <div className="flex items-center gap-2.5">
              <div className="w-9 h-9 rounded-xl bg-white/20 flex items-center justify-center">
                <IonIcon icon={bagHandleOutline} className="text-xl text-white" />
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

            <div className="flex items-center gap-1.5 text-xs font-black bg-white text-[#0D9488] px-3.5 py-2 rounded-xl shadow-2xs">
              <span>Keranjang</span>
              <IonIcon icon={arrowForwardOutline} />
            </div>
          </button>
        </div>
      )}

      {/* HP: Keranjang Bottom Sheet (IonModal breakpoints) */}
      {isMobile && (
        <IonicPosCartSheet
          isOpen={isMobileCartOpen}
          onDismiss={() => setIsMobileCartOpen(false)}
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
      )}

      {/* Auxiliary POS Modals (shared 100% with Desktop) */}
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
            // ignore offline fallback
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
