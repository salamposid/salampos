import React, { useState } from 'react';
import {
  ArrowDownRight,
  CheckCircle2,
  Clock,
  MapPin,
  MessageCircle,
  Phone,
  Sparkles,
} from 'lucide-react';
import type { PublicStoreProduct } from '../../../services/api/omnichannelService';
import type { StorefrontEngineProps } from './types';
import {
  StorefrontHeader,
  StorefrontContainer,
  StorefrontSection,
  StorefrontHeading,
  StorefrontText,
  StorefrontSearch,
  CategoryNavigation,
  ProductCard,
  EmptyState,
  StorefrontCartDrawer,
  MobileStickyCartBar,
  ProductDetailModal,
} from '../storefront-ds';

export const ModernCommerceTemplate: React.FC<StorefrontEngineProps> = ({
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
      {/* Expressive Brand-First Header */}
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
              placeholder="Cari produk pilihan..."
            />
          ) : undefined
        }
      />

      <main className={`flex-1 py-5 sm:py-7 ${cartCount > 0 ? 'pb-24 sm:pb-10' : ''}`}>
        <StorefrontContainer className="space-y-6 sm:space-y-8">
          {/* Order Success Banner */}
          {orderSuccess && (
            <div className="bg-emerald-50 border border-emerald-200 rounded-3xl p-5 sm:p-6 shadow-xs">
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
                    </strong>
                    .
                  </p>
                  <div className="pt-2 flex flex-wrap gap-2">
                    {whatsAppLink && (
                      <a
                        href={whatsAppLink}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-1.5 px-4 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold"
                      >
                        <MessageCircle className="w-4 h-4" />
                        <span>Konfirmasi via WhatsApp</span>
                      </a>
                    )}
                    <button
                      type="button"
                      onClick={onDismissOrderSuccess}
                      className="px-4 py-2 rounded-full bg-white border border-emerald-200 text-emerald-800 text-xs font-bold cursor-pointer"
                    >
                      Tutup
                    </button>
                  </div>
                </div>
              </div>
            </div>
          )}

          {/* Expressive Hero Section */}
          {visibility.hero_banner !== false && (bannerUrl || bundle.store.tagline || bundle.store.description) && (
            <StorefrontSection>
              {bannerUrl ? (
                <div className="relative rounded-3xl overflow-hidden shadow-md border border-slate-200/80 bg-slate-900 min-h-[210px] sm:min-h-[280px] flex items-end">
                  <img
                    src={bannerUrl}
                    alt={`Banner ${bundle.store.name}`}
                    onError={() => setBannerFailed(true)}
                    className="absolute inset-0 w-full h-full object-cover"
                  />
                  <div className="absolute inset-0 bg-gradient-to-t from-slate-950/85 via-slate-950/40 to-transparent" />
                  <div className="relative z-10 w-full p-5 sm:p-8 flex flex-col sm:flex-row sm:items-end justify-between gap-4 text-white">
                    <div className="space-y-1.5 max-w-2xl">
                      <span
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider"
                        style={{
                          backgroundColor: 'var(--sf-primary)',
                          color: 'var(--sf-on-primary)',
                        }}
                      >
                        <Sparkles className="w-3 h-3" />
                        <span>{bundle.store.name}</span>
                      </span>
                      {bundle.store.tagline && (
                        <h2 className="text-lg sm:text-2xl font-black tracking-tight leading-snug text-white">
                          {bundle.store.tagline}
                        </h2>
                      )}
                      {bundle.store.description && (
                        <p className="text-xs sm:text-sm text-slate-200 leading-relaxed line-clamp-2">
                          {bundle.store.description}
                        </p>
                      )}
                    </div>
                    <a
                      href="#mc-catalog"
                      className="inline-flex items-center justify-center gap-1.5 px-5 py-2.5 rounded-full text-xs font-extrabold shadow-sm shrink-0 w-fit"
                      style={{
                        backgroundColor: 'var(--sf-primary)',
                        color: 'var(--sf-on-primary)',
                      }}
                    >
                      <span>Jelajahi Katalog</span>
                      <ArrowDownRight className="w-4 h-4" />
                    </a>
                  </div>
                </div>
              ) : (
                <div
                  className="rounded-3xl border border-slate-200/80 p-6 sm:p-8 flex flex-col sm:flex-row sm:items-center justify-between gap-5 shadow-2xs"
                  style={{ backgroundColor: 'var(--sf-primary-soft)' }}
                >
                  <div className="space-y-2 max-w-2xl">
                    <span
                      className="inline-flex items-center gap-1 px-3 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider"
                      style={{
                        backgroundColor: 'var(--sf-primary)',
                        color: 'var(--sf-on-primary)',
                      }}
                    >
                      <Sparkles className="w-3 h-3" />
                      <span>Etalase Resmi</span>
                    </span>
                    <h2 className="text-xl sm:text-2xl font-black text-slate-900 tracking-tight">
                      {bundle.store.tagline || bundle.store.name}
                    </h2>
                    {bundle.store.description && (
                      <StorefrontText variant="secondary">{bundle.store.description}</StorefrontText>
                    )}
                  </div>
                  <a
                    href="#mc-catalog"
                    className="inline-flex items-center justify-center gap-1.5 px-5 py-3 rounded-full text-xs font-extrabold shadow-sm shrink-0 w-fit"
                    style={{
                      backgroundColor: 'var(--sf-primary)',
                      color: 'var(--sf-on-primary)',
                    }}
                  >
                    <span>Lihat Produk</span>
                    <ArrowDownRight className="w-4 h-4" />
                  </a>
                </div>
              )}
            </StorefrontSection>
          )}

          {/* Mobile Search + Modern Category Navigation */}
          {(visibility.categories !== false || visibility.search !== false) && (
            <StorefrontSection className="space-y-3">
              {visibility.search !== false && (
                <div className="md:hidden">
                  <StorefrontSearch
                    value={searchQuery}
                    onChange={onSearchChange}
                    placeholder="Cari produk pilihan..."
                  />
                </div>
              )}

              {visibility.categories !== false && (
                <div className="bg-white rounded-2xl border border-slate-200 px-3.5 py-2.5 flex items-center justify-between gap-3 shadow-2xs">
                  <div className="min-w-0 flex-1">
                    <CategoryNavigation
                      categories={categories}
                      selectedCategory={selectedCategory}
                      onSelectCategory={onSelectCategory}
                      variant="pill"
                    />
                  </div>
                  <span className="hidden sm:inline-block text-xs font-bold text-slate-500 tabular-nums shrink-0">
                    {filteredProducts.length} produk
                  </span>
                </div>
              )}
            </StorefrontSection>
          )}

          {/* Photo-Dominant Product Catalog */}
          <StorefrontSection className="space-y-4">
            <div id="mc-catalog" className="flex items-center justify-between gap-2">
              <StorefrontHeading as="h2">
                {selectedCategory === 'Semua' ? 'Katalog Produk' : selectedCategory}
              </StorefrontHeading>
              <span className="text-xs font-semibold text-slate-500 tabular-nums sm:hidden">
                {filteredProducts.length} item
              </span>
            </div>

            {filteredProducts.length === 0 ? (
              <EmptyState
                actionLabel={searchQuery || selectedCategory !== 'Semua' ? 'Reset Filter' : undefined}
                onAction={() => {
                  onSearchChange('');
                  onSelectCategory('Semua');
                }}
              />
            ) : (
              <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3.5 sm:gap-5">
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
                      variant="modern"
                      compactActionLabel
                    />
                  );
                })}
              </div>
            )}
          </StorefrontSection>

          {/* Store Information Strip (only when real data exists) */}
          {visibility.store_info !== false && hasStoreMeta && (
            <StorefrontSection className="bg-white rounded-3xl border border-slate-200 p-5 sm:p-6 shadow-2xs">
              <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div className="space-y-1 max-w-xl">
                  <StorefrontHeading as="h3">Tentang {bundle.store.name}</StorefrontHeading>
                  {bundle.store.description && (
                    <StorefrontText variant="secondary">{bundle.store.description}</StorefrontText>
                  )}
                </div>
                <div className="flex flex-wrap items-center gap-3 text-xs text-slate-600">
                  {bundle.store.address && (
                    <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-50 border border-slate-200">
                      <MapPin className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                      <span>{bundle.store.address}</span>
                    </span>
                  )}
                  {bundle.store.phone && (
                    <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-50 border border-slate-200 tabular-nums">
                      <Phone className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                      <span>{bundle.store.phone}</span>
                    </span>
                  )}
                  {bundle.settings.min_order_amount > 0 && (
                    <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 font-semibold tabular-nums">
                      <Clock className="w-3.5 h-3.5 shrink-0" />
                      <span>Min. belanja {formatRupiah(bundle.settings.min_order_amount)}</span>
                    </span>
                  )}
                </div>
              </div>
            </StorefrontSection>
          )}
        </StorefrontContainer>
      </main>

      {/* Modern Dark-Anchored Compact Footer */}
      {visibility.footer !== false && (
        <footer className="bg-slate-900 text-slate-300 border-t border-slate-800 mt-auto">
          <StorefrontContainer className="py-6 space-y-3 text-xs">
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div>
                <div className="text-sm font-black text-white">{bundle.store.name}</div>
                {bundle.store.tagline && (
                  <div className="text-[11px] text-slate-400">{bundle.store.tagline}</div>
                )}
              </div>
              {customization.footer_style === 'detailed' && (bundle.store.address || bundle.store.phone) && (
                <div className="flex flex-wrap items-center gap-3 text-[11px] text-slate-400">
                  {bundle.store.address && <span>{bundle.store.address}</span>}
                  {bundle.store.phone && <span className="tabular-nums">WA: {bundle.store.phone}</span>}
                </div>
              )}
            </div>
            <div className="pt-3 border-t border-slate-800 flex flex-col sm:flex-row items-center justify-between gap-1 text-[11px] text-slate-500">
              <span>&copy; {new Date().getFullYear()} {bundle.store.name}</span>
              <span>Didukung oleh SalamPOS</span>
            </div>
          </StorefrontContainer>
        </footer>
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
