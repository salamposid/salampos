import axios from 'axios';
import { getTokenStorageKey } from '../../utils/ecosystem';
import { usePlatformStore } from '../../stores/usePlatformStore';

const resolveBaseUrl = (): string => {
  if (typeof window !== 'undefined') {
    if ((window as any).__SALAMPOS_API_URL__) {
      return (window as any).__SALAMPOS_API_URL__;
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

// Request Interceptor: Pasang Bearer Token & X-Tenant-ID (saat Mode Bantuan / Impersonation)
apiClient.interceptors.request.use(
  (config) => {
    const token = localStorage.getItem(getTokenStorageKey());
    if (token) {
      config.headers.Authorization = `Bearer ${token}`;
    }
    const impersonated = usePlatformStore.getState().impersonatedTenant;
    if (impersonated?.id && !config.headers['X-Tenant-ID']) {
      config.headers['X-Tenant-ID'] = String(impersonated.id);
    }
    return config;
  },
  (error) => Promise.reject(error)
);

// Response Interceptor: Format Error RFC 7807
apiClient.interceptors.response.use(
  (response) => response.data,
  (error) => {
    const rfcError = error.response?.data;
    const message = rfcError?.message || rfcError?.title || error.message || 'Terjadi kesalahan sistem.';
    return Promise.reject(new Error(message));
  }
);
