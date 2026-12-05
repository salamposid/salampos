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
    const message = rfcError?.message || rfcError?.title || error?.message || 'Terjadi kesalahan sistem.';
    const isNetworkError = !response;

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
