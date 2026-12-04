import { create } from 'zustand';
import {
  experienceService,
  type ExperienceConfiguration,
  type ExperienceModeCode,
} from '../services/api/experienceService';

interface ExperienceState {
  config: ExperienceConfiguration | null;
  isLoading: boolean;
  isUpdating: boolean;
  error: string | null;
  fetchConfiguration: () => Promise<ExperienceConfiguration | null>;
  updateMode: (mode: ExperienceModeCode) => Promise<ExperienceConfiguration>;
  reset: () => void;
}

export const useExperienceStore = create<ExperienceState>((set) => ({
  config: null,
  isLoading: false,
  isUpdating: false,
  error: null,

  fetchConfiguration: async () => {
    set({ isLoading: true, error: null });
    try {
      const config = await experienceService.getConfiguration();
      set({ config, isLoading: false, error: null });
      return config;
    } catch (err: any) {
      set({
        isLoading: false,
        error: err?.response?.data?.detail || err?.response?.data?.message || 'Gagal memuat konfigurasi pengalaman.',
      });
      return null;
    }
  },

  updateMode: async (mode: ExperienceModeCode) => {
    set({ isUpdating: true, error: null });
    try {
      const updated = await experienceService.updateMode(mode);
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

  reset: () => set({ config: null, isLoading: false, isUpdating: false, error: null }),
}));
