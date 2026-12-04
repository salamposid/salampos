import { useExperienceStore } from '../stores/useExperienceStore';
import type { ExperienceModeCode } from '../services/api/experienceService';

export function useExperience() {
  const config = useExperienceStore((s) => s.config);
  const isLoading = useExperienceStore((s) => s.isLoading);
  const isUpdating = useExperienceStore((s) => s.isUpdating);
  const error = useExperienceStore((s) => s.error);
  const fetchConfiguration = useExperienceStore((s) => s.fetchConfiguration);
  const updateMode = useExperienceStore((s) => s.updateMode);
  const reset = useExperienceStore((s) => s.reset);

  const mode: ExperienceModeCode = config?.experience?.mode ?? 'business';

  return {
    config,
    mode,
    navigation: config?.navigation ?? [],
    hiddenByMode: config?.hidden_by_mode ?? [],
    dashboard: config?.dashboard ?? null,
    workflows: config?.workflows ?? {},
    entitlements: config?.entitlements ?? null,
    availableModes: config?.available_modes ?? [],
    canManageExperience: config?.permissions?.can_manage_experience ?? false,
    isLoading,
    isUpdating,
    error,
    refresh: fetchConfiguration,
    updateMode,
    reset,
  };
}
