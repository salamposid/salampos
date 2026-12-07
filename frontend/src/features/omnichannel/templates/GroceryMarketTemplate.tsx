import React, { useState } from 'react';
import {
  CheckCircle2,
  Clock,
  MapPin,
  MessageCircle,
  Phone,
} from 'lucide-react';
import type { PublicStoreProduct } from '../../../services/api/omnichannelService';
import type { StorefrontEngineProps } from './types';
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

export const GroceryMarketTemplate: React.FC<StorefrontEngineProps> = ({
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
  const visibility = customization.section_visibility as Record<string, boolean>;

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
      {/* Compact Header with Desktop Search & Cart */}
      <StorefrontHeader
        storeName={bundle.store.name}
        tagline={bundle.store.tagline}
        logoUrl={logoUrl}
        sticky={customization.header_style !== 'static'}
        variant="classic"
        cartCount={cartCount}
        onOpenCart={onOpenCart}
        searchSlot={
          visibility.search !== false ? (
            <StorefrontSearch
              value={searchQuery}
              onChange={onSearchChange}
              placeholder="Cari sembako, minuman, atau SKU..."
            />
          ) : undefined
        }
      />

      {/* Compact Sticky Category & Mobile Search Utility Bar */}
      {(visibility.categories !== false || visibility.search !== false) && (
        <div className="bg-white border-b border-slate-200 sticky top-[69px] sm:top-[73px] z-20 shadow-2xs">
          <StorefrontContainer className="py-2 space-y-2">
            {visibility.search !== false && (
              <div className="md:hidden">
                <StorefrontSearch
                  value={searchQuery}
                  onChange={onSearchChange}
                  placeholder="Cari produk kebutuhan harian..."
                />
              </div>
            )}

            {visibility.categories !== false && (
              <div className="flex items-center justify-between gap-3">
                <div className="min-w-0 flex-1">
                  <CategoryNavigation
                    categories={categories}
                    selectedCategory={selectedCategory}
                    onSelectCategory={onSelectCategory}
                    variant="pill"
                  />
                </div>
                <span className="hidden sm:inline-block text-[11px] font-bold text-slate-500 tabular-nums shrink-0">
                  {filteredProducts.length} produk
                </span>
              </div>
            )}
          </StorefrontContainer>
        </div>
      )}

      <main className={`flex-1 py-4 sm:py-5 ${cartCount > 0 ? 'pb-24 sm:pb-8' : ''}`}>
        <StorefrontContainer className="space-y-4">
          {/* Order Success Banner */}
          {orderSuccess && (
            <div className="bg-emerald-50 border border-emerald-200 rounded-2xl p-4 sm:p-5 shadow-xs">
              <div className="flex items-start gap-3">
                <CheckCircle2 className="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" />
                <div className="space-y-1 flex-1 min-w-0">
                  <h2 className="text-sm font-black text-emerald-950">
                    Pesanan Berhasil Dibuat ({orderSuccess.order.order_number})
                  </h2>
                  <p className="text-xs text-emerald-800 leading-relaxed">
                    Total{' '}
                    <strong className="tabular-nums">
                      {formatRupiah(orderSuccess.order.grand_total)}
                    </strong>
                    . Stok direservasi selama{' '}
                    <strong className="tabular-nums">
                      {orderSuccess.reservation_ttl_minutes} menit
                    </strong>
                    .
                  </p>
                  <div className="pt-1.5 flex flex-wrap gap-2">
                    {whatsAppLink && (
                      <a
                        href={whatsAppLink}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold"
                      >
                        <MessageCircle className="w-3.5 h-3.5" />
                        <span>Konfirmasi WhatsApp</span>
                      </a>
                    )}
                    <button
                      type="button"
                      onClick={onDismissOrderSuccess}
                      className="px-3.5 py-1.5 rounded-xl bg-white border border-emerald-200 text-emerald-800 text-xs font-bold cursor-pointer"
                    >
                      Tutup
                    </button>
                  </div>
                </div>
              </div>
            </div>
          )}

          {/* Compact Store Identity & Optional Capped Banner */}
          {(bannerUrl || (visibility.store_info !== false && hasStoreMeta)) && (
            <StorefrontSection className="bg-white rounded-2xl border border-slate-200 overflow-hidden shadow-2xs">
              {bannerUrl && (
                <div className="w-full max-h-32 sm:max-h-40 bg-slate-100 overflow-hidden border-b border-slate-100">
                  <img
                    src={bannerUrl}
                    alt={`Banner ${bundle.store.name}`}
                    onError={() => setBannerFailed(true)}
                    className="w-full h-full object-cover"
                  />
                </div>
              )}

              {visibility.store_info !== false && hasStoreMeta && (
                <div className="px-4 py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
                  {bundle.store.description && (
                    <p className="text-slate-600 line-clamp-2 max-w-2xl">
                      {bundle.store.description}
                    </p>
                  )}
                  <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-slate-500 shrink-0">
                    {bundle.store.address && (
                      <span className="inline-flex items-center gap-1">
                        <MapPin className="w-3 h-3 text-slate-400 shrink-0" />
                        <span>{bundle.store.address}</span>
                      </span>
                    )}
                    {bundle.store.phone && (
                      <span className="inline-flex items-center gap-1 tabular-nums">
                        <Phone className="w-3 h-3 text-slate-400 shrink-0" />
                        <span>{bundle.store.phone}</span>
                      </span>
                    )}
                    {bundle.settings.min_order_amount > 0 && (
                      <span className="inline-flex items-center gap-1 text-amber-700 font-bold tabular-nums">
                        <Clock className="w-3 h-3 shrink-0" />
                        <span>Min. {formatRupiah(bundle.settings.min_order_amount)}</span>
                      </span>
                    )}
                  </div>
                </div>
              )}
            </StorefrontSection>
          )}

          {/* Dense Grocery Catalog Grid */}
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
              <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-5 gap-2.5 sm:gap-3">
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
                      variant="grocery"
                      compactActionLabel
                    />
                  );
                })}
              </div>
            )}
          </StorefrontSection>
        </StorefrontContainer>
      </main>

      {visibility.footer !== false && (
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

      {/* Product Detail Modal */}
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
