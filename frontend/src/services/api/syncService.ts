import { apiClient } from './apiClient';
import { offlineDb, type OfflineSaleQueueItem } from '../storage/offlineDb';

export const syncService = {
  /**
   * Mengirim batch transaksi penjualan offline yang tertunda ke server
   */
  async flushOfflineSales(): Promise<{ syncedCount: number; errors: string[] }> {
    if (!window.navigator.onLine) {
      return { syncedCount: 0, errors: ['Perangkat sedang offline.'] };
    }

    const pending = await offlineDb.offlineSalesQueue
      .where('status')
      .anyOf(['pending', 'failed'])
      .limit(50)
      .toArray();

    if (pending.length === 0) {
      return { syncedCount: 0, errors: [] };
    }

    // Tandai sedang syncing
    await offlineDb.offlineSalesQueue
      .where('offline_sale_id')
      .anyOf(pending.map((p) => p.offline_sale_id))
      .modify({ status: 'syncing' });

    try {
      const payload = {
        sales: pending.map((p) => p.payload),
      };

      const response: any = await apiClient.post('/pos/sync/batch', payload);
      const results = response.data?.results || [];

      let syncedCount = 0;
      const errors: string[] = [];

      for (const res of results) {
        if (res.status === 'success') {
          syncedCount++;
          await offlineDb.offlineSalesQueue.delete(res.offline_sale_id);
        } else {
          errors.push(res.message || 'Gagal sync transaksi');
          await offlineDb.offlineSalesQueue.update(res.offline_sale_id, {
            status: 'failed',
            error_message: res.message,
          });
        }
      }

      return { syncedCount, errors };
    } catch (err: any) {
      await offlineDb.offlineSalesQueue
        .where('offline_sale_id')
        .anyOf(pending.map((p) => p.offline_sale_id))
        .modify({ status: 'failed', error_message: err.message });

      return { syncedCount: 0, errors: [err.message || 'Koneksi sync gagal'] };
    }
  },

  /**
   * Menyimpan transaksi offline baru ke IndexedDB
   */
  async queueOfflineSale(offlineSaleId: string, payload: Record<string, any>): Promise<void> {
    const item: OfflineSaleQueueItem = {
      offline_sale_id: offlineSaleId,
      payload,
      status: 'pending',
      created_at: new Date().toISOString(),
    };
    await offlineDb.offlineSalesQueue.put(item);
  },

  /**
   * Mendapatkan jumlah antrean transaksi offline yang belum disinkron
   */
  async getPendingCount(): Promise<number> {
    return await offlineDb.offlineSalesQueue
      .where('status')
      .anyOf(['pending', 'failed', 'syncing'])
      .count();
  },
};
