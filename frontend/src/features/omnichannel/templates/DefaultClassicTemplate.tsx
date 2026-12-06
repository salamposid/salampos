import React, { useState } from 'react';
import {
  ShoppingBag,
  Search,
  X,
  Plus,
  Minus,
  Trash2,
  Store,
  MapPin,
  Phone,
  CheckCircle2,
  AlertCircle,
  Truck,
  ShoppingCart,
  MessageCircle,
  Clock,
} from 'lucide-react';
import { StorefrontEngineProps } from './types';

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
  const [logoFailed, setLogoFailed] = useState(false);

  const primaryColor = customization.primary_color || bundle.store.primary_color || '#0D9488';
  const logoUrl = !logoFailed ? customization.logo_url || bundle.store.logo_url : null;
  const visibility = customization.section_visibility;

  const fontClass =
    customization.font_preference === 'serif'
      ? 'font-serif'
      : customization.font_preference === 'mono'
        ? 'font-mono'
        : 'font-sans';

  const headerPositionClass = customization.header_style === 'static' ? 'relative' : 'sticky top-0';

  return (
    <div className={`min-h-screen bg-slate-50 ${fontClass} flex flex-col`}>
      {/* Top Storefront Navbar */}
      <header className={`${headerPositionClass} z-30 bg-white border-b border-slate-200 shadow-2xs`}>
        <div className="max-w-6xl mx-auto px-4 sm:px-6 py-3.5 flex items-center justify-between gap-4">
          <div className="flex items-center space-x-3 min-w-0">
            <div
              className="w-11 h-11 rounded-2xl flex items-center justify-center text-white font-black text-lg overflow-hidden shrink-0 shadow-xs"
              style={{ backgroundColor: primaryColor }}
            >
              {logoUrl ? (
                <img
                  src={logoUrl}
                  alt={bundle.store.name}
                  onError={() => setLogoFailed(true)}
                  className="w-full h-full object-cover"
                />
              ) : (
                bundle.store.name.charAt(0).toUpperCase()
              )}
            </div>
            <div className="min-w-0">
              <h1 className="text-base sm:text-lg font-black text-slate-900 tracking-tight truncate">
                {bundle.store.name}
              </h1>
              {bundle.store.tagline && (
                <p className="text-xs text-slate-500 truncate">{bundle.store.tagline}</p>
              )}
            </div>
          </div>

          <button
            type="button"
            onClick={onOpenCart}
            className="px-4 py-2.5 rounded-xl text-xs font-bold text-white flex items-center space-x-2 shadow-sm transition-transform active:scale-95 cursor-pointer shrink-0"
            style={{ backgroundColor: primaryColor }}
          >
            <ShoppingCart className="w-4 h-4" />
            <span>Keranjang</span>
            <span className="px-2 py-0.5 rounded-full bg-white/20 text-white font-black tabular-nums">
              {cartCount}
            </span>
          </button>
        </div>
      </header>

      <main className="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 py-6 space-y-6">
        {/* Order Success Banner */}
        {orderSuccess && (
          <div className="bg-emerald-50 border border-emerald-200 rounded-3xl p-6 space-y-3 shadow-xs">
            <div className="flex items-start space-x-3">
              <CheckCircle2 className="w-6 h-6 text-emerald-600 shrink-0 mt-0.5" />
              <div className="space-y-1 flex-1">
                <h2 className="text-base font-black text-emerald-950">
                  Pesanan Berhasil Dibuat ({orderSuccess.order.order_number})
                </h2>
                <p className="text-xs text-emerald-800 leading-relaxed">
                  Total tagihan{' '}
                  <strong className="tabular-nums">
                    {formatRupiah(orderSuccess.order.grand_total)}
                  </strong>
                  . Stok barang telah direservasi untuk Anda selama{' '}
                  <strong className="tabular-nums">{orderSuccess.reservation_ttl_minutes} menit</strong>{' '}
                  dan sudah masuk ke antrean kasir toko.
                </p>
                <div className="pt-2 flex flex-wrap gap-2">
                  {whatsAppLink && (
                    <a
                      href={whatsAppLink}
                      target="_blank"
                      rel="noreferrer"
                      className="inline-flex items-center space-x-1.5 px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold"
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

        {/* Store Info + Search & Categories */}
        {(visibility.store_info || visibility.categories || visibility.search) && (
          <div className="bg-white rounded-3xl border border-slate-200 p-5 shadow-2xs space-y-4">
            {visibility.store_info && (
              <>
                {bundle.store.description && (
                  <p className="text-xs sm:text-sm text-slate-600 leading-relaxed">
                    {bundle.store.description}
                  </p>
                )}
                <div className="flex flex-wrap items-center gap-4 text-xs text-slate-500">
                  {bundle.store.address && (
                    <span className="inline-flex items-center gap-1.5">
                      <MapPin className="w-3.5 h-3.5 text-slate-400" />
                      <span>{bundle.store.address}</span>
                    </span>
                  )}
                  {bundle.store.phone && (
                    <span className="inline-flex items-center gap-1.5 tabular-nums">
                      <Phone className="w-3.5 h-3.5 text-slate-400" />
                      <span>{bundle.store.phone}</span>
                    </span>
                  )}
                  {bundle.settings.min_order_amount > 0 && (
                    <span className="inline-flex items-center gap-1.5 text-amber-700 font-semibold tabular-nums">
                      <Clock className="w-3.5 h-3.5" />
                      <span>Min. belanja {formatRupiah(bundle.settings.min_order_amount)}</span>
                    </span>
                  )}
                </div>
              </>
            )}

            {(visibility.categories || visibility.search) && (
              <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-2 border-t border-slate-100">
                {visibility.categories && (
                  <div className="flex flex-wrap gap-1.5">
                    {categories.map((cat) => (
                      <button
                        key={cat}
                        type="button"
                        onClick={() => onSelectCategory(cat)}
                        className={`px-3 py-1.5 rounded-xl text-xs font-bold transition-all cursor-pointer ${
                          selectedCategory === cat
                            ? 'text-white shadow-xs'
                            : 'bg-slate-100 text-slate-600 hover:bg-slate-200'
                        }`}
                        style={selectedCategory === cat ? { backgroundColor: primaryColor } : undefined}
                      >
                        {cat}
                      </button>
                    ))}
                  </div>
                )}

                {visibility.search && (
                  <div className="relative min-w-[240px]">
                    <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
                    <input
                      type="text"
                      value={searchQuery}
                      onChange={(e) => onSearchChange(e.target.value)}
                      placeholder="Cari produk..."
                      className="w-full pl-9 pr-8 py-2 text-xs bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-teal-500/20"
                    />
                    {searchQuery && (
                      <button
                        type="button"
                        onClick={() => onSearchChange('')}
                        aria-label="Hapus pencarian"
                        className="absolute right-2.5 top-1/2 -translate-y-1/2 p-0.5 rounded-full text-slate-400 hover:text-slate-700 hover:bg-slate-100 cursor-pointer"
                      >
                        <X className="w-3.5 h-3.5" />
                      </button>
                    )}
                  </div>
                )}
              </div>
            )}
          </div>
        )}

        {/* Product Catalog Grid */}
        {filteredProducts.length === 0 ? (
          <div className="bg-white rounded-3xl border border-dashed border-slate-300 p-12 text-center">
            <ShoppingBag className="w-10 h-10 text-slate-300 mx-auto mb-2" />
            <p className="text-sm font-bold text-slate-700">Produk tidak ditemukan</p>
            <p className="text-xs text-slate-500 mt-1">Coba kata kunci atau kategori lain.</p>
          </div>
        ) : (
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4">
            {filteredProducts.map((product) => {
              const inCart = cart.find((i) => i.product.product_variant_id === product.product_variant_id);
              const outOfStock = product.stock_available <= 0;

              return (
                <div
                  key={product.product_variant_id}
                  className="bg-white rounded-2xl border border-slate-200 overflow-hidden shadow-2xs flex flex-col justify-between hover:shadow-md transition-shadow"
                >
                  <div>
                    <div className="aspect-square bg-slate-100 relative overflow-hidden flex items-center justify-center">
                      {product.image_url ? (
                        <img
                          src={product.image_url}
                          alt={product.product_name}
                          className="w-full h-full object-cover"
                        />
                      ) : (
                        <Store className="w-10 h-10 text-slate-300" />
                      )}
                      <span className="absolute top-2 left-2 px-2 py-0.5 rounded-lg bg-white/90 backdrop-blur-xs text-[10px] font-bold text-slate-700 border border-slate-200">
                        {product.category}
                      </span>
                    </div>

                    <div className="p-3.5 space-y-1.5">
                      <h3 className="text-xs sm:text-sm font-bold text-slate-900 line-clamp-2 leading-snug">
                        {product.product_name}
                        {product.variant_name ? ` - ${product.variant_name}` : ''}
                      </h3>
                      <div className="flex items-center justify-between text-[11px]">
                        <span className="text-slate-400 font-mono">{product.sku}</span>
                        <span
                          className={`font-bold tabular-nums ${
                            outOfStock ? 'text-rose-600' : 'text-emerald-700'
                          }`}
                        >
                          {outOfStock
                            ? 'Stok Habis'
                            : `Stok: ${product.stock_available} ${product.unit_symbol}`}
                        </span>
                      </div>
                      <div
                        className="text-sm sm:text-base font-black tabular-nums pt-0.5"
                        style={{ color: primaryColor }}
                      >
                        {formatRupiah(product.price)}
                      </div>
                    </div>
                  </div>

                  <div className="px-3.5 pb-3.5">
                    {inCart ? (
                      <div className="flex items-center justify-between bg-slate-100 rounded-xl p-1">
                        <button
                          type="button"
                          onClick={() => onUpdateCartQty(product.product_variant_id, -1)}
                          className="w-8 h-8 rounded-lg bg-white text-slate-700 flex items-center justify-center shadow-2xs cursor-pointer"
                        >
                          <Minus className="w-3.5 h-3.5" />
                        </button>
                        <span className="text-xs font-black text-slate-900 tabular-nums">
                          {inCart.quantity}
                        </span>
                        <button
                          type="button"
                          onClick={() => onUpdateCartQty(product.product_variant_id, 1)}
                          disabled={inCart.quantity >= product.stock_available}
                          className="w-8 h-8 rounded-lg text-white flex items-center justify-center shadow-2xs disabled:opacity-40 cursor-pointer"
                          style={{ backgroundColor: primaryColor }}
                        >
                          <Plus className="w-3.5 h-3.5" />
                        </button>
                      </div>
                    ) : (
                      <button
                        type="button"
                        disabled={outOfStock}
                        onClick={() => onAddToCart(product)}
                        className="w-full py-2.5 rounded-xl text-xs font-bold text-white disabled:bg-slate-200 disabled:text-slate-400 transition-opacity hover:opacity-90 flex items-center justify-center space-x-1.5 cursor-pointer"
                        style={!outOfStock ? { backgroundColor: primaryColor } : undefined}
                      >
                        <Plus className="w-3.5 h-3.5" />
                        <span>{outOfStock ? 'Habis' : 'Tambah'}</span>
                      </button>
                    )}
                  </div>
                </div>
              );
            })}
          </div>
        )}
      </main>

      {visibility.footer && (
        <footer className="py-5 text-center text-[11px] text-slate-400 border-t border-slate-200 bg-white">
          Etalase Toko Online didukung oleh <strong className="text-slate-600">SalamPOS</strong>
        </footer>
      )}

      {/* Checkout Drawer / Modal */}
      {isCartOpen && (
        <div className="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-xs flex justify-end">
          <div className="bg-white w-full max-w-md h-full flex flex-col shadow-2xl">
            <div
              className="p-5 text-white flex items-center justify-between shrink-0"
              style={{ backgroundColor: primaryColor }}
            >
              <div className="flex items-center space-x-2.5">
                <ShoppingCart className="w-5 h-5" />
                <div>
                  <h2 className="text-base font-black">Keranjang &amp; Checkout</h2>
                  <p className="text-xs text-white/80 tabular-nums">{cartCount} item dipilih</p>
                </div>
              </div>
              <button
                type="button"
                onClick={onCloseCart}
                className="p-1.5 rounded-full hover:bg-white/20 cursor-pointer"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            {cart.length === 0 ? (
              <div className="flex-1 flex flex-col items-center justify-center p-8 text-center">
                <ShoppingBag className="w-12 h-12 text-slate-300 mb-3" />
                <p className="text-sm font-bold text-slate-700">Keranjang Masih Kosong</p>
                <p className="text-xs text-slate-500 mt-1">Pilih produk terlebih dahulu untuk melanjutkan checkout.</p>
              </div>
            ) : (
              <form onSubmit={checkoutForm.onSubmit} className="flex-1 flex flex-col overflow-hidden">
                <div className="flex-1 overflow-y-auto p-5 space-y-5">
                  {/* Cart items */}
                  <div className="space-y-2.5">
                    {cart.map((item) => (
                      <div
                        key={item.product.product_variant_id}
                        className="p-3 bg-slate-50 rounded-2xl border border-slate-200 flex items-center justify-between gap-3"
                      >
                        <div className="min-w-0 flex-1">
                          <div className="text-xs font-bold text-slate-900 truncate">
                            {item.product.product_name}
                          </div>
                          <div className="text-[11px] text-slate-500 tabular-nums">
                            {formatRupiah(item.product.price)} x {item.quantity}
                          </div>
                        </div>
                        <div className="flex items-center space-x-1.5">
                          <button
                            type="button"
                            onClick={() => onUpdateCartQty(item.product.product_variant_id, -1)}
                            className="w-7 h-7 rounded-lg bg-white border border-slate-200 flex items-center justify-center cursor-pointer"
                          >
                            <Minus className="w-3 h-3" />
                          </button>
                          <span className="text-xs font-black w-5 text-center tabular-nums">
                            {item.quantity}
                          </span>
                          <button
                            type="button"
                            onClick={() => onUpdateCartQty(item.product.product_variant_id, 1)}
                            className="w-7 h-7 rounded-lg bg-white border border-slate-200 flex items-center justify-center cursor-pointer"
                          >
                            <Plus className="w-3 h-3" />
                          </button>
                          <button
                            type="button"
                            onClick={() => onRemoveFromCart(item.product.product_variant_id)}
                            className="p-1 text-slate-400 hover:text-rose-600 cursor-pointer"
                          >
                            <Trash2 className="w-3.5 h-3.5" />
                          </button>
                        </div>
                      </div>
                    ))}
                  </div>

                  {checkoutForm.checkoutError && (
                    <div className="p-3 bg-rose-50 border border-rose-200 rounded-xl text-xs font-semibold text-rose-800 flex items-start space-x-2">
                      <AlertCircle className="w-4 h-4 text-rose-600 shrink-0 mt-0.5" />
                      <span>{checkoutForm.checkoutError}</span>
                    </div>
                  )}

                  {/* Customer Info */}
                  <div className="space-y-3 text-xs">
                    <div>
                      <label className="block font-bold text-slate-700 mb-1">Nama Pembeli *</label>
                      <input
                        type="text"
                        required
                        value={checkoutForm.customerName}
                        onChange={(e) => checkoutForm.setCustomerName(e.target.value)}
                        placeholder="Nama lengkap Anda"
                        className="w-full p-2.5 bg-slate-50 border border-slate-200 rounded-xl"
                      />
                    </div>

                    <div>
                      <label className="block font-bold text-slate-700 mb-1">No. WhatsApp / HP *</label>
                      <input
                        type="tel"
                        required
                        value={checkoutForm.customerPhone}
                        onChange={(e) => checkoutForm.setCustomerPhone(e.target.value)}
                        placeholder="0812xxxxxxxx"
                        className="w-full p-2.5 bg-slate-50 border border-slate-200 rounded-xl tabular-nums"
                      />
                    </div>

                    <div>
                      <label className="block font-bold text-slate-700 mb-1">Metode Pengambilan</label>
                      <div className="grid grid-cols-2 gap-2">
                        {bundle.settings.pickup_in_store_enabled && (
                          <button
                            type="button"
                            onClick={() => checkoutForm.setDeliveryMethod('pickup')}
                            className={`p-2.5 rounded-xl border text-xs font-bold flex items-center justify-center gap-1.5 cursor-pointer ${
                              checkoutForm.deliveryMethod === 'pickup'
                                ? 'bg-teal-50 border-[#0D9488] text-teal-900'
                                : 'bg-white border-slate-200 text-slate-600'
                            }`}
                          >
                            <Store className="w-3.5 h-3.5" />
                            <span>Ambil di Toko</span>
                          </button>
                        )}
                        {bundle.settings.delivery_enabled && (
                          <button
                            type="button"
                            onClick={() => checkoutForm.setDeliveryMethod('delivery')}
                            className={`p-2.5 rounded-xl border text-xs font-bold flex items-center justify-center gap-1.5 cursor-pointer ${
                              checkoutForm.deliveryMethod === 'delivery'
                                ? 'bg-teal-50 border-[#0D9488] text-teal-900'
                                : 'bg-white border-slate-200 text-slate-600'
                            }`}
                          >
                            <Truck className="w-3.5 h-3.5" />
                            <span>Kirim Kurir</span>
                          </button>
                        )}
                      </div>
                    </div>

                    {checkoutForm.deliveryMethod === 'delivery' && (
                      <>
                        {bundle.settings.warehouse_name && (
                          <div className="p-2.5 bg-teal-50 border border-teal-200 rounded-xl text-[11px] text-teal-900">
                            <span className="font-bold">Pickup Kurir dari: </span>
                            <span>
                              {bundle.settings.warehouse_name}
                              {bundle.settings.warehouse_address
                                ? ` (${bundle.settings.warehouse_address})`
                                : ''}
                            </span>
                          </div>
                        )}
                        <div>
                          <label className="block font-bold text-slate-700 mb-1">Alamat Pengiriman *</label>
                          <textarea
                            rows={2}
                            required
                            value={checkoutForm.shippingAddress}
                            onChange={(e) => checkoutForm.setShippingAddress(e.target.value)}
                            placeholder="Jalan, RT/RW, patokan rumah..."
                            className="w-full p-2.5 bg-slate-50 border border-slate-200 rounded-xl"
                          />
                        </div>
                        <div>
                          <label className="block font-bold text-slate-700 mb-1">Kota / Kecamatan</label>
                          <input
                            type="text"
                            value={checkoutForm.shippingCity}
                            onChange={(e) => checkoutForm.setShippingCity(e.target.value)}
                            placeholder="Contoh: Kediri"
                            className="w-full p-2.5 bg-slate-50 border border-slate-200 rounded-xl"
                          />
                        </div>
                      </>
                    )}

                    <div>
                      <label className="block font-bold text-slate-700 mb-1">Metode Pembayaran</label>
                      <select
                        value={checkoutForm.paymentMethod}
                        onChange={(e) => checkoutForm.setPaymentMethod(e.target.value as any)}
                        className="w-full p-2.5 bg-slate-50 border border-slate-200 rounded-xl font-medium"
                      >
                        <option value="transfer">Transfer Bank</option>
                        <option value="qris">QRIS</option>
                        <option value="cod_pickup">Bayar di Toko / COD</option>
                        <option value="whatsapp">Konfirmasi via WhatsApp</option>
                      </select>
                    </div>

                    <div>
                      <label className="block font-bold text-slate-700 mb-1">Catatan (Opsional)</label>
                      <input
                        type="text"
                        value={checkoutForm.notes}
                        onChange={(e) => checkoutForm.setNotes(e.target.value)}
                        placeholder="Catatan untuk kasir..."
                        className="w-full p-2.5 bg-slate-50 border border-slate-200 rounded-xl"
                      />
                    </div>
                  </div>
                </div>

                <div className="p-5 border-t border-slate-200 bg-slate-50 space-y-3 shrink-0">
                  <div className="flex items-center justify-between text-sm">
                    <span className="font-bold text-slate-600">Total Belanja</span>
                    <span className="text-lg font-black text-slate-900 tabular-nums">
                      {formatRupiah(cartSubtotal)}
                    </span>
                  </div>
                  <button
                    type="submit"
                    disabled={checkoutForm.isSubmitting}
                    className="w-full py-3 rounded-xl text-xs font-black text-white shadow-md disabled:opacity-50 cursor-pointer"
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
