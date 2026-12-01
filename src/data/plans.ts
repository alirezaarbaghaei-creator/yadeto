export type PlanId = 'free' | 'basic' | 'pro';

export interface PlanFeature {
  label: string;
  included: boolean;
}

export interface PricingPlan {
  id: PlanId;
  name: string;
  nameEn: string;
  price: number;
  priceLabel: string;
  period: string;
  aiAssistantLimit: number;
  templateLimit: number;
  popular?: boolean;
  accent: string;
  gradient: string;
  features: PlanFeature[];
}

export const PLANS: PricingPlan[] = [
  {
    id: 'free',
    name: 'رایگان',
    nameEn: 'Free',
    price: 0,
    priceLabel: 'رایگان',
    period: '',
    aiAssistantLimit: 15,
    templateLimit: 50,
    accent: 'slate',
    gradient: 'from-slate-400 to-slate-600',
    features: [
      { label: '۱۵ پیام دستیار هوشمند در ماه', included: true },
      { label: '۵۰ ثبت خودکار و قالب آماده در ماه', included: true },
      { label: 'ثبت دستی نامحدود کار و رویداد با زنگ و یادآوری', included: true },
      { label: 'تقویم جلالی/میلادی/قمری با ۱۹۳ مناسبت سال', included: true },
      { label: 'کارها و رویدادهای تکرارشونده و ویجت صفحه اصلی', included: true },
      { label: 'همگام‌سازی ابری بین دستگاه‌ها', included: false },
      { label: 'هشدار تداخل زمانی و پیشنهاد جابه‌جایی', included: false },
      { label: 'جستجوی وب زنده توسط دستیار', included: false },
      { label: 'پشتیبانی اختصاصی', included: false },
    ],
  },
  {
    id: 'basic',
    name: 'پایه',
    nameEn: 'Basic',
    price: 299000,
    priceLabel: '۲۹۹٬۰۰۰',
    period: 'ماهانه',
    aiAssistantLimit: 150,
    templateLimit: 300,
    accent: 'cyan',
    gradient: 'from-cyan-500 to-blue-600',
    features: [
      { label: '۱۵۰ پیام دستیار هوشمند در ماه (~۵ پیام در روز)', included: true },
      { label: '۳۰۰ ثبت خودکار و قالب آماده در ماه', included: true },
      { label: 'ثبت دستی نامحدود کار و رویداد با زنگ و یادآوری', included: true },
      { label: 'همگام‌سازی ابری بین دستگاه‌ها', included: true },
      { label: 'هشدار تداخل زمانی و پیشنهاد جابه‌جایی', included: true },
      { label: 'یادداشت‌های متصل به حافظه دستیار', included: true },
      { label: 'پشتیبانی ایمیل', included: true },
      { label: 'جستجوی وب زنده توسط دستیار', included: false },
      { label: 'پردازش با اولویت', included: false },
    ],
  },
  {
    id: 'pro',
    name: 'حرفه‌ای',
    nameEn: 'Pro',
    price: 599000,
    priceLabel: '۵۹۹٬۰۰۰',
    period: 'ماهانه',
    aiAssistantLimit: 400,
    templateLimit: 1000,
    popular: true,
    accent: 'indigo',
    gradient: 'from-primary-600 via-primary-700 to-accent-600',
    features: [
      { label: '۴۰۰ پیام دستیار هوشمند در ماه (~۱۳ پیام در روز)', included: true },
      { label: '۱٬۰۰۰ ثبت خودکار و قالب آماده در ماه', included: true },
      { label: 'ثبت دستی نامحدود کار و رویداد با زنگ و یادآوری', included: true },
      { label: 'همگام‌سازی نامحدود بین دستگاه‌ها', included: true },
      { label: 'جستجوی وب زنده توسط دستیار', included: true },
      { label: 'هشدار تداخل زمانی و پیشنهاد بهترین زمان سفر', included: true },
      { label: 'دستیار متنی با اولویت پردازش و حافظه هوشمند', included: true },
      { label: 'پشتیبانی اولویت‌دار', included: true },
    ],
  },
];

export const PLAN_MAP: Record<PlanId, PricingPlan> = PLANS.reduce(
  (acc, p) => { acc[p.id] = p; return acc; },
  {} as Record<PlanId, PricingPlan>,
);

export function getPlanById(id: string): PricingPlan | undefined {
  return PLAN_MAP[id as PlanId];
}

export function formatToman(n: number): string {
  return n.toLocaleString('fa-IR');
}
