import React, { useState } from 'react';
import {
  MapPin,
  Phone,
  CheckCircle2,
  MessageCircle,
  Clock,
} from 'lucide-react';
import type { PublicStoreProduct } from '../../../services/api/omnichannelService';
import { StorefrontEngineProps } from './types';
import {
  StorefrontHeader,
  StorefrontContainer,
  StorefrontSection,
  StorefrontSearch,
  CategoryNavigation,
  ProductCard,
  EmptyState,
  StorefrontFooter,
  StorefrontCartDrawer,
  MobileStickyCartBar,
  ProductDetailModal,
} from '../storefront-ds';

export const DefaultClassicTemplate: React.FC<StorefrontEngineProps> = ({
  bundle,
  customization,
  selectedCategory,
  onSelectCategory,
  categories,
  searchQuery,
  onSearchChange,
  filteredProducts,
  cart,
  cartCount,
  cartSubtotal,
  isCartOpen,
  onOpenCart,
  onCloseCart,
  onAddToCart,
  onUpdateCartQty,
  onRemoveFromCart,
  checkoutForm,
  orderSuccess,
  onDismissOrderSuccess,
  whatsAppLink,
  formatRupiah,
}) => {
  const [bannerFailed, setBannerFailed] = useState(false);
  const [detailProduct, setDetailProduct] = useState<PublicStoreProduct | null>(null);

  const logoUrl = customization.logo_url || bundle.store.logo_url;
  const bannerUrl = !bannerFailed ? customization.banner_url : null;
  const visibility = customization.section_visibility;

  const hasStoreMeta = Boolean(
    bundle.store.description ||
      bundle.store.address ||
      bundle.store.phone ||
      bundle.settings.min_order_amount > 0
  );

  const handleAddQtyFromDetail = (product: PublicStoreProduct, qty: number) => {
    const existing = cart.find((i) => i.product.product_variant_id === product.product_variant_id);
    if (!existing) {
      onAddToCart(product);
      if (qty > 1) {
        onUpdateCartQty(product.product_variant_id, qty - 1);
      }
    } else {
      onUpdateCartQty(product.product_variant_id, qty);
    }
  };

  return (
    <div className="min-h-screen bg-slate-50 flex flex-col">
      {/* Store Header (Desktop horizontal search + cart; mobile compact) */}
      <StorefrontHeader
        storeName={bundle.store.name}
        tagline={bundle.store.tagline}
        logoUrl={logoUrl}
        sticky={customization.header_style !== 'static'}
        variant="classic"
        cartCount={cartCount}
        onOpenCart={onOpenCart}
        searchSlot={
          visibility.search ? (
            <StorefrontSearch
              value={searchQuery}
              onChange={onSearchChange}
              placeholder="Cari produk, varian, atau SKU..."
            />
          ) : undefined
        }
      />

      <main className={`flex-1 py-5 sm:py-6 ${cartCount > 0 ? 'pb-24 sm:pb-8' : ''}`}>
        <StorefrontContainer className="space-y-5 sm:space-y-6">
          {/* Order Success Banner */}
          {orderSuccess && (
            <div className="bg-emerald-50 border border-emerald-200 rounded-3xl p-5 sm:p-6 space-y-3 shadow-xs">
              <div className="flex items-start gap-3">
                <CheckCircle2 className="w-6 h-6 text-emerald-600 shrink-0 mt-0.5" />
                <div className="space-y-1 flex-1 min-w-0">
                  <h2 className="text-sm sm:text-base font-black text-emerald-950">
                    Pesanan Berhasil Dibuat ({orderSuccess.order.order_number})
                  </h2>
                  <p className="text-xs text-emerald-800 leading-relaxed">
                    Total tagihan{' '}
                    <strong className="tabular-nums">
                      {formatRupiah(orderSuccess.order.grand_total)}
                    </strong>
                    . Stok barang telah direservasi untuk Anda selama{' '}
                    <strong className="tabular-nums">
                      {orderSuccess.reservation_ttl_minutes} menit
                    </strong>{' '}
                    dan sudah masuk ke antrean kasir toko.
                  </p>
                  <div className="pt-2 flex flex-wrap gap-2">
                    {whatsAppLink && (
                      <a
                        href={whatsAppLink}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold"
                      >
                        <MessageCircle className="w-4 h-4" />
                        <span>Konfirmasi via WhatsApp Toko</span>
                      </a>
                    )}
                    <button
                      type="button"
                      onClick={onDismissOrderSuccess}
                      className="px-3.5 py-2 rounded-xl bg-white border border-emerald-200 text-emerald-800 text-xs font-bold cursor-pointer"
                    >
                      Tutup
                    </button>
                  </div>
                </div>
              </div>
            </div>
          )}

          {/* Hero Banner (only when tenant has banner_url) + Store Info + Category & Mobile Search */}
          {(bannerUrl || (visibility.store_info && hasStoreMeta) || visibility.categories || visibility.search) && (
            <StorefrontSection className="bg-white rounded-3xl border border-slate-200 overflow-hidden shadow-2xs">
              {bannerUrl && (
                <div className="w-full max-h-56 sm:max-h-64 bg-slate-100 overflow-hidden border-b border-slate-100">
                  <img
                    src={bannerUrl}
                    alt={`Banner ${bundle.store.name}`}
                    onError={() => setBannerFailed(true)}
                    className="w-full h-full object-cover"
                  />
                </div>
              )}

              <div className="p-4 sm:p-5 space-y-3.5">
                {visibility.store_info && hasStoreMeta && (
                  <div className="space-y-2">
                    {bundle.store.description && (
                      <p className="text-xs sm:text-sm text-slate-600 leading-relaxed">
                        {bundle.store.description}
                      </p>
                    )}
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-slate-500">
                      {bundle.store.address && (
                        <span className="inline-flex items-center gap-1.5">
                          <MapPin className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                          <span>{bundle.store.address}</span>
                        </span>
                      )}
                      {bundle.store.phone && (
                        <span className="inline-flex items-center gap-1.5 tabular-nums">
                          <Phone className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                          <span>{bundle.store.phone}</span>
                        </span>
                      )}
                      {bundle.settings.min_order_amount > 0 && (
                        <span className="inline-flex items-center gap-1.5 text-amber-700 font-semibold tabular-nums">
                          <Clock className="w-3.5 h-3.5 shrink-0" />
                          <span>Min. belanja {formatRupiah(bundle.settings.min_order_amount)}</span>
                        </span>
                      )}
                    </div>
                  </div>
                )}

                {(visibility.categories || visibility.search) && (
                  <div
                    className={`flex flex-col gap-3 ${
                      visibility.store_info && hasStoreMeta ? 'pt-3 border-t border-slate-100' : ''
                    }`}
                  >
                    {visibility.search && (
                      <div className="md:hidden">
                        <StorefrontSearch
                          value={searchQuery}
                          onChange={onSearchChange}
                          placeholder="Cari produk..."
                        />
                      </div>
                    )}

                    {visibility.categories && (
                      <div className="flex items-center justify-between gap-3">
                        <div className="min-w-0 flex-1">
                          <CategoryNavigation
                            categories={categories}
                            selectedCategory={selectedCategory}
                            onSelectCategory={onSelectCategory}
                            variant="pill"
                          />
                        </div>
                        <span className="hidden sm:inline-block text-[11px] font-semibold text-slate-400 tabular-nums shrink-0">
                          {filteredProducts.length} produk
                        </span>
                      </div>
                    )}
                  </div>
                )}
              </div>
            </StorefrontSection>
          )}

          {/* Product Catalog Grid */}
          <StorefrontSection>
            {filteredProducts.length === 0 ? (
              <EmptyState
                actionLabel={searchQuery || selectedCategory !== 'Semua' ? 'Reset Filter' : undefined}
                onAction={() => {
                  onSearchChange('');
                  onSelectCategory('Semua');
                }}
              />
            ) : (
              <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3 sm:gap-4">
                {filteredProducts.map((product) => {
                  const inCart = cart.find(
                    (i) => i.product.product_variant_id === product.product_variant_id
                  );
                  return (
                    <ProductCard
                      key={product.product_variant_id}
                      product={product}
                      cartQuantity={inCart?.quantity || 0}
                      onAddToCart={onAddToCart}
                      onUpdateCartQty={onUpdateCartQty}
                      onViewDetail={setDetailProduct}
                      formatRupiah={formatRupiah}
                      cardStyle={customization.product_card_style}
                      compactActionLabel
                    />
                  );
                })}
              </div>
            )}
          </StorefrontSection>
        </StorefrontContainer>
      </main>

      {visibility.footer && (
        <StorefrontFooter
          storeName={bundle.store.name}
          tagline={bundle.store.tagline}
          address={bundle.store.address}
          phone={bundle.store.phone}
          footerStyle={customization.footer_style}
        />
      )}

      {/* Mobile Sticky Cart Bar */}
      <MobileStickyCartBar
        cartCount={cartCount}
        cartSubtotal={cartSubtotal}
        isCartOpen={isCartOpen}
        onOpenCart={onOpenCart}
        formatRupiah={formatRupiah}
      />

      {/* Product Quick-View Modal */}
      <ProductDetailModal
        product={detailProduct}
        cartQuantity={
          detailProduct
            ? cart.find((i) => i.product.product_variant_id === detailProduct.product_variant_id)
                ?.quantity || 0
            : 0
        }
        onClose={() => setDetailProduct(null)}
        onAddQtyToCart={handleAddQtyFromDetail}
        formatRupiah={formatRupiah}
      />

      {/* Shared Cart Drawer & Checkout Form */}
      <StorefrontCartDrawer
        isOpen={isCartOpen}
        onClose={onCloseCart}
        bundle={bundle}
        cart={cart}
        cartCount={cartCount}
        cartSubtotal={cartSubtotal}
        onUpdateCartQty={onUpdateCartQty}
        onRemoveFromCart={onRemoveFromCart}
        checkoutForm={checkoutForm}
        formatRupiah={formatRupiah}
        variant="classic"
      />
    </div>
  );
};
