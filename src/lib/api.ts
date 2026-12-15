/**
 * YADETO API client — calls a PHP JSON API endpoint.
 * The base URL is configurable from the admin panel and stored in localStorage.
 */

import { getItem, setItem, removeItem } from './safeStorage';

const DEFAULT_API_URL = 'https://app.yadeto.site/api/index.php';
const STORAGE_KEY = 'YADETO_api_url';

function getApiUrl(): string {
  return getItem(STORAGE_KEY) || DEFAULT_API_URL;
}

export function setApiUrl(url: string) {
  if (url) setItem(STORAGE_KEY, url);
  else removeItem(STORAGE_KEY);
}

export function getStoredApiUrl(): string {
  return getItem(STORAGE_KEY) || DEFAULT_API_URL;
}

export function getStoredToken(): string | null {
  return getItem('YADETO_token');
}

function getToken(): string | null {
  return getItem('YADETO_token');
}

function setToken(token: string | null) {
  if (token) setItem('YADETO_token', token);
  else removeItem('YADETO_token');
}

export class OfflineError extends Error {
  constructor() {
    super('اینترنت شما قطع است. لطفاً اتصال خود را بررسی کنید.');
    this.name = 'OfflineError';
  }
}

export async function apiCall(action: string, body?: Record<string, unknown>): Promise<any> {
  if (typeof navigator !== 'undefined' && !navigator.onLine) {
    throw new OfflineError();
  }

  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };
  const token = getToken();
  if (token) headers['Authorization'] = `Bearer ${token}`;

  let res: Response;
  try {
    res = await fetch(getApiUrl(), {
      method: 'POST',
      headers,
      body: JSON.stringify({ action, ...body }),
    });
  } catch {
    if (typeof navigator !== 'undefined' && !navigator.onLine) {
      throw new OfflineError();
    }
    throw new Error('ارتباط با سرور برقرار نشد. لطفاً اینترنت خود را بررسی کنید.');
  }

  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new Error(data.error ?? `API error ${res.status}`);
  }
  return data;
}

// ─── Auth ─────────────────────────────────────────────────────
export async function otpSend(phone: string): Promise<{ code?: string; message: string; is_existing_user: boolean }> {
  const data = await apiCall('otp_send', { phone });
  return { code: data.code, message: data.message ?? 'کد ارسال شد', is_existing_user: data.is_existing_user ?? false };
}

function parseBoolFlag(v: unknown): boolean {
  return v === true || v === 1 || v === '1' || v === 'true';
}

function normalizeUser<T extends { is_admin?: unknown; coins?: unknown }>(u: T): T {
  return {
    ...u,
    is_admin: parseBoolFlag(u.is_admin),
    ...(u.coins !== undefined ? { coins: Number(u.coins) || 0 } : {}),
  };
}

export async function otpVerify(
  phone: string,
  code: string,
  fullName?: string,
  password?: string,
  giftCode?: string,
): Promise<{ token: string; user: AppUser; is_new_user: boolean }> {
  const data = await apiCall('otp_verify', {
    phone,
    code,
    full_name: fullName,
    password,
    ...(giftCode ? { gift_code: giftCode.trim().toUpperCase() } : {}),
  });
  setToken(data.session.access_token);
  return {
    token: data.session.access_token,
    user: normalizeUser(data.session.user),
    is_new_user: data.is_new_user,
  };
}

export async function passwordLogin(
  phone: string,
  password: string,
): Promise<{ token: string; user: AppUser }> {
  const data = await apiCall('password_login', { phone, password });
  setToken(data.session.access_token);
  return { token: data.session.access_token, user: normalizeUser(data.session.user) };
}

export async function setPassword(password: string): Promise<void> {
  await apiCall('set_password', { password });
}

export async function updateAccount(fullName: string): Promise<AppUser | null> {
  const data = await apiCall('update_account', { full_name: fullName });
  return data.user ? normalizeUser(data.user) : null;
}

export async function getMe(): Promise<AppUser | null> {
  try {
    const data = await apiCall('me');
    return data.user ? normalizeUser(data.user) : null;
  } catch {
    return null;
  }
}

export async function signOut(): Promise<void> {
  try { await apiCall('signout'); } catch {}
  setToken(null);
}

export function isAuthed(): boolean {
  return !!getToken();
}

// ─── Calendar sync (tasks / events / preferences) ─────────────
// Local-first: the app always keeps a local copy; these calls sync with the
// PHP backend when reachable. Failures never break the UI.
export async function calendarTasksListApi(): Promise<Record<string, unknown>[]> {
  return apiCall('calendar_tasks_list').then((d) => d.data ?? []);
}
export async function calendarTaskSaveApi(task: Record<string, unknown>): Promise<void> {
  await apiCall('calendar_task_save', { task });
}
export async function calendarTaskDeleteApi(id: string): Promise<void> {
  await apiCall('calendar_task_delete', { id });
}
export async function calendarEventsListApi(): Promise<Record<string, unknown>[]> {
  return apiCall('calendar_events_list').then((d) => d.data ?? []);
}
export async function calendarEventSaveApi(event: Record<string, unknown>): Promise<void> {
  await apiCall('calendar_event_save', { event });
}
export async function calendarEventDeleteApi(id: string): Promise<void> {
  await apiCall('calendar_event_delete', { id });
}
export async function calendarPrefsGetApi(): Promise<Record<string, unknown> | null> {
  return apiCall('calendar_prefs_get').then((d) => d.data ?? null);
}
export async function calendarPrefsSetApi(prefs: Record<string, unknown>): Promise<void> {
  await apiCall('calendar_prefs_set', { prefs });
}

// ─── AI proxy (assistant commands via the PHP backend) ────────
export interface AiProxyResult {
  content: string;
  model?: string;
}
export async function aiProxyApi(
  messages: { role: string; content: string }[],
  opts?: { model?: string; temperature?: number; responseFormatJson?: boolean },
): Promise<AiProxyResult> {
  const d = await apiCall('ai_proxy', {
    messages,
    model: opts?.model,
    temperature: opts?.temperature,
    response_format_json: opts?.responseFormatJson ?? false,
  });
  return { content: d.content ?? d.data?.content ?? '', model: d.model ?? d.data?.model };
}

// ─── Coins ─────────────────────────────────────────────────────
export async function coinsBalanceApi(): Promise<number> {
  return apiCall('coins_balance').then((d) => d.coins ?? 0);
}
export async function coinsDeductApi(amount: number, reason: string): Promise<{ coins: number } | null> {
  try {
    const d = await apiCall('coins_deduct', { amount, reason });
    return { coins: d.coins ?? 0 };
  } catch {
    return null;
  }
}

// ─── Plan Usage ──────────────────────────────────────────────
export async function incrementAiUsageApi(): Promise<number> {
  return apiCall('increment_ai_usage').then((d) => d.ai_assistant_usage_this_month ?? 0);
}
export async function incrementTemplateUsageApi(): Promise<number> {
  return apiCall('increment_template_usage').then((d) => d.template_usage_this_month ?? 0);
}
export async function usageGetApi(): Promise<{ plan_type: string; ai_assistant_usage_this_month: number; template_usage_this_month: number; expires_at: string | null; cycle_start: string | null }> {
  return apiCall('usage_get').then((d) => d);
}

// ─── Admin ────────────────────────────────────────────────────
export interface AppUser {
  id: string;
  phone: string;
  full_name: string;
  is_admin?: boolean;
  coins?: number;
  plan_type?: string;
  credits_remaining?: number;
  ai_assistant_usage_this_month?: number;
  template_usage_this_month?: number;
}

export interface AdminUserRow {
  id: string;
  phone: string;
  full_name: string;
  is_admin: boolean;
  coins: number;
  plan_type?: string;
  created_at: string;
}

export interface AdminSettings {
  sms_api_key: string;
  sms_pattern_code: string;
  sms_line_number: string;
  ai_api_url: string;
  ai_api_key: string;
  ai_models: string;
  web_search_api_key?: string;
  zarinpal_merchant_id: string;
  zarinpal_sandbox: boolean;
  bazaar_client_id: string;
  bazaar_client_secret: string;
  bazaar_refresh_token: string;
  basic_price_toman?: number;
  pro_price_toman?: number;
}

export async function plansPricingGetApi(): Promise<{ basic: number; pro: number }> {
  const res = await apiCall('plans_pricing_get');
  return {
    basic: Number(res?.basic) > 0 ? Number(res.basic) : 299000,
    pro: Number(res?.pro) > 0 ? Number(res.pro) : 599000,
  };
}

export interface AdminStats {
  users: number;
  tasks: number;
  events: number;
}

export async function adminUsersList(): Promise<AdminUserRow[]> {
  return apiCall('admin_users_list').then((d) =>
    Array.isArray(d.data) ? d.data.map((u: AdminUserRow) => normalizeUser(u)) : [],
  );
}

export async function adminUserCreate(p: {
  phone: string; password: string; full_name?: string; is_admin?: boolean;
}): Promise<string | null> {
  const d = await apiCall('admin_user_create', p);
  return d.data?.id ?? null;
}

export async function adminUserUpdate(id: string, patch: {
  full_name?: string; is_admin?: boolean; password?: string;
}): Promise<void> {
  await apiCall('admin_user_update', { id, ...patch });
}

export async function adminUserDelete(id: string): Promise<void> {
  await apiCall('admin_user_delete', { id });
}

export async function adminSettingsGet(): Promise<AdminSettings | null> {
  return apiCall('admin_settings_get').then((d) => d.data ?? null);
}

export async function adminSettingsUpdate(patch: Partial<AdminSettings>): Promise<void> {
  await apiCall('admin_settings_update', patch);
}

export async function aiTestApi(): Promise<{ success: boolean; message: string; response?: string }> {
  try {
    const data = await apiCall('ai_test');
    return { success: !!data.success, message: data.message ?? 'پاسخی دریافت نشد', response: data.response };
  } catch (err) {
    return { success: false, message: err instanceof Error ? err.message : 'خطا در اتصال' };
  }
}

export async function adminStatsGet(): Promise<AdminStats> {
  return apiCall('admin_stats').then((d) => d.data ?? { users: 0, tasks: 0, events: 0 });
}

export async function adminUserSetCoins(id: string, coins: number): Promise<void> {
  await apiCall('admin_user_set_coins', { id, coins });
}

export async function adminUserAddCoins(id: string, amount: number): Promise<void> {
  await apiCall('admin_user_add_coins', { id, amount });
}

export async function adminUserSetPlan(id: string, planId: string): Promise<void> {
  await apiCall('admin_user_set_plan', { id, plan_id: planId });
}

export interface GiftCodeRow {
  id: string;
  code: string;
  plan_id: 'basic' | 'pro';
  duration_days: number;
  max_uses: number;
  used_count: number;
  active: boolean;
  note: string;
  expires_at: string | null;
  created_at: string;
}

export async function adminGiftCodesList(): Promise<GiftCodeRow[]> {
  return apiCall('admin_gift_codes_list').then((d) => d.data ?? []);
}

export async function adminGiftCodeCreate(p: {
  code?: string;
  plan_id?: 'basic' | 'pro';
  duration_days?: number;
  max_uses?: number;
  note?: string;
}): Promise<GiftCodeRow | null> {
  const d = await apiCall('admin_gift_code_create', p);
  return d.data ?? null;
}

export async function adminGiftCodeToggle(id: string, active: boolean): Promise<void> {
  await apiCall('admin_gift_code_toggle', { id, active });
}

export async function adminGiftCodeDelete(id: string): Promise<void> {
  await apiCall('admin_gift_code_delete', { id });
}

export type NotificationTargetPage =
  | 'home'
  | 'calendar'
  | 'tasks'
  | 'notes'
  | 'assistant'
  | 'pricing'
  | 'account';

export interface InAppNotification {
  id: string;
  title: string;
  body: string;
  target_page: NotificationTargetPage;
  action_label: string | null;
  action_url: string | null;
  target_user_id: string | null;
  expires_at: string | null;
  created_at: string;
}

export interface AdminNotificationRow extends InAppNotification {
  target_phone?: string | null;
  read_count?: number | string;
}

export async function notificationsFetchApi(): Promise<InAppNotification[]> {
  const res = await apiCall('notifications_fetch');
  return Array.isArray(res) ? res : [];
}

export async function notificationsMarkReadApi(notificationId: string): Promise<void> {
  await apiCall('notifications_mark_read', { notification_id: notificationId });
}

export async function aiAgentNudgeApi(opts?: { includeLatest?: boolean }): Promise<InAppNotification | null> {
  const res = await apiCall('ai_agent_nudge', opts?.includeLatest ? { include_latest: true } : undefined);
  return res?.nudge ? (res.nudge as InAppNotification) : null;
}

export async function adminNotificationsList(): Promise<AdminNotificationRow[]> {
  const res = await apiCall('admin_notifications_list');
  return Array.isArray(res) ? res : [];
}

export async function adminNotificationSend(input: {
  title: string;
  body: string;
  target_page: NotificationTargetPage;
  action_label?: string | null;
  action_url?: string | null;
  target_phone?: string | null;
  expires_in_days?: number | null;
}): Promise<{ success: boolean; id: string }> {
  return apiCall('admin_notification_send', input);
}

export async function adminNotificationDelete(id: string): Promise<void> {
  await apiCall('admin_notification_delete', { id });
}

// ─── Zarinpal Payments ─────────────────────────────────────────
export interface CoinPackage {
  id: string;
  coins: number;
  price: number;
  label: string;
  popular?: boolean;
}

const ZARINPAL_CALLBACK_URL =
  import.meta.env.VITE_ZARINPAL_CALLBACK_URL ||
  'https://app.yadeto.site/payment/callback';

export async function coinPackagesApi(): Promise<CoinPackage[]> {
  return apiCall('coin_packages').then((d) => d.data ?? []);
}

export async function zarinpalRequestApi(packageId: string): Promise<{ redirect_url: string; authority: string; order_id: string }> {
  const d = await apiCall('zarinpal_request', { package_id: packageId, callback_url: ZARINPAL_CALLBACK_URL });
  if (!d.data) throw new Error('پاسخ درگاه پرداخت نامعتبر است');
  return d.data;
}

export async function zarinpalVerifyApi(authority: string, status: string): Promise<{ success: boolean; coins?: number; added?: number; ref_id?: string; already_paid?: boolean } | null> {
  try {
    const d = await apiCall('zarinpal_verify', { authority, status });
    return d;
  } catch {
    return null;
  }
}

export async function paymentCallbackApi(authority: string, status: string): Promise<{ success: boolean; status: string; order_id?: string; coins?: number; added?: number; ref_id?: string; already_paid?: boolean; message?: string } | null> {
  try {
    const d = await apiCall('payment_callback', { authority, status });
    return d;
  } catch {
    return null;
  }
}

export async function paymentStatusApi(orderId: string): Promise<{ success: boolean; status: string; order_id: string; coins: number; ref_id: string } | null> {
  try {
    const d = await apiCall('payment_status', { order_id: orderId });
    return d;
  } catch {
    return null;
  }
}

export async function coinOrdersListApi(): Promise<any[]> {
  return apiCall('coin_orders_list').then((d) => d.data ?? []);
}

// ─── Plan Purchase via Zarinpal ───────────────────────────────
export async function planPurchaseRequestApi(planId: string, durationMonths: number = 1): Promise<{ redirect_url: string; authority: string; order_id: string }> {
  const d = await apiCall('plan_request', { plan_id: planId, duration_months: durationMonths, callback_url: ZARINPAL_CALLBACK_URL });
  if (!d.data) throw new Error('پاسخ درگاه پرداخت نامعتبر است');
  return d.data;
}

// ─── Plan Transactions (user-facing) ──────────────────────────
export async function planTransactionsListApi(): Promise<any[]> {
  return apiCall('plan_transactions_list').then((d) => d.data ?? []);
}

// ─── Cafe Bazaar Purchase Verification ────────────────────────
export interface BazaarVerifyResult {
  success: boolean;
  plan_id?: string;
  duration_months?: number;
  expires_at?: string;
  already_processed?: boolean;
  message?: string;
}

export async function bazaarPurchaseVerifyApi(
  productId: string,
  purchaseToken: string,
): Promise<BazaarVerifyResult> {
 const d = await apiCall('bazaar_purchase_verify', { product_id: productId, purchase_token: purchaseToken });
  return { success: !!d.success, ...d.data };
}

// ─── Admin Subscriptions & Transactions ───────────────────────
export async function adminSubsListApi(): Promise<any[]> {
  return apiCall('admin_subs_list').then((d) => d.data ?? []);
}
export async function adminTransactionsListApi(): Promise<any[]> {
  return apiCall('admin_transactions_list').then((d) => d.data ?? []);
}
