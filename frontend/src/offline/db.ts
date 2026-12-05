import Dexie, { Table } from 'dexie';

export interface LocalProduct {
  id?: number;
  product_variant_id: number;
  sku: string;
  name: string;
  barcode: string;
  unit_name: string;
  unit_id: number;
  selling_price: number;
  stock_available: number;
  category_name: string;
}

export interface OfflineSaleItem {
  product_variant_id: number;
  sku: string;
  name: string;
  quantity: number;
  unit_price: number;
  discount_amount: number;
  subtotal: number;
  tax_amount: number;
  total: number;
}

export interface OfflineSalePayload {
  offline_sale_uuid: string;
  tenant_id: number;
  branch_id: number;
  warehouse_id?: number;
  terminal_id: number;
  cashier_id: number;
  cashier_shift_id: number;
  sale_number: string;
  subtotal: number;
  discount_amount: number;
  tax_amount: number;
  grand_total: number;
  paid_amount: number;
  change_amount: number;
  payment_method: string;
  items: OfflineSaleItem[];
  created_at: string;
}

export interface OfflineSaleTransaction {
  offline_sale_uuid: string;         // UUID v7 berurutan berbasis waktu
  terminal_id: number;
  cashier_shift_id: number;
  local_timestamp: string;
  payload: OfflineSalePayload;       // Payload transaksi lengkap siap kirim
  sync_status: 'pending' | 'syncing' | 'synced' | 'failed';
  retry_count: number;
  error_message?: string;
}

export interface LocalShiftState {
  key: string;
  value: any;
}

export class SalamPosOfflineDatabase extends Dexie {
  products!: Table<LocalProduct, number>;
  offlineSales!: Table<OfflineSaleTransaction, string>;
  activeShift!: Table<LocalShiftState, string>;

  constructor() {
    super('SalamPosLocalDB');
    this.version(1).stores({
      products: '++id, product_variant_id, sku, barcode, name',
      offlineSales: 'offline_sale_uuid, sync_status, local_timestamp',
      activeShift: 'key',
    });
  }
}

export const localDb = new SalamPosOfflineDatabase();

/**
 * Logika Pemindaian Barcode Lokal Kasir (< 50 Milidetik)
 * Membaca instan dari memori IndexedDB browser tanpa delay jaringan.
 */
export async function lookupBarcodeLocal(barcode: string): Promise<LocalProduct | null> {
  if (!barcode) return null;
  const cleanBarcode = barcode.trim();

  // 1. Pencarian deterministik menggunakan indeks barcode
  const itemByBarcode = await localDb.products.where('barcode').equals(cleanBarcode).first();
  if (itemByBarcode) return itemByBarcode;

  // 2. Fallback ke pencarian SKU
  const itemBySku = await localDb.products.where('sku').equals(cleanBarcode).first();
  if (itemBySku) return itemBySku;

  return null;
}
