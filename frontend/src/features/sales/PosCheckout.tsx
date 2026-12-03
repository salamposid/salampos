import React, { useState, useEffect } from 'react';
import { localDb, lookupBarcodeLocal, LocalProduct, OfflineSalePayload } from '../../offline/db';
import { syncEngine } from '../../offline/syncEngine';

export const PosCheckout: React.FC = () => {
  const [barcodeInput, setBarcodeInput] = useState('');
  const [cartItems, setCartItems] = useState<{ product: LocalProduct; quantity: number }[]>([]);
  const [scanMessage, setScanMessage] = useState<string | null>(null);
  const [isOnline, setIsOnline] = useState(navigator.onLine);
  const [pendingSyncCount, setPendingSyncCount] = useState(0);

  // Pantau status online/offline dan antrean sync
  useEffect(() => {
    const handleStatusChange = () => setIsOnline(navigator.onLine);
    window.addEventListener('online', handleStatusChange);
    window.addEventListener('offline', handleStatusChange);

    const updatePendingCount = async () => {
      const count = await localDb.offlineSales.where('sync_status').equals('pending').count();
      setPendingSyncCount(count);
    };

    updatePendingCount();
    const interval = setInterval(updatePendingCount, 3000);

    return () => {
      window.removeEventListener('online', handleStatusChange);
      window.removeEventListener('offline', handleStatusChange);
      clearInterval(interval);
    };
  }, []);

  // Handler Scan Barcode (< 50ms dari IndexedDB lokal)
  const handleBarcodeSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!barcodeInput) return;

    const startTime = performance.now();
    const product = await lookupBarcodeLocal(barcodeInput);
    const duration = (performance.now() - startTime).toFixed(1);

    if (product) {
      setCartItems((prev) => {
        const existing = prev.find((item) => item.product.product_variant_id === product.product_variant_id);
        if (existing) {
          return prev.map((item) =>
            item.product.product_variant_id === product.product_variant_id
              ? { ...item, quantity: item.quantity + 1 }
              : item
          );
        }
        return [...prev, { product, quantity: 1 }];
      });
      setScanMessage(`[${duration}ms] Produk ditemukan: ${product.name}`);
    } else {
      setScanMessage(`[${duration}ms] Barcode "${barcodeInput}" tidak ditemukan di database lokal kasir.`);
    }

    setBarcodeInput('');
  };

  // Checkout Transaksi (Simpan ke IndexedDB offline sales queue)
  const handleCheckout = async () => {
    if (cartItems.length === 0) return;

    const subtotal = cartItems.reduce((acc, item) => acc + item.product.selling_price * item.quantity, 0);
    const saleUuid = 'sal_' + Date.now() + '_' + Math.random().toString(36).substring(2, 9);

    const payload: OfflineSalePayload = {
      offline_sale_uuid: saleUuid,
      tenant_id: 1,
      branch_id: 1,
      terminal_id: 1,
      cashier_id: 2,
      cashier_shift_id: 1,
      sale_number: 'POS-' + new Date().toISOString().slice(0, 10).replace(/-/g, '') + '-' + Math.floor(1000 + Math.random() * 9000),
      subtotal,
      discount_amount: 0,
      tax_amount: 0,
      grand_total: subtotal,
      paid_amount: subtotal,
      change_amount: 0,
      payment_method: 'cash',
      created_at: new Date().toISOString(),
      items: cartItems.map((item) => ({
        product_variant_id: item.product.product_variant_id,
        sku: item.product.sku,
        name: item.product.name,
        quantity: item.quantity,
        unit_price: item.product.selling_price,
        discount_amount: 0,
        subtotal: item.product.selling_price * item.quantity,
        tax_amount: 0,
        total: item.product.selling_price * item.quantity,
      })),
    };

    await localDb.offlineSales.add({
      offline_sale_uuid: saleUuid,
      terminal_id: 1,
      cashier_shift_id: 1,
      local_timestamp: new Date().toISOString(),
      payload,
      sync_status: 'pending',
      retry_count: 0,
    });

    setCartItems([]);
    setScanMessage('Transaksi berhasil disimpan ke antrean offline kasir!');

    // Jika online, langsung picu sync
    if (navigator.onLine) {
      await syncEngine.processOfflineSyncQueue();
    }
  };

  return (
    <div style={{ padding: '24px', fontFamily: 'sans-serif' }}>
      <header style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '20px' }}>
        <h2>SalamPOS Kasir Offline-First PWA</h2>
        <div>
          <span style={{ marginRight: '16px', color: isOnline ? 'green' : 'red', fontWeight: 'bold' }}>
            ● {isOnline ? 'ONLINE' : 'OFFLINE'}
          </span>
          <span>Antrean Sync: {pendingSyncCount} transaksi</span>
        </div>
      </header>

      {/* Barcode Scanner Input */}
      <form onSubmit={handleBarcodeSubmit} style={{ marginBottom: '20px' }}>
        <input
          type="text"
          value={barcodeInput}
          onChange={(e) => setBarcodeInput(e.target.value)}
          placeholder="Scan barcode atau masukkan SKU (tekan Enter)..."
          autoFocus
          style={{ width: '400px', padding: '10px', fontSize: '16px' }}
        />
        <button type="submit" style={{ padding: '10px 16px', marginLeft: '8px' }}>
          Scan
        </button>
      </form>

      {scanMessage && <p style={{ fontStyle: 'italic', color: '#555' }}>{scanMessage}</p>}

      {/* Keranjang Belanja Kasir */}
      <table style={{ width: '100%', borderCollapse: 'collapse', marginTop: '16px' }}>
        <thead>
          <tr style={{ background: '#f4f4f4', textAlign: 'left' }}>
            <th style={{ padding: '8px' }}>SKU</th>
            <th style={{ padding: '8px' }}>Nama Produk</th>
            <th style={{ padding: '8px' }}>Qty</th>
            <th style={{ padding: '8px' }}>Harga Satuan</th>
            <th style={{ padding: '8px' }}>Subtotal</th>
          </tr>
        </thead>
        <tbody>
          {cartItems.map((item, idx) => (
            <tr key={idx} style={{ borderBottom: '1px solid #ddd' }}>
              <td style={{ padding: '8px' }}>{item.product.sku}</td>
              <td style={{ padding: '8px' }}>{item.product.name}</td>
              <td style={{ padding: '8px' }}>{item.quantity}</td>
              <td style={{ padding: '8px' }}>Rp {item.product.selling_price.toLocaleString('id-ID')}</td>
              <td style={{ padding: '8px' }}>
                Rp {(item.product.selling_price * item.quantity).toLocaleString('id-ID')}
              </td>
            </tr>
          ))}
        </tbody>
      </table>

      {cartItems.length > 0 && (
        <div style={{ marginTop: '20px', textAlign: 'right' }}>
          <h3>
            Total: Rp{' '}
            {cartItems
              .reduce((acc, item) => acc + item.product.selling_price * item.quantity, 0)
              .toLocaleString('id-ID')}
          </h3>
          <button
            onClick={handleCheckout}
            style={{
              padding: '12px 24px',
              fontSize: '16px',
              backgroundColor: '#0070f3',
              color: '#fff',
              border: 'none',
              borderRadius: '4px',
              cursor: 'pointer',
            }}
          >
            Selesaikan Transaksi (Bayar Tunai)
          </button>
        </div>
      )}
    </div>
  );
};
