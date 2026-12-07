import React, { useState } from 'react';
import {
  CheckCircle2,
  Clock,
  MapPin,
  MessageCircle,
  Phone,
} from 'lucide-react';
import type { PublicStoreProduct } from '../../../services/api/omnichannelService';
import { StorefrontEngineProps } from './types';
import {
  StorefrontHeader,
  StorefrontContainer,
  StorefrontSearch,
  CategoryNavigation,
  ProductCard,
  EmptyState,
  StorefrontFooter,
  StorefrontCartDrawer,
  MobileStickyCartBar,
  ProductDetailModal,
} from '../storefront-ds';

export const ModernMinimalistTemplate: React.FC<StorefrontEngineProps> = ({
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

  const accentColor = customization.secondary_color || '#0D9488';
  const logoUrl = customization.logo_url || bundle.store.logo_url;
  const bannerUrl = !bannerFailed ? customization.banner_url : null;
  const visibility = customization.section_visibility as Record<string, boolean>;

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
    <div className="min-h-screen bg-white text-slate-900 flex flex-col">
      {/* Minimalist Hairline Header */}
      <StorefrontHeader
        storeName={bundle.store.name}
        tagline={bundle.store.tagline}
        logoUrl={logoUrl}
        sticky={customization.header_style !== 'static'}
        variant="minimal"
        cartCount={cartCount}
        onOpenCart={onOpenCart}
        cartLabel="Tas"
      />

      <main className="flex-1 py-6 sm:py-8">
        <StorefrontContainer className="space-y-8 sm:px-8">
        {/* Order Success Banner */}
        {orderSuccess && (
          <div className="border border-emerald-200 bg-emerald-50/70 p-6 space-y-3 rounded-xl">
            <div className="flex items-start gap-3">
              <CheckCircle2 className="h-5 w-5 text-emerald-600 shrink-0 mt-0.5" />
              <div className="flex-1 space-y-1.5">
                <h2 className="text-sm font-extrabold text-emerald-950">
                  Pesanan Berhasil Dibuat ({orderSuccess.order.order_number})
                </h2>
                <p className="text-xs text-emerald-800 leading-relaxed">
                  Total tagihan{' '}
                  <strong className="tabular-nums">
                    {formatRupiah(orderSuccess.order.grand_total)}
                  </strong>
                  . Stok direservasi selama{' '}
                  <strong className="tabular-nums">{orderSuccess.reservation_ttl_minutes} menit</strong>.
                </p>
                <div className="flex flex-wrap gap-2 pt-1">
                  {whatsAppLink && (
                    <a
                      href={whatsAppLink}
                      target="_blank"
                      rel="noreferrer"
                      className="inline-flex items-center gap-1.5 rounded-full bg-emerald-600 px-4 py-1.5 text-xs font-bold text-white hover:bg-emerald-700"
                    >
                      <MessageCircle className="h-3.5 w-3.5" />
                      <span>Konfirmasi via WhatsApp</span>
                    </a>
                  )}
                  <button
                    type="button"
                    onClick={onDismissOrderSuccess}
                    className="rounded-full border border-emerald-300 bg-white px-4 py-1.5 text-xs font-bold text-emerald-800 cursor-pointer"
                  >
                    Tutup
                  </button>
                </div>
              </div>
            </div>
          </div>
        )}

        {/* Editorial Banner / Store Intro */}
        {visibility.hero_banner !== false && (
          <section className="border-b border-slate-200 pb-8">
            {bannerUrl && (
              <div className="mb-6 aspect-[21/7] w-full overflow-hidden rounded-xl border border-slate-200 bg-slate-100">
                <img
                  src={bannerUrl}
                  alt={bundle.store.name}
                  onError={() => setBannerFailed(true)}
                  className="h-full w-full object-cover"
                />
              </div>
            )}

            {visibility.store_info !== false && (
              <div className="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
                <div className="max-w-2xl space-y-2">
                  <p
                    className="text-[11px] font-bold uppercase tracking-widest"
                    style={{ color: accentColor }}
                  >
                    Etalase Resmi
                  </p>
                  {bundle.store.description && (
                    <p className="text-sm leading-relaxed text-slate-600 sm:text-base">
                      {bundle.store.description}
                    </p>
                  )}
                </div>

                <div className="flex flex-wrap items-center gap-4 text-xs text-slate-500">
                  {bundle.store.address && (
                    <span className="inline-flex items-center gap-1.5">
                      <MapPin className="h-3.5 w-3.5 text-slate-400" />
                      <span>{bundle.store.address}</span>
                    </span>
                  )}
                  {bundle.store.phone && (
                    <span className="inline-flex items-center gap-1.5 tabular-nums">
                      <Phone className="h-3.5 w-3.5 text-slate-400" />
                      <span>{bundle.store.phone}</span>
                    </span>
                  )}
                  {bundle.settings.min_order_amount > 0 && (
                    <span className="inline-flex items-center gap-1.5 font-semibold text-amber-700 tabular-nums">
                      <Clock className="h-3.5 w-3.5" />
                      <span>Min. {formatRupiah(bundle.settings.min_order_amount)}</span>
                    </span>
                  )}
                </div>
              </div>
            )}
          </section>
        )}

        {/* Minimalist Category & Search Bar */}
        {(visibility.categories !== false || visibility.search !== false) && (
          <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            {visibility.categories !== false && (
              <div className="min-w-0 flex-1 border-b border-slate-200 sm:border-b-0">
                <CategoryNavigation
                  categories={categories}
                  selectedCategory={selectedCategory}
                  onSelectCategory={onSelectCategory}
                  variant="underline"
                />
              </div>
            )}

            {visibility.search !== false && (
              <div className="w-full sm:w-64 shrink-0">
                <StorefrontSearch
                  value={searchQuery}
                  onChange={onSearchChange}
                  placeholder="Cari produk atau SKU..."
                />
              </div>
            )}
          </div>
        )}

        {/* Product Gallery Grid */}
        {filteredProducts.length === 0 ? (
          <EmptyState
            actionLabel={searchQuery || selectedCategory !== 'Semua' ? 'Reset Filter' : undefined}
            onAction={() => {
              onSearchChange('');
              onSelectCategory('Semua');
            }}
          />
        ) : (
          <div className="grid grid-cols-2 gap-3.5 sm:gap-5 sm:grid-cols-3 lg:grid-cols-4">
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

      <MobileStickyCartBar
        cartCount={cartCount}
        cartSubtotal={cartSubtotal}
        isCartOpen={isCartOpen}
        onOpenCart={onOpenCart}
        formatRupiah={formatRupiah}
        buttonLabel="Lihat Tas"
      />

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
        variant="minimal"
        title="Tas Belanja & Checkout"
      />
    </div>
  );
};
