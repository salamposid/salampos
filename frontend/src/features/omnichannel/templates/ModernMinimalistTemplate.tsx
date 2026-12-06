import React, { useState } from 'react';
import {
  AlertCircle,
  CheckCircle2,
  Clock,
  MapPin,
  MessageCircle,
  Minus,
  Phone,
  Plus,
  Search,
  ShoppingBag,
  ShoppingCart,
  Store,
  Trash2,
  Truck,
  X,
} from 'lucide-react';
import { StorefrontEngineProps } from './types';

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
  const [logoFailed, setLogoFailed] = useState(false);
  const [bannerFailed, setBannerFailed] = useState(false);

  const primaryColor = customization.primary_color || '#0F172A';
  const accentColor = customization.secondary_color || '#0D9488';
  const logoUrl = !logoFailed ? customization.logo_url || bundle.store.logo_url : null;
  const bannerUrl = !bannerFailed ? customization.banner_url : null;
  const visibility = customization.section_visibility as Record<string, boolean>;

  const fontClass =
    customization.font_preference === 'serif'
      ? 'font-serif'
      : customization.font_preference === 'mono'
        ? 'font-mono'
        : 'font-sans';

  const headerPositionClass = customization.header_style === 'static' ? 'relative' : 'sticky top-0';

  const cardContainerClass =
    customization.product_card_style === 'compact'
      ? 'rounded-lg border border-slate-200 bg-white'
      : customization.product_card_style === 'rounded'
        ? 'rounded-2xl border border-slate-200/80 bg-white shadow-2xs'
        : 'rounded-none border border-slate-300 bg-white';

  return (
    <div className={`min-h-screen bg-white text-slate-900 ${fontClass} flex flex-col`}>
      {/* Minimalist Hairline Header */}
      <header className={`${headerPositionClass} z-30 border-b border-slate-200 bg-white/95 backdrop-blur-xs`}>
        <div className="mx-auto flex max-w-6xl items-center justify-between gap-4 px-4 py-4 sm:px-8">
          <div className="flex items-center gap-3.5 min-w-0">
            {logoUrl ? (
              <img
                src={logoUrl}
                alt={bundle.store.name}
                onError={() => setLogoFailed(true)}
                className="h-9 w-9 rounded-full border border-slate-200 object-cover shrink-0"
              />
            ) : (
              <div
                className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-sm font-black text-white"
                style={{ backgroundColor: primaryColor }}
              >
                {bundle.store.name.charAt(0).toUpperCase()}
              </div>
            )}
            <div className="min-w-0">
              <h1 className="truncate text-base font-extrabold tracking-tight text-slate-900 sm:text-lg">
                {bundle.store.name}
              </h1>
              {bundle.store.tagline && (
                <p className="truncate text-[11px] text-slate-500">{bundle.store.tagline}</p>
              )}
            </div>
          </div>

          <button
            type="button"
            onClick={onOpenCart}
            className="inline-flex items-center gap-2 rounded-full border px-4 py-2 text-xs font-bold transition-colors cursor-pointer shrink-0"
            style={{
              borderColor: primaryColor,
              color: primaryColor,
            }}
          >
            <ShoppingBag className="h-3.5 w-3.5" />
            <span>Tas ({cartCount})</span>
          </button>
        </div>
      </header>

      <main className="mx-auto w-full max-w-6xl flex-1 px-4 py-8 sm:px-8 space-y-8">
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
              <div className="flex flex-wrap items-center gap-4 border-b border-slate-200 sm:border-b-0">
                {categories.map((cat) => {
                  const active = selectedCategory === cat;
                  return (
                    <button
                      key={cat}
                      type="button"
                      onClick={() => onSelectCategory(cat)}
                      className={`pb-2 text-xs font-bold tracking-wide transition-colors cursor-pointer border-b-2 ${
                        active
                          ? 'text-slate-900'
                          : 'border-transparent text-slate-400 hover:text-slate-700'
                      }`}
                      style={active ? { borderColor: primaryColor, color: primaryColor } : undefined}
                    >
                      {cat}
                    </button>
                  );
                })}
              </div>
            )}

            {visibility.search !== false && (
              <div className="relative w-full sm:w-64">
                <Search className="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
                <input
                  type="text"
                  value={searchQuery}
                  onChange={(e) => onSearchChange(e.target.value)}
                  placeholder="Cari produk atau SKU..."
                  className="w-full rounded-full border border-slate-200 bg-slate-50/70 pl-9 pr-8 py-2 text-xs focus:border-slate-400 focus:bg-white focus:outline-none"
                />
                {searchQuery && (
                  <button
                    type="button"
                    onClick={() => onSearchChange('')}
                    aria-label="Hapus pencarian"
                    className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-700 cursor-pointer"
                  >
                    <X className="h-3.5 w-3.5" />
                  </button>
                )}
              </div>
            )}
          </div>
        )}

        {/* Product Gallery Grid */}
        {filteredProducts.length === 0 ? (
          <div className="border border-dashed border-slate-300 py-16 text-center rounded-xl">
            <ShoppingBag className="mx-auto h-9 w-9 text-slate-300" />
            <p className="mt-3 text-sm font-bold text-slate-700">Produk tidak ditemukan</p>
            <p className="mt-1 text-xs text-slate-500">Coba kata kunci atau kategori lain.</p>
          </div>
        ) : (
          <div className="grid grid-cols-2 gap-5 sm:grid-cols-3 lg:grid-cols-4">
            {filteredProducts.map((product) => {
              const inCart = cart.find(
                (i) => i.product.product_variant_id === product.product_variant_id
              );
              const outOfStock = product.stock_available <= 0;

              return (
                <div
                  key={product.product_variant_id}
                  className={`${cardContainerClass} flex flex-col justify-between overflow-hidden transition-colors hover:border-slate-400`}
                >
                  <div>
                    <div className="relative aspect-[4/5] bg-slate-100 overflow-hidden flex items-center justify-center">
                      {product.image_url ? (
                        <img
                          src={product.image_url}
                          alt={product.product_name}
                          className="h-full w-full object-cover"
                        />
                      ) : (
                        <Store className="h-9 w-9 text-slate-300" />
                      )}
                      {outOfStock && (
                        <span className="absolute inset-x-0 bottom-0 bg-slate-900/75 py-1 text-center text-[10px] font-bold uppercase tracking-wider text-white">
                          Stok Habis
                        </span>
                      )}
                    </div>

                    <div className="p-4 space-y-1.5">
                      <div className="flex items-center justify-between text-[10px] uppercase tracking-wider text-slate-400">
                        <span>{product.category}</span>
                        <span className="font-mono">{product.sku}</span>
                      </div>
                      <h3 className="line-clamp-2 text-xs font-bold leading-snug text-slate-900 sm:text-sm">
                        {product.product_name}
                        {product.variant_name ? ` — ${product.variant_name}` : ''}
                      </h3>
                      <div className="flex items-baseline justify-between pt-1">
                        <span
                          className="text-sm font-extrabold tabular-nums sm:text-base"
                          style={{ color: primaryColor }}
                        >
                          {formatRupiah(product.price)}
                        </span>
                        {!outOfStock && (
                          <span className="text-[10px] font-medium text-slate-500 tabular-nums">
                            {product.stock_available} {product.unit_symbol}
                          </span>
                        )}
                      </div>
                    </div>
                  </div>

                  <div className="px-4 pb-4">
                    {inCart ? (
                      <div className="flex items-center justify-between rounded-full border border-slate-200 bg-slate-50 p-1">
                        <button
                          type="button"
                          onClick={() => onUpdateCartQty(product.product_variant_id, -1)}
                          className="flex h-7 w-7 items-center justify-center rounded-full bg-white text-slate-700 shadow-2xs cursor-pointer"
                        >
                          <Minus className="h-3 w-3" />
                        </button>
                        <span className="text-xs font-extrabold text-slate-900 tabular-nums">
                          {inCart.quantity}
                        </span>
                        <button
                          type="button"
                          onClick={() => onUpdateCartQty(product.product_variant_id, 1)}
                          disabled={inCart.quantity >= product.stock_available}
                          className="flex h-7 w-7 items-center justify-center rounded-full text-white disabled:opacity-40 cursor-pointer"
                          style={{ backgroundColor: primaryColor }}
                        >
                          <Plus className="h-3 w-3" />
                        </button>
                      </div>
                    ) : (
                      <button
                        type="button"
                        disabled={outOfStock}
                        onClick={() => onAddToCart(product)}
                        className="w-full rounded-full py-2 text-xs font-bold text-white transition-opacity hover:opacity-90 disabled:bg-slate-200 disabled:text-slate-400 cursor-pointer"
                        style={!outOfStock ? { backgroundColor: primaryColor } : undefined}
                      >
                        {outOfStock ? 'Habis' : 'Tambah ke Tas'}
                      </button>
                    )}
                  </div>
                </div>
              );
            })}
          </div>
        )}
      </main>

      {visibility.footer !== false && (
        <footer className="border-t border-slate-200 bg-white py-6 text-center text-[11px] text-slate-400">
          {bundle.store.name} · Didukung oleh <strong className="text-slate-600">SalamPOS</strong>
        </footer>
      )}

      {/* Checkout Drawer (reuses Storefront Engine props) */}
      {isCartOpen && (
        <div className="fixed inset-0 z-50 flex justify-end bg-slate-900/60 backdrop-blur-xs">
          <div className="flex h-full w-full max-w-md flex-col bg-white shadow-2xl">
            <div
              className="flex items-center justify-between p-5 text-white shrink-0"
              style={{ backgroundColor: primaryColor }}
            >
              <div className="flex items-center gap-2.5">
                <ShoppingCart className="h-5 w-5" />
                <div>
                  <h2 className="text-base font-extrabold">Tas Belanja &amp; Checkout</h2>
                  <p className="text-xs text-white/80 tabular-nums">{cartCount} item dipilih</p>
                </div>
              </div>
              <button
                type="button"
                onClick={onCloseCart}
                className="rounded-full p-1.5 hover:bg-white/20 cursor-pointer"
              >
                <X className="h-5 w-5" />
              </button>
            </div>

            {cart.length === 0 ? (
              <div className="flex flex-1 flex-col items-center justify-center p-8 text-center">
                <ShoppingBag className="mb-3 h-12 w-12 text-slate-300" />
                <p className="text-sm font-bold text-slate-700">Tas Belanja Kosong</p>
                <p className="mt-1 text-xs text-slate-500">Pilih produk terlebih dahulu.</p>
              </div>
            ) : (
              <form onSubmit={checkoutForm.onSubmit} className="flex flex-1 flex-col overflow-hidden">
                <div className="flex-1 overflow-y-auto p-5 space-y-5">
                  <div className="space-y-2.5">
                    {cart.map((item) => (
                      <div
                        key={item.product.product_variant_id}
                        className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3"
                      >
                        <div className="min-w-0 flex-1">
                          <div className="truncate text-xs font-bold text-slate-900">
                            {item.product.product_name}
                          </div>
                          <div className="text-[11px] text-slate-500 tabular-nums">
                            {formatRupiah(item.product.price)} x {item.quantity}
                          </div>
                        </div>
                        <div className="flex items-center gap-1.5">
                          <button
                            type="button"
                            onClick={() => onUpdateCartQty(item.product.product_variant_id, -1)}
                            className="flex h-7 w-7 items-center justify-center rounded-lg border border-slate-200 bg-white cursor-pointer"
                          >
                            <Minus className="h-3 w-3" />
                          </button>
                          <span className="w-5 text-center text-xs font-extrabold tabular-nums">
                            {item.quantity}
                          </span>
                          <button
                            type="button"
                            onClick={() => onUpdateCartQty(item.product.product_variant_id, 1)}
                            className="flex h-7 w-7 items-center justify-center rounded-lg border border-slate-200 bg-white cursor-pointer"
                          >
                            <Plus className="h-3 w-3" />
                          </button>
                          <button
                            type="button"
                            onClick={() => onRemoveFromCart(item.product.product_variant_id)}
                            className="p-1 text-slate-400 hover:text-rose-600 cursor-pointer"
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </button>
                        </div>
                      </div>
                    ))}
                  </div>

                  {checkoutForm.checkoutError && (
                    <div className="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs font-semibold text-rose-800">
                      <AlertCircle className="mt-0.5 h-4 w-4 shrink-0 text-rose-600" />
                      <span>{checkoutForm.checkoutError}</span>
                    </div>
                  )}

                  <div className="space-y-3 text-xs">
                    <div>
                      <label className="mb-1 block font-bold text-slate-700">Nama Pembeli *</label>
                      <input
                        type="text"
                        required
                        value={checkoutForm.customerName}
                        onChange={(e) => checkoutForm.setCustomerName(e.target.value)}
                        className="w-full rounded-xl border border-slate-200 bg-slate-50 p-2.5"
                      />
                    </div>
                    <div>
                      <label className="mb-1 block font-bold text-slate-700">No. WhatsApp / HP *</label>
                      <input
                        type="tel"
                        required
                        value={checkoutForm.customerPhone}
                        onChange={(e) => checkoutForm.setCustomerPhone(e.target.value)}
                        className="w-full rounded-xl border border-slate-200 bg-slate-50 p-2.5 tabular-nums"
                      />
                    </div>
                    <div>
                      <label className="mb-1 block font-bold text-slate-700">Metode Pengambilan</label>
                      <div className="grid grid-cols-2 gap-2">
                        {bundle.settings.pickup_in_store_enabled && (
                          <button
                            type="button"
                            onClick={() => checkoutForm.setDeliveryMethod('pickup')}
                            className={`flex items-center justify-center gap-1.5 rounded-xl border p-2.5 text-xs font-bold cursor-pointer ${
                              checkoutForm.deliveryMethod === 'pickup'
                                ? 'border-slate-900 bg-slate-100 text-slate-900'
                                : 'border-slate-200 bg-white text-slate-600'
                            }`}
                          >
                            <Store className="h-3.5 w-3.5" />
                            <span>Ambil di Toko</span>
                          </button>
                        )}
                        {bundle.settings.delivery_enabled && (
                          <button
                            type="button"
                            onClick={() => checkoutForm.setDeliveryMethod('delivery')}
                            className={`flex items-center justify-center gap-1.5 rounded-xl border p-2.5 text-xs font-bold cursor-pointer ${
                              checkoutForm.deliveryMethod === 'delivery'
                                ? 'border-slate-900 bg-slate-100 text-slate-900'
                                : 'border-slate-200 bg-white text-slate-600'
                            }`}
                          >
                            <Truck className="h-3.5 w-3.5" />
                            <span>Kirim Kurir</span>
                          </button>
                        )}
                      </div>
                    </div>

                    {checkoutForm.deliveryMethod === 'delivery' && (
                      <>
                        <div>
                          <label className="mb-1 block font-bold text-slate-700">Alamat Pengiriman *</label>
                          <textarea
                            rows={2}
                            required
                            value={checkoutForm.shippingAddress}
                            onChange={(e) => checkoutForm.setShippingAddress(e.target.value)}
                            className="w-full rounded-xl border border-slate-200 bg-slate-50 p-2.5"
                          />
                        </div>
                        <div>
                          <label className="mb-1 block font-bold text-slate-700">Kota / Kecamatan</label>
                          <input
                            type="text"
                            value={checkoutForm.shippingCity}
                            onChange={(e) => checkoutForm.setShippingCity(e.target.value)}
                            className="w-full rounded-xl border border-slate-200 bg-slate-50 p-2.5"
                          />
                        </div>
                      </>
                    )}

                    <div>
                      <label className="mb-1 block font-bold text-slate-700">Metode Pembayaran</label>
                      <select
                        value={checkoutForm.paymentMethod}
                        onChange={(e) => checkoutForm.setPaymentMethod(e.target.value as any)}
                        className="w-full rounded-xl border border-slate-200 bg-slate-50 p-2.5 font-medium"
                      >
                        <option value="transfer">Transfer Bank</option>
                        <option value="qris">QRIS</option>
                        <option value="cod_pickup">Bayar di Toko / COD</option>
                        <option value="whatsapp">Konfirmasi via WhatsApp</option>
                      </select>
                    </div>
                  </div>
                </div>

                <div className="shrink-0 space-y-3 border-t border-slate-200 bg-slate-50 p-5">
                  <div className="flex items-center justify-between text-sm">
                    <span className="font-bold text-slate-600">Total Belanja</span>
                    <span className="text-lg font-extrabold text-slate-900 tabular-nums">
                      {formatRupiah(cartSubtotal)}
                    </span>
                  </div>
                  <button
                    type="submit"
                    disabled={checkoutForm.isSubmitting}
                    className="w-full rounded-full py-3 text-xs font-extrabold text-white shadow-md disabled:opacity-50 cursor-pointer"
                    style={{ backgroundColor: primaryColor }}
                  >
                    {checkoutForm.isSubmitting ? 'Memproses Pesanan...' : 'Buat Pesanan Sekarang'}
                  </button>
                </div>
              </form>
            )}
          </div>
        </div>
      )}
    </div>
  );
};
