import axios from 'axios';
import { localDb, OfflineSaleTransaction } from './db';

export interface SyncConfig {
  baseUrl: string;
  tenantId: string | number;
  branchId: string | number;
  deviceId: string;
  authToken: string;
}

const MAX_RETRIES = 5;
const BASE_BACKOFF_MS = 10000;
const MAX_BACKOFF_MS = 300000;

export class SyncEngine {
  private isSyncing = false;
  private intervalId: number | null = null;
  private config: SyncConfig | null = null;
  private onlineHandler: (() => void) | null = null;
  private consecutiveFailures = 0;
  private nextRetryAt = 0;

  public setConfig(config: SyncConfig): void {
    this.config = config;
    this.consecutiveFailures = 0;
    this.nextRetryAt = 0;
  }

  private matchesActiveTenant(sale: OfflineSaleTransaction): boolean {
    if (!this.config) return false;
    const activeTenantId = Number(this.config.tenantId);
    const saleTenantId = Number(sale.tenant_id ?? sale.payload?.tenant_id ?? 0);
    if (activeTenantId <= 0 || saleTenantId !== activeTenantId) {
      return false;
    }
    const activeBranchId = Number(this.config.branchId);
    const saleBranchId = Number(sale.branch_id ?? sale.payload?.branch_id ?? 0);
    if (activeBranchId > 0 && saleBranchId > 0 && saleBranchId !== activeBranchId) {
      return false;
    }
    return true;
  }

  /**
   * Jalankan satu siklus sinkronisasi batch penjualan offline (terisolasi per tenant/cabang).
   */
  public async processOfflineSyncQueue(): Promise<{ syncedCount: number; errors: any[] }> {
    if (this.isSyncing) {
      return { syncedCount: 0, errors: ['Sync already in progress'] };
    }

    if (Date.now() < this.nextRetryAt) {
      return { syncedCount: 0, errors: [] };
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
        .filter((sale) => this.matchesActiveTenant(sale) && (sale.retry_count || 0) < MAX_RETRIES)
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

      const client = axios.create({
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

      const response = await client.post('/api/v2/pos/sync/batch', payload);

      if (response.data && (response.data.status === 'success' || response.data.success)) {
        this.consecutiveFailures = 0;
        this.nextRetryAt = 0;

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
        this.consecutiveFailures += 1;
        this.nextRetryAt = Date.now() + Math.min(MAX_BACKOFF_MS, BASE_BACKOFF_MS * Math.pow(2, this.consecutiveFailures - 1));
        await localDb.offlineSales.where('offline_sale_uuid').anyOf(uuids).modify((item) => {
          const nextRetries = (item.retry_count || 0) + 1;
          item.retry_count = nextRetries;
          item.sync_status = nextRetries >= MAX_RETRIES ? 'failed' : 'pending';
        });
      }
    } catch (error: any) {
      const httpStatus = error?.response?.status;
      const isUnauthorized = httpStatus === 401;
      const isFeatureDenied =
        httpStatus === 403 &&
        error?.response?.data?.error_code === 'FEATURE_NOT_AVAILABLE';

      const errMsg = isUnauthorized
        ? 'Sesi otentikasi berakhir (401). Sinkronisasi dihentikan hingga kasir login ulang.'
        : isFeatureDenied
        ? 'Sinkronisasi offline memerlukan akses fitur Mode Kasir Offline & Sinkronisasi. Antrean transaksi lokal tetap tersimpan.'
        : error.message || 'Network error during batch sync';
      errors.push(errMsg);

      if (isUnauthorized) {
        this.stopAutoSync();
      } else {
        this.consecutiveFailures += 1;
        this.nextRetryAt = Date.now() + Math.min(MAX_BACKOFF_MS, BASE_BACKOFF_MS * Math.pow(2, this.consecutiveFailures - 1));
      }

      try {
        const pendingSales = await localDb.offlineSales
          .where('sync_status')
          .equals('syncing')
          .toArray();
        const syncingUuids = pendingSales.map((s) => s.offline_sale_uuid);
        if (syncingUuids.length > 0) {
          await localDb.offlineSales.where('offline_sale_uuid').anyOf(syncingUuids).modify((item) => {
            if (isUnauthorized) {
              item.sync_status = 'pending';
              item.error_message = errMsg;
              return;
            }
            const nextRetries = (item.retry_count || 0) + 1;
            item.retry_count = nextRetries;
            item.sync_status = nextRetries >= MAX_RETRIES ? 'failed' : 'pending';
            item.error_message = errMsg;
          });
        }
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

    if (typeof window !== 'undefined' && !this.onlineHandler) {
      this.onlineHandler = () => {
        this.nextRetryAt = 0;
        this.processOfflineSyncQueue();
      };
      window.addEventListener('online', this.onlineHandler);
    }

    this.intervalId = window.setInterval(() => {
      this.processOfflineSyncQueue();
    }, intervalMs);
  }

  /**
   * Hentikan daemon sinkronisasi dan lepas listener online
   */
  public stopAutoSync(): void {
    if (this.intervalId !== null) {
      clearInterval(this.intervalId);
      this.intervalId = null;
    }
    if (typeof window !== 'undefined' && this.onlineHandler) {
      window.removeEventListener('online', this.onlineHandler);
      this.onlineHandler = null;
    }
  }
}

export const syncEngine = new SyncEngine();
