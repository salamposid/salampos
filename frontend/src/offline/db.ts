import Dexie, { Table } from 'dexie';

export interface LocalProduct {
  id?: number;
  tenant_id?: number;
  branch_id?: number;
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
  tenant_id?: number;
  branch_id?: number;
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
  tenant_id?: number;
  branch_id?: number;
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
    this.version(2).stores({
      products: '++id, tenant_id, branch_id, product_variant_id, sku, barcode, name',
      offlineSales: 'offline_sale_uuid, tenant_id, branch_id, sync_status, local_timestamp',
      activeShift: 'key, tenant_id, branch_id',
    });
  }
}

export const localDb = new SalamPosOfflineDatabase();

/**
 * Bersihkan cache katalog & shift lokal saat logout atau berpindah tenant
 * tanpa menghapus antrean transaksi offline yang masih menunggu sinkronisasi.
 */
export async function clearTenantScopedLocalCache(tenantId?: number): Promise<void> {
  if (tenantId !== undefined) {
    await localDb.products.where('tenant_id').equals(tenantId).delete();
    await localDb.activeShift.where('tenant_id').equals(tenantId).delete();
    return;
  }
  await localDb.products.clear();
  await localDb.activeShift.clear();
}

/**
 * Logika Pemindaian Barcode Lokal Kasir (< 50 Milidetik)
 * Terisolasi per tenant/cabang aktif agar tidak membaca katalog toko lain.
 */
export async function lookupBarcodeLocal(
  barcode: string,
  tenantId?: number,
  branchId?: number
): Promise<LocalProduct | null> {
  if (!barcode) return null;
  const cleanBarcode = barcode.trim();

  const matchesScope = (item: LocalProduct): boolean => {
    if (tenantId !== undefined && Number(item.tenant_id) !== Number(tenantId)) {
      return false;
    }
    if (branchId !== undefined && item.branch_id !== undefined && Number(item.branch_id) !== Number(branchId)) {
      return false;
    }
    return true;
  };

  // 1. Pencarian deterministik menggunakan indeks barcode
  const itemByBarcode = await localDb.products
    .where('barcode')
    .equals(cleanBarcode)
    .filter(matchesScope)
    .first();
  if (itemByBarcode) return itemByBarcode;

  // 2. Fallback ke pencarian SKU
  const itemBySku = await localDb.products
    .where('sku')
    .equals(cleanBarcode)
    .filter(matchesScope)
    .first();
  if (itemBySku) return itemBySku;

  return null;
}
