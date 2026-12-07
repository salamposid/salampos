import React, { useEffect, useState } from 'react';
import { AlertCircle, Loader2 } from 'lucide-react';
import {
  omnichannelService,
  type PublicStorefrontBundle,
  type PublicStoreProduct,
} from '../../services/api/omnichannelService';
import { StoreTemplateRenderer } from './templates/StoreTemplateRenderer';
import type { StorefrontCartItem } from './templates/types';

interface PublicStorefrontPageProps {
  storeSlug: string;
}

export const PublicStorefrontPage: React.FC<PublicStorefrontPageProps> = ({ storeSlug }) => {
  const [bundle, setBundle] = useState<PublicStorefrontBundle | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const cartStorageKey = `salampos_storefront_cart_${storeSlug}`;
  const [selectedCategory, setSelectedCategory] = useState<string>('Semua');
  const [searchQuery, setSearchQuery] = useState('');
  const [cart, setCart] = useState<StorefrontCartItem[]>(() => {
    try {
      const saved = window.localStorage.getItem(`salampos_storefront_cart_${storeSlug}`);
      if (!saved) return [];
      const parsed = JSON.parse(saved);
      return Array.isArray(parsed) ? parsed : [];
    } catch {
      return [];
    }
  });
  const [isCartOpen, setIsCartOpen] = useState(false);

  useEffect(() => {
    try {
      window.localStorage.setItem(cartStorageKey, JSON.stringify(cart));
    } catch {
      // Abaikan jika storage penuh / private browsing
    }
  }, [cart, cartStorageKey]);

  // Checkout form state (Storefront Business Engine)
  const [customerName, setCustomerName] = useState('');
  const [customerPhone, setCustomerPhone] = useState('');
  const [deliveryMethod, setDeliveryMethod] = useState<'pickup' | 'delivery'>('pickup');
  const [shippingAddress, setShippingAddress] = useState('');
  const [shippingCity, setShippingCity] = useState('');
  const [paymentMethod, setPaymentMethod] = useState<'transfer' | 'qris' | 'cod_pickup' | 'whatsapp'>('transfer');
  const [notes, setNotes] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [checkoutError, setCheckoutError] = useState<string | null>(null);
  const [orderSuccess, setOrderSuccess] = useState<any | null>(null);

  useEffect(() => {
    let active = true;
    setIsLoading(true);
    setErrorMessage(null);
    omnichannelService
      .getPublicStore(storeSlug)
      .then((res) => {
        if (!active) return;
        setBundle(res);
        if (!res.settings.pickup_in_store_enabled && res.settings.delivery_enabled) {
          setDeliveryMethod('delivery');
        }
      })
      .catch((err: any) => {
        if (!active) return;
        setErrorMessage(err.message || 'Storefront toko online tidak ditemukan atau sedang nonaktif.');
      })
      .finally(() => {
        if (active) setIsLoading(false);
      });
    return () => {
      active = false;
    };
  }, [storeSlug]);

  const formatRupiah = (val: number) => 'Rp ' + Number(val || 0).toLocaleString('id-ID');

  const addToCart = (product: PublicStoreProduct) => {
    if (product.stock_available <= 0) return;
    setCart((prev) => {
      const existing = prev.find((i) => i.product.product_variant_id === product.product_variant_id);
      if (existing) {
        if (existing.quantity >= product.stock_available) return prev;
        return prev.map((i) =>
          i.product.product_variant_id === product.product_variant_id
            ? { ...i, quantity: i.quantity + 1 }
            : i
        );
      }
      return [...prev, { product, quantity: 1 }];
    });
  };

  const updateCartQty = (variantId: number, delta: number) => {
    setCart((prev) =>
      prev
        .map((item) => {
          if (item.product.product_variant_id !== variantId) return item;
          const next = item.quantity + delta;
          if (next <= 0) return null;
          if (next > item.product.stock_available) return item;
          return { ...item, quantity: next };
        })
        .filter(Boolean) as StorefrontCartItem[]
    );
  };

  const removeFromCart = (variantId: number) => {
    setCart((prev) => prev.filter((c) => c.product.product_variant_id !== variantId));
  };

  const cartCount = cart.reduce((sum, i) => sum + i.quantity, 0);
  const cartSubtotal = cart.reduce((sum, i) => sum + i.quantity * i.product.price, 0);

  const handleCheckout = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!bundle) return;
    setCheckoutError(null);

    if (bundle.settings.min_order_amount > 0 && cartSubtotal < bundle.settings.min_order_amount) {
      setCheckoutError(
        `Minimal belanja di toko ini adalah ${formatRupiah(bundle.settings.min_order_amount)}.`
      );
      return;
    }

    setIsSubmitting(true);
    try {
      const res = await omnichannelService.checkoutPublicStore(storeSlug, {
        customer_name: customerName.trim(),
        customer_phone: customerPhone.trim(),
        delivery_method: deliveryMethod,
        shipping_address: deliveryMethod === 'delivery' ? shippingAddress.trim() : undefined,
        shipping_city: deliveryMethod === 'delivery' ? shippingCity.trim() : undefined,
        payment_method: paymentMethod,
        notes: notes.trim() || undefined,
        items: cart.map((i) => ({
          product_variant_id: i.product.product_variant_id,
          quantity: i.quantity,
        })),
      });
      setOrderSuccess(res);
      setCart([]);
      setIsCartOpen(false);
    } catch (err: any) {
      setCheckoutError(err.message || 'Gagal mengirim pesanan. Periksa kembali data Anda.');
    } finally {
      setIsSubmitting(false);
    }
  };

  if (isLoading) {
    return (
      <div className="min-h-screen bg-slate-50 flex flex-col items-center justify-center p-6 font-sans">
        <Loader2 className="w-8 h-8 animate-spin text-[#0D9488] mb-3" />
        <p className="text-sm font-semibold text-slate-600">Memuat etalase toko online...</p>
      </div>
    );
  }

  if (errorMessage || !bundle) {
    return (
      <div className="min-h-screen bg-slate-50 flex items-center justify-center p-6 font-sans">
        <div className="max-w-md w-full bg-white rounded-3xl border border-slate-200 p-8 text-center shadow-sm space-y-3">
          <AlertCircle className="w-12 h-12 text-amber-500 mx-auto" />
          <h1 className="text-lg font-black text-slate-900">Storefront Tidak Tersedia</h1>
          <p className="text-xs text-slate-500 leading-relaxed">{errorMessage}</p>
        </div>
      </div>
    );
  }

  const categories = ['Semua', ...bundle.categories];
  const filteredProducts = bundle.products.filter((p) => {
    const matchCat = selectedCategory === 'Semua' || p.category === selectedCategory;
    const q = searchQuery.toLowerCase().trim();
    const matchSearch =
      !q ||
      p.product_name.toLowerCase().includes(q) ||
      (p.variant_name || '').toLowerCase().includes(q) ||
      p.sku.toLowerCase().includes(q);
    return matchCat && matchSearch;
  });

  const buildWhatsAppLink = () => {
    if (!orderSuccess?.order) return null;
    const rawPhone = (orderSuccess.store_phone || '').replace(/[^0-9]/g, '');
    if (!rawPhone) return null;
    const phone = rawPhone.startsWith('0') ? '62' + rawPhone.slice(1) : rawPhone;
    const text = encodeURIComponent(
      `Halo ${bundle.store.name}, saya baru membuat pesanan online *${orderSuccess.order.order_number}* total *${formatRupiah(orderSuccess.order.grand_total)}* atas nama ${orderSuccess.order.customer_name}. Mohon konfirmasinya.`
    );
    return `https://wa.me/${phone}?text=${text}`;
  };

  return (
    <StoreTemplateRenderer
      bundle={bundle}
      selectedCategory={selectedCategory}
      onSelectCategory={setSelectedCategory}
      categories={categories}
      searchQuery={searchQuery}
      onSearchChange={setSearchQuery}
      filteredProducts={filteredProducts}
      cart={cart}
      cartCount={cartCount}
      cartSubtotal={cartSubtotal}
      isCartOpen={isCartOpen}
      onOpenCart={() => setIsCartOpen(true)}
      onCloseCart={() => setIsCartOpen(false)}
      onAddToCart={addToCart}
      onUpdateCartQty={updateCartQty}
      onRemoveFromCart={removeFromCart}
      checkoutForm={{
        customerName,
        setCustomerName,
        customerPhone,
        setCustomerPhone,
        deliveryMethod,
        setDeliveryMethod,
        shippingAddress,
        setShippingAddress,
        shippingCity,
        setShippingCity,
        paymentMethod,
        setPaymentMethod,
        notes,
        setNotes,
        isSubmitting,
        checkoutError,
        onSubmit: handleCheckout,
      }}
      orderSuccess={orderSuccess}
      onDismissOrderSuccess={() => setOrderSuccess(null)}
      whatsAppLink={buildWhatsAppLink()}
      formatRupiah={formatRupiah}
    />
  );
};
