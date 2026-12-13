import axios from 'axios';
import { Capacitor } from '@capacitor/core';
import { getTokenStorageKey, getUserStorageKey } from '../../utils/ecosystem';
import { usePlatformStore } from '../../stores/usePlatformStore';
import { useExperienceStore } from '../../stores/useExperienceStore';

const isAllowedNativeApiBaseUrl = (rawUrl: string): boolean => {
  try {
    const parsed = new URL(rawUrl.trim());
    const host = parsed.hostname.toLowerCase();
    if (
      import.meta.env.DEV &&
      (parsed.protocol === 'http:' || parsed.protocol === 'https:') &&
      (host === 'localhost' || host === '127.0.0.1' || host === 'salampos.test')
    ) {
      return true;
    }
    if (parsed.protocol !== 'https:') {
      return false;
    }
    return (
      host === 'salampos.id' ||
      host.endsWith('.salampos.id') ||
      host === 'salampos.my.id' ||
      host.endsWith('.salampos.my.id') ||
      host === 'sudahonline.my.id' ||
      host.endsWith('.sudahonline.my.id')
    );
  } catch {
    return false;
  }
};

const normalizeApiV2Url = (rawUrl: string): string => {
  const trimmed = rawUrl.trim().replace(/\/+$/, '');
  if (!trimmed) return '/api/v2';
  return trimmed.endsWith('/api/v2') ? trimmed : `${trimmed}/api/v2`;
};

const resolveBaseUrl = (): string => {
  if (typeof window !== 'undefined') {
    if ((window as any).__SALAMPOS_API_URL__) {
      return (window as any).__SALAMPOS_API_URL__;
    }

    if (Capacitor.isNativePlatform() || window.location.protocol === 'capacitor:' || window.location.protocol === 'file:') {
      try {
        const customUrl = localStorage.getItem('salampos_api_base_url');
        if (customUrl && isAllowedNativeApiBaseUrl(customUrl)) {
          return normalizeApiV2Url(customUrl);
        }
      } catch {
        // ignore storage errors
      }
      const envUrl = import.meta.env.VITE_API_URL;
      if (envUrl) {
        return normalizeApiV2Url(String(envUrl));
      }
      return 'https://salampos.sudahonline.my.id/api/v2';
    }

    if (window.location.pathname.includes('/SalamPOS/public')) {
      return '/SalamPOS/public/api/v2';
    }
  }
  return '/api/v2';
};

export const apiClient = axios.create({
  baseURL: resolveBaseUrl(),
  headers: {
    'Content-Type': 'application/json',
    Accept: 'application/json',
  },
  timeout: 10000,
});

// Request Interceptor: Pasang Bearer Token & X-Tenant-ID (saat Mode Demo atau Mode Bantuan)
apiClient.interceptors.request.use(
  (config) => {
    const state = usePlatformStore.getState();
    const demoSession = state.demoSession;
    const url = String(config.url || '');
    const isPlatformManagementCall =
      url.startsWith('/platform/') && !url.startsWith('/platform/demo-tenants/exit');

    if (demoSession?.token && !isPlatformManagementCall) {
      config.headers.Authorization = `Bearer ${demoSession.token}`;
      config.headers['X-Tenant-ID'] = String(demoSession.tenant.id);
      return config;
    }

    const token = localStorage.getItem(getTokenStorageKey());
    if (token) {
      config.headers.Authorization = `Bearer ${token}`;
    }
    const impersonated = state.impersonatedTenant;
    if (impersonated?.id && !config.headers['X-Tenant-ID']) {
      config.headers['X-Tenant-ID'] = String(impersonated.id);
    }
    return config;
  },
  (error) => Promise.reject(error)
);

export class ApiError extends Error {
  status?: number;
  data?: any;
  error_code?: string;
  code?: string;
  response?: any;
  isNetworkError: boolean;

  constructor(
    message: string,
    options?: {
      status?: number;
      data?: any;
      error_code?: string;
      code?: string;
      response?: any;
      isNetworkError?: boolean;
    }
  ) {
    super(message);
    this.name = 'ApiError';
    this.status = options?.status;
    this.data = options?.data;
    this.error_code = options?.error_code;
    this.code = options?.code;
    this.response = options?.response;
    this.isNetworkError = Boolean(options?.isNetworkError);
  }
}

export const isNetworkRequestError = (error: any): boolean => {
  if (!error) return false;
  if (typeof error.status === 'number' || typeof error.response?.status === 'number') {
    return false;
  }
  if (typeof error.isNetworkError === 'boolean') {
    return error.isNetworkError;
  }
  return (
    !error.response &&
    (error.code === 'ERR_NETWORK' ||
      error.code === 'ECONNABORTED' ||
      (typeof window !== 'undefined' && !window.navigator.onLine))
  );
};

// Response Interceptor: Format Error RFC 7807 sambil mempertahankan metadata HTTP & jaringan
apiClient.interceptors.response.use(
  (response) => response.data,
  (error) => {
    const response = error?.response;
    const status: number | undefined = response?.status;
    const rfcError = response?.data;
    const errorCode: string | undefined = rfcError?.error_code || rfcError?.code;
    const message = rfcError?.message || rfcError?.title || error?.message || 'Terjadi kesalahan sistem.';
    const isNetworkError = !response;

    // Jika sesi demo aktif tetapi izin dicabut/kedaluwarsa di backend, keluar dari sesi demo secara aman
    const currentDemo = usePlatformStore.getState().demoSession;
    const requestUrl = String(error?.config?.url || '');
    if (
      currentDemo &&
      (status === 401 ||
        errorCode === 'ERR_DEMO_ACCESS_EXPIRED_OR_REVOKED' ||
        errorCode === 'ERR_DEMO_ACCESS_DENIED')
    ) {
      usePlatformStore.getState().exitDemoMode();
    } else if (
      status === 401 &&
      typeof window !== 'undefined' &&
      !requestUrl.includes('/auth/login') &&
      !requestUrl.includes('/auth/register')
    ) {
      const tokenKey = getTokenStorageKey();
      const userKey = getUserStorageKey();
      if (localStorage.getItem(tokenKey)) {
        localStorage.removeItem(tokenKey);
        localStorage.removeItem(userKey);
        window.dispatchEvent(new CustomEvent('salampos:auth-expired'));
      }
    }

    // Auto-resync effective entitlement saat backend menolak dengan 403 FEATURE_NOT_AVAILABLE
    if (
      status === 403 &&
      errorCode === 'FEATURE_NOT_AVAILABLE' &&
      !requestUrl.includes('/experience/configuration')
    ) {
      useExperienceStore.getState().resyncOnFeatureDenied().catch(() => {});
    }

    return Promise.reject(
      new ApiError(message, {
        status,
        data: rfcError,
        error_code: rfcError?.error_code,
        code: error?.code,
        response,
        isNetworkError,
      })
    );
  }
);
