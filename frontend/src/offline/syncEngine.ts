import axios from 'axios';
import { localDb, OfflineSaleTransaction } from './db';

export interface SyncConfig {
  baseUrl: string;
  tenantId: string | number;
  branchId: string | number;
  deviceId: string;
  authToken: string;
}

export class SyncEngine {
  private isSyncing = false;
  private intervalId: number | null = null;
  private config: SyncConfig | null = null;

  public setConfig(config: SyncConfig): void {
    this.config = config;
  }

  /**
   * Jalankan satu siklus sinkronisasi batch penjualan offline
   */
  public async processOfflineSyncQueue(): Promise<{ syncedCount: number; errors: any[] }> {
    if (this.isSyncing) {
      return { syncedCount: 0, errors: ['Sync already in progress'] };
    }

    if (typeof navigator !== 'undefined' && !navigator.onLine) {
      return { syncedCount: 0, errors: ['Device is offline'] };
    }

    if (!this.config || !this.config.authToken) {
      return { syncedCount: 0, errors: ['Authentication credentials missing'] };
    }

    this.isSyncing = true;
    const errors: any[] = [];
    let syncedCount = 0;

    try {
      const pendingSales = await localDb.offlineSales
        .where('sync_status')
        .equals('pending')
        .limit(50)
        .toArray();

      if (pendingSales.length === 0) {
        return { syncedCount: 0, errors: [] };
      }

      // Tandai transaksi sedang disinkronkan
      const uuids = pendingSales.map((s) => s.offline_sale_uuid);
      await localDb.offlineSales.where('offline_sale_uuid').anyOf(uuids).modify({ sync_status: 'syncing' });

      const payload = {
        batch_id: 'batch_' + Date.now() + '_' + Math.random().toString(36).substring(2, 9),
        device_id: this.config.deviceId,
        transactions: pendingSales.map((t) => t.payload),
      };

      const apiClient = axios.create({
        baseURL: this.config.baseUrl,
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          Authorization: `Bearer ${this.config.authToken}`,
          'X-Tenant-ID': String(this.config.tenantId),
          'X-Branch-ID': String(this.config.branchId),
          'X-Device-ID': this.config.deviceId,
        },
        timeout: 15000,
      });

      const response = await apiClient.post('/api/v2/pos/sync/batch', payload);

      if (response.data && (response.data.status === 'success' || response.data.success)) {
        const syncedUuids: string[] = response.data?.data?.synced_uuids || uuids;
        const failedItems: Array<{ offline_sale_uuid: string; error_code?: string; message?: string }> =
          response.data?.data?.errors || [];
        const failedMap = new Map(
          failedItems.map((f) => [
            f.offline_sale_uuid,
            f.error_code ? `[${f.error_code}] ${f.message || 'Gagal sinkron'}` : f.message || 'Gagal sinkron',
          ])
        );

        if (syncedUuids.length > 0) {
          await localDb.offlineSales.where('offline_sale_uuid').anyOf(syncedUuids).modify({
            sync_status: 'synced',
            error_message: undefined,
          });
        }

        for (const [failedUuid, errMsg] of failedMap.entries()) {
          await localDb.offlineSales.where('offline_sale_uuid').equals(failedUuid).modify((item) => {
            item.sync_status = 'failed';
            item.retry_count = (item.retry_count || 0) + 1;
            item.error_message = errMsg;
          });
          errors.push(errMsg);
        }

        syncedCount = syncedUuids.length;
      } else {
        // Kembalikan ke pending dengan increment retry_count
        await localDb.offlineSales.where('offline_sale_uuid').anyOf(uuids).modify((item) => {
          item.sync_status = 'pending';
          item.retry_count = (item.retry_count || 0) + 1;
        });
      }
    } catch (error: any) {
      const isFeatureDenied =
        error?.response?.status === 403 &&
        error?.response?.data?.error_code === 'FEATURE_NOT_AVAILABLE';
      const errMsg = isFeatureDenied
        ? 'Sinkronisasi offline memerlukan akses fitur Mode Kasir Offline & Sinkronisasi. Antrean transaksi lokal tetap tersimpan.'
        : error.message || 'Network error during batch sync';
      errors.push(errMsg);
      // Kembalikan ke status pending agar dapat dicoba lagi saat entitlement aktif / online
      try {
        const pendingSales = await localDb.offlineSales
          .where('sync_status')
          .equals('syncing')
          .toArray();
        const syncingUuids = pendingSales.map((s) => s.offline_sale_uuid);
        await localDb.offlineSales.where('offline_sale_uuid').anyOf(syncingUuids).modify((item) => {
          item.sync_status = 'pending';
          item.retry_count = (item.retry_count || 0) + 1;
          item.error_message = errMsg;
        });
      } catch (dbErr) {
        errors.push(dbErr);
      }
    } finally {
      this.isSyncing = false;
    }

    return { syncedCount, errors };
  }

  /**
   * Mulai daemon sinkronisasi otomatis di latar belakang
   */
  public startAutoSync(intervalMs = 10000): void {
    if (this.intervalId !== null) return;

    if (typeof window !== 'undefined') {
      window.addEventListener('online', () => {
        this.processOfflineSyncQueue();
      });
    }

    this.intervalId = window.setInterval(() => {
      this.processOfflineSyncQueue();
    }, intervalMs);
  }

  /**
   * Hentikan daemon sinkronisasi
   */
  public stopAutoSync(): void {
    if (this.intervalId !== null) {
      clearInterval(this.intervalId);
      this.intervalId = null;
    }
  }
}

export const syncEngine = new SyncEngine();
