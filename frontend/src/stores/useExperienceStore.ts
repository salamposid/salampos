import { create } from 'zustand';
import {
  experienceService,
  type ExperienceConfiguration,
  type ExperienceModeCode,
  type UpdateUserPreferencesPayload,
  type UserPreferences,
} from '../services/api/experienceService';
import { usePosStore } from './usePosStore';

function applyUserPreferencesToDom(prefs?: UserPreferences | null): void {
  if (typeof document === 'undefined') return;
  const theme = prefs?.theme ?? 'light';
  const fontScale = prefs?.font_scale ?? 'base';
  const density = prefs?.ui_density ?? 'comfortable';

  if (theme === 'dark') {
    document.documentElement.classList.add('dark');
  } else {
    document.documentElement.classList.remove('dark');
  }

  if (fontScale === 'sm') {
    document.documentElement.style.fontSize = '14px';
  } else if (fontScale === 'lg') {
    document.documentElement.style.fontSize = '18px';
  } else {
    document.documentElement.style.fontSize = '16px';
  }

  document.documentElement.dataset.density = density;

  if (prefs) {
    const posState = usePosStore.getState();
    if (typeof prefs.show_product_photos === 'boolean' && posState.showProductPhotos !== prefs.show_product_photos) {
      posState.setShowProductPhotos(prefs.show_product_photos);
    }
    if (prefs.catalog_view_mode && posState.catalogViewMode !== prefs.catalog_view_mode) {
      posState.setCatalogViewMode(prefs.catalog_view_mode);
    }
  }
}

interface ExperienceState {
  config: ExperienceConfiguration | null;
  isLoading: boolean;
  isUpdating: boolean;
  error: string | null;
  fetchConfiguration: () => Promise<ExperienceConfiguration | null>;
  resyncOnFeatureDenied: () => Promise<ExperienceConfiguration | null>;
  updateMode: (mode: ExperienceModeCode) => Promise<ExperienceConfiguration>;
  updatePreferences: (payload: UpdateUserPreferencesPayload) => Promise<ExperienceConfiguration>;
  resetPreferences: () => Promise<ExperienceConfiguration>;
  hasFeature: (featureKey: string) => boolean;
  reset: () => void;
}

let inFlightResync: Promise<ExperienceConfiguration | null> | null = null;
let lastResyncTimestamp = 0;
const RESYNC_THROTTLE_MS = 3000;
const EML_CACHE_PREFIX = 'salampos_eml_config_v1';

function getEmlCacheKey(): string | null {
  if (typeof window === 'undefined') return null;
  try {
    const posCtx = usePosStore.getState().persistenceContext;
    if (posCtx && posCtx.tenantId > 0 && posCtx.userId > 0) {
      return `${EML_CACHE_PREFIX}_${posCtx.tenantId}_${posCtx.userId}`;
    }
    const rawUser = window.localStorage.getItem('salampos_user') || window.localStorage.getItem('salampos_platform_user');
    if (rawUser) {
      const parsed = JSON.parse(rawUser);
      const tId = Number(parsed?.tenant_id ?? parsed?.active_tenant_id ?? 0);
      const uId = Number(parsed?.id ?? 0);
      if (tId > 0 && uId > 0) {
        return `${EML_CACHE_PREFIX}_${tId}_${uId}`;
      }
    }
  } catch {
    // Abaikan error parsing cache
  }
  return null;
}

function saveCachedExperienceConfig(config: ExperienceConfiguration): void {
  if (typeof window === 'undefined') return;
  try {
    const key = getEmlCacheKey();
    if (key) {
      window.localStorage.setItem(key, JSON.stringify(config));
    }
  } catch {
    // Abaikan quota storage error
  }
}

function loadCachedExperienceConfig(): ExperienceConfiguration | null {
  if (typeof window === 'undefined') return null;
  try {
    const key = getEmlCacheKey();
    if (!key) return null;
    const raw = window.localStorage.getItem(key);
    if (!raw) return null;
    return JSON.parse(raw) as ExperienceConfiguration;
  } catch {
    return null;
  }
}

export const useExperienceStore = create<ExperienceState>((set, get) => ({
  config: null,
  isLoading: false,
  isUpdating: false,
  error: null,

  fetchConfiguration: async () => {
    set({ isLoading: true, error: null });
    try {
      const config = await experienceService.getConfiguration();
      applyUserPreferencesToDom(config?.user_preferences);
      saveCachedExperienceConfig(config);
      set({ config, isLoading: false, error: null });
      return config;
    } catch (err: any) {
      const cached = get().config ?? loadCachedExperienceConfig();
      if (cached) {
        applyUserPreferencesToDom(cached.user_preferences);
      }
      set({
        config: cached,
        isLoading: false,
        error: cached ? null : (err?.response?.data?.detail || err?.response?.data?.message || 'Gagal memuat konfigurasi pengalaman.'),
      });
      return cached;
    }
  },

  resyncOnFeatureDenied: async () => {
    const now = Date.now();
    if (inFlightResync) {
      return inFlightResync;
    }
    if (now - lastResyncTimestamp < RESYNC_THROTTLE_MS) {
      return get().config;
    }
    lastResyncTimestamp = now;
    inFlightResync = get()
      .fetchConfiguration()
      .finally(() => {
        inFlightResync = null;
      });
    return inFlightResync;
  },

  updateMode: async (mode: ExperienceModeCode) => {
    set({ isUpdating: true, error: null });
    try {
      const updated = await experienceService.updateMode(mode);
      applyUserPreferencesToDom(updated?.user_preferences);
      set({ config: updated, isUpdating: false, error: null });
      if (typeof window !== 'undefined') {
        window.dispatchEvent(new CustomEvent('salampos:experience-updated', { detail: updated }));
      }
      return updated;
    } catch (err: any) {
      const msg =
        err?.response?.data?.detail ||
        err?.response?.data?.message ||
        'Gagal memperbarui mode pengalaman aplikasi.';
      set({ isUpdating: false, error: msg });
      throw err;
    }
  },

  updatePreferences: async (payload: UpdateUserPreferencesPayload) => {
    set({ isUpdating: true, error: null });
    try {
      const updated = await experienceService.updatePreferences(payload);
      applyUserPreferencesToDom(updated?.user_preferences);
      set({ config: updated, isUpdating: false, error: null });
      return updated;
    } catch (err: any) {
      const msg =
        err?.response?.data?.detail ||
        err?.response?.data?.message ||
        'Gagal menyimpan preferensi pribadi.';
      set({ isUpdating: false, error: msg });
      throw err;
    }
  },

  resetPreferences: async () => {
    set({ isUpdating: true, error: null });
    try {
      const updated = await experienceService.resetPreferences();
      applyUserPreferencesToDom(updated?.user_preferences);
      set({ config: updated, isUpdating: false, error: null });
      return updated;
    } catch (err: any) {
      const msg =
        err?.response?.data?.detail ||
        err?.response?.data?.message ||
        'Gagal mereset preferensi pribadi.';
      set({ isUpdating: false, error: msg });
      throw err;
    }
  },

  hasFeature: (featureKey: string) => {
    const cfg = get().config;
    if (!cfg) return false;
    const features = cfg.entitlements?.effective_features ?? [];
    return features.includes(featureKey);
  },

  reset: () => {
    applyUserPreferencesToDom(null);
    set({ config: null, isLoading: false, isUpdating: false, error: null });
  },
}));
