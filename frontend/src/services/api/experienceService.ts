import { apiClient } from './apiClient';
import type { BusinessTab } from '../../App';

export type ExperienceModeCode = 'simple' | 'business' | 'professional';

export interface ExperienceNavItem {
  id: BusinessTab;
  code: string;
  group: string;
  group_label: string;
  label: string;
  short_label: string;
  description: string;
  route: string;
  icon: string;
  sort_order: number;
  visible: boolean;
  required_entitlement: string | null;
}

export interface ExperienceModeSummary {
  code: ExperienceModeCode;
  name: string;
  tagline: string;
  description: string;
  highlights: string[];
}

export interface ExperienceDashboardConfig {
  layout: ExperienceModeCode;
  title: string;
  subtitle: string;
  widgets: string[];
}

export interface ExperienceWorkflowConfig {
  quick_product_add?: boolean;
  direct_stock_adjust?: boolean;
  require_po_for_restock?: boolean;
  show_advanced_accounting?: boolean;
  show_multi_warehouse?: boolean;
}

export interface ExperienceConfiguration {
  tenant: {
    id: number;
    name: string;
    slug?: string | null;
  };
  experience: {
    mode: ExperienceModeCode;
    name: string;
    tagline: string;
    description: string;
    is_default: boolean;
    version: number;
    ui: {
      navigation_style?: string;
      dashboard_type?: string;
      form_complexity?: string;
      terminology?: string;
    };
  };
  available_modes: ExperienceModeSummary[];
  navigation: ExperienceNavItem[];
  hidden_by_mode: BusinessTab[];
  mobile_primary_tabs: BusinessTab[];
  dashboard: ExperienceDashboardConfig;
  workflows: ExperienceWorkflowConfig;
  entitlements: {
    lifecycle_state: string;
    modules: Record<string, boolean>;
    plan?: {
      code?: string;
      name?: string;
    } | null;
  };
  permissions: {
    effective_role: string;
    can_manage_experience: boolean;
  };
}

export const experienceService = {
  async getConfiguration(): Promise<ExperienceConfiguration> {
    const res: any = await apiClient.get('/experience/configuration');
    return res?.data as ExperienceConfiguration;
  },

  async updateMode(mode: ExperienceModeCode): Promise<ExperienceConfiguration> {
    const res: any = await apiClient.put('/experience/settings', {
      experience_mode: mode,
    });
    return res?.data as ExperienceConfiguration;
  },
};
