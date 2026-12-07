import { apiClient } from './apiClient';
import { offlineDb, type OfflineProduct } from '../storage/offlineDb';

export const catalogService = {
  /**
   * Baca cepat produk POS dari cache lokal IndexedDB (Dexie) (<5ms).
   */
  async getCachedPosProducts(): Promise<OfflineProduct[]> {
    try {
      return await offlineDb.products.toArray();
    } catch {
      return [];
    }
  },

  /**
   * Sinkronkan produk katalog POS terbaru dari server dan simpan ke Dexie.
   */
  async syncPosProducts(branchId?: number): Promise<OfflineProduct[]> {
    if (!window.navigator.onLine) {
      return this.getCachedPosProducts();
    }

    const params: Record<string, any> = { mode: 'pos' };
    if (branchId && branchId > 0) {
      params.branch_id = branchId;
    }

    const response: any = await apiClient.get('/catalog/products', { params });

    const items: OfflineProduct[] = Array.isArray(response.data) ? response.data : [];
    // Selalu sinkronkan cache Dexie dengan data server (termasuk jika kosong saat toko baru)
    offlineDb
      .transaction('rw', offlineDb.products, async () => {
        await offlineDb.products.clear();
        if (items.length > 0) {
          await offlineDb.products.bulkPut(items);
        }
      })
      .catch((err) => console.warn('[CatalogService] Gagal menulis cache Dexie:', err));

    return items;
  },

  async getManagementProducts(branchId?: number): Promise<OfflineProduct[]> {
    const params: Record<string, any> = { mode: 'pos', include_inactive: 1 };
    if (branchId && branchId > 0) {
      params.branch_id = branchId;
    }
    const response: any = await apiClient.get('/catalog/products', { params });
    return Array.isArray(response.data) ? response.data : [];
  },

  async clearCache(): Promise<void> {
    try {
      await offlineDb.products.clear();
    } catch {
      // ignore IndexedDB errors
    }
  },

  /**
   * Mengambil produk katalog POS secara offline-first.
   * Mengupdate cache Dexie lokal saat online, dan fallback ke cache saat offline.
   */
  async getPosProducts(branchId?: number): Promise<OfflineProduct[]> {
    try {
      if (window.navigator.onLine) {
        return await this.syncPosProducts(branchId);
      }
    } catch (err: any) {
      // Jangan fallback ke cache Dexie bila server menolak (400/401/403); hanya saat offline / network error
      if (err?.response) {
        throw err;
      }
      console.warn('[CatalogService] Network fetch failed, falling back to local Dexie cache:', err);
    }

    return this.getCachedPosProducts();
  },

  async getFormOptions(): Promise<{
    categories: Array<{ id: number; name: string; slug: string }>;
    units: Array<{ id: number; unit_symbol: string; unit_name: string }>;
    branches: Array<{ id: number; branch_code: string; name: string; is_main_branch: boolean }>;
    warehouses: Array<{ id: number; branch_id: number | null; warehouse_code: string; name: string; is_default: boolean }>;
  }> {
    const res: any = await apiClient.get('/catalog/form-options');
    return res?.data || { categories: [], units: [], branches: [], warehouses: [] };
  },

  async saveBranchPrice(payload: {
    branch_id: number;
    product_variant_id: number;
    branch_price: number | null;
  }): Promise<any> {
    const res: any = await apiClient.post('/catalog/branch-prices', payload);
    return res.data?.data || res.data;
  },

  /**
   * Barcode scanner lookup instan (<5ms) dari Dexie lokal
   */
  async lookupLocalBarcode(code: string, branchId?: number): Promise<OfflineProduct | null> {
    const trimmed = code.trim();
    if (!trimmed) return null;

    // 1. Cari exact barcode di Dexie
    let found = await offlineDb.products.where('barcode').equals(trimmed).first();

    // 2. Fallback ke SKU di Dexie
    if (!found) {
      found = await offlineDb.products.where('sku').equalsIgnoreCase(trimmed).first();
    }

    // 3. Fallback online lookup jika belum ada di Dexie
    if (!found && window.navigator.onLine) {
      try {
        const res: any = await apiClient.get(`/catalog/barcode/${encodeURIComponent(trimmed)}`, {
          params: branchId && branchId > 0 ? { branch_id: branchId } : {},
        });
        if (res.data) {
          const item: OfflineProduct = {
            product_variant_id: res.data.product_variant_id,
            product_name: res.data.product_name,
            variant_name: res.data.variant_name,
            sku: res.data.sku,
            barcode: res.data.barcode,
            price: res.data.selling_price,
            stock_available: 50,
            category: 'Katalog',
            unit_symbol: res.data.unit_symbol,
          };
          await offlineDb.products.put(item);
          return item;
        }
      } catch {
        return null;
      }
    }

    return found || null;
  },
};
