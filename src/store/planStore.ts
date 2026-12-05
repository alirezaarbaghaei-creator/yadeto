import { create } from 'zustand';
import { getItem, setItem } from '@/lib/safeStorage';
import { incrementAiUsageApi, incrementTemplateUsageApi, plansPricingGetApi, usageGetApi } from '@/lib/api';
import { PLAN_MAP, type PlanId } from '@/data/plans';

const PLAN_PRICES_CACHE_KEY = 'YADETO_plan_prices';

function readCachedPlanPrices(): { basic: number; pro: number } {
  try {
    const raw = getItem(PLAN_PRICES_CACHE_KEY);
    if (raw) {
      const p = JSON.parse(raw) as { basic?: number; pro?: number };
      if (Number(p?.basic) >= 1000 && Number(p?.pro) >= 1000) {
        return { basic: Number(p.basic), pro: Number(p.pro) };
      }
    }
  } catch {
    /* ignore */
  }
  return { basic: PLAN_MAP.basic.price, pro: PLAN_MAP.pro.price };
}

export interface Subscription {
  id: string;
  plan_id: PlanId;
  status: 'active' | 'expired' | 'cancelled';
  ai_assistant_limit: number;
  template_limit: number;
  ai_assistant_usage: number;
  template_usage: number;
  price_toman: number;
  started_at: string;
  expires_at: string | null;
  cycle_start: string;
  ref_id: string | null;
}

export interface PlanTransaction {
  id: string;
  plan_id: PlanId;
  amount_toman: number;
  status: 'pending' | 'paid' | 'failed';
  authority: string;
  ref_id: string | null;
  created_at: string;
  paid_at: string | null;
}

interface PlanState {
  subscription: Subscription | null;
  planType: PlanId;
  aiAssistantUsage: number;
  templateUsage: number;
  expiresAt: string | null;
  loading: boolean;
  planPrices: { basic: number; pro: number };
  showUpgradeModal: boolean;
  upgradeReason: string;
  loadPlan: (userId: string) => Promise<void>;
  loadPlanPrices: () => Promise<void>;
  setPlanPrices: (prices: { basic: number; pro: number }) => void;
  getPlanPrice: (planId: PlanId) => number;
  incrementAiAssistant: (userId: string) => Promise<boolean>;
  incrementTemplate: (userId: string) => Promise<boolean>;
  canUseAiAssistant: () => boolean;
  canUseTemplate: () => boolean;
  getAiAssistantLimit: () => number;
  getTemplateLimit: () => number;
  openUpgradeModal: (reason: string) => void;
  closeUpgradeModal: () => void;
  refreshFromUser: (planType: PlanId, aiUsage: number, templateUsage: number) => void;
}

function getAuthHeaders(): Record<string, string> {
  const token = getItem('YADETO_token') ?? '';
  return {
    'Content-Type': 'application/json',
    ...(token ? { Authorization: `Bearer ${token}` } : {}),
  };
}


export const usePlanStore = create<PlanState>((set, get) => ({
  subscription: null,
  planType: 'free',
  aiAssistantUsage: 0,
  templateUsage: 0,
  expiresAt: null,
  loading: false,
  planPrices: readCachedPlanPrices(),
  showUpgradeModal: false,
  upgradeReason: '',

  setPlanPrices: (prices) => {
    const clean = {
      basic: Number(prices.basic) >= 1000 ? Number(prices.basic) : PLAN_MAP.basic.price,
      pro: Number(prices.pro) >= 1000 ? Number(prices.pro) : PLAN_MAP.pro.price,
    };
    setItem(PLAN_PRICES_CACHE_KEY, JSON.stringify(clean));
    set({ planPrices: clean });
  },

  loadPlanPrices: async () => {
    try {
      const prices = await plansPricingGetApi();
      get().setPlanPrices(prices);
    } catch {
      /* keep cached defaults */
    }
  },

  getPlanPrice: (planId: PlanId) => {
    if (planId === 'free') return 0;
    const { planPrices } = get();
    return planId === 'pro' ? planPrices.pro : planPrices.basic;
  },

  loadPlan: async (userId: string) => {
    set({ loading: true });
    void get().loadPlanPrices();
    try {
      const data = await usageGetApi();
      set({
        subscription: null,
        planType: (data.plan_type as PlanId) ?? 'free',
        aiAssistantUsage: data.ai_assistant_usage_this_month ?? 0,
        templateUsage: data.template_usage_this_month ?? 0,
        expiresAt: data.expires_at ?? null,
        loading: false,
      });
    } catch {
      set({ loading: false });
    }
  },

  incrementAiAssistant: async (userId: string) => {
    const state = get();
    if (!state.canUseAiAssistant()) return false;

    try {
      const newUsage = await incrementAiUsageApi();
      set({ aiAssistantUsage: newUsage });
      return true;
    } catch {
      return false;
    }
  },

  incrementTemplate: async (userId: string) => {
    const state = get();
    if (!state.canUseTemplate()) return false;

    try {
      const newUsage = await incrementTemplateUsageApi();
      set({ templateUsage: newUsage });
      return true;
    } catch {
      return false;
    }
  },

  canUseAiAssistant: () => {
    const { planType, aiAssistantUsage, subscription } = get();
    const limit = subscription?.ai_assistant_limit ?? PLAN_MAP[planType]?.aiAssistantLimit ?? 15;
    return aiAssistantUsage < limit;
  },

  canUseTemplate: () => {
    const { planType, templateUsage, subscription } = get();
    const limit = subscription?.template_limit ?? PLAN_MAP[planType]?.templateLimit ?? 50;
    return templateUsage < limit;
  },

  getAiAssistantLimit: () => {
    const { planType, subscription } = get();
    return subscription?.ai_assistant_limit ?? PLAN_MAP[planType]?.aiAssistantLimit ?? 15;
  },

  getTemplateLimit: () => {
    const { planType, subscription } = get();
    return subscription?.template_limit ?? PLAN_MAP[planType]?.templateLimit ?? 50;
  },

  openUpgradeModal: (reason: string) => set({ showUpgradeModal: true, upgradeReason: reason }),
  closeUpgradeModal: () => set({ showUpgradeModal: false, upgradeReason: '' }),

  refreshFromUser: (planType: PlanId, aiUsage: number, templateUsage: number) =>
    set({ planType, aiAssistantUsage: aiUsage, templateUsage: templateUsage }),
}));

export { getAuthHeaders };
