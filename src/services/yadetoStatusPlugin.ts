import { registerPlugin } from '@capacitor/core';
import { isNativeApp } from '@/lib/capacitor';

export interface YadetoAlarmPermissions {
  notifications: boolean;
  exactAlarm: boolean;
  batteryIgnored: boolean;
  fullScreenIntent: boolean;
  canDrawOverlays: boolean;
  allGranted: boolean;
}

export interface ScheduleAlarmResult {
  scheduled: boolean;
  method: string;
  canExact: boolean;
  notificationsEnabled: boolean;
  triggerAtMs: number;
}

export interface NativeAlarmDiagnostics {
  persistedCount: number;
  alarms: { alarmId: number; title: string; triggerAtMillis: number; kind: string }[];
  lastScheduleMethod: string;
  lastFiredTitle: string;
  lastFiredExpectedMs: number;
  lastFiredActualMs: number;
}

export interface YadetoStatusPluginApi {
  updateStatus: (opts: {
    dateLabel: string;
    summaryLine: string;
    detailsText: string;
    stickyEnabled: boolean;
    dailySchedulesJson?: string;
  }) => Promise<void>;
  saveAlarmPrefs: (opts: { soundId: string; vibrate: boolean }) => Promise<void>;
  scheduleAlarm: (opts: {
    alarmId: number;
    title: string;
    body: string;
    triggerAtMs: number;
    soundId: string;
    vibrate: boolean;
    itemId?: string;
    kind?: string;
  }) => Promise<ScheduleAlarmResult>;
  cancelAlarm: (opts: { alarmId: number }) => Promise<void>;
  stopActiveAlarm: () => Promise<void>;
  consumeCompletedTasks: () => Promise<{ ids?: string[] }>;
  checkAlarmPermissions: () => Promise<YadetoAlarmPermissions>;
  requestAlarmPermission: (opts: { type: string }) => Promise<void>;
  getAlarmDiagnostics: () => Promise<NativeAlarmDiagnostics>;
  startSpeechListening: () => Promise<void>;
  stopSpeechListening: () => Promise<void>;
  setAuthContext: (opts: { apiUrl: string; token: string; userId: string }) => Promise<void>;
  setAiNudgesEnabled: (opts: { enabled: boolean }) => Promise<void>;
  showAdminNotification: (opts: {
    id: string;
    title: string;
    body: string;
    targetPage: string;
    actionLabel?: string;
    actionUrl?: string;
    userId?: string;
  }) => Promise<void>;
  consumePendingNotifRoute: () => Promise<{ targetPage?: string; notifId?: string }>;
  addListener: (
    eventName: 'speechPartial' | 'speechResult' | 'speechEnd' | 'speechError',
    listenerFunc: (data: { text?: string; code?: number }) => void,
  ) => Promise<{ remove: () => Promise<void> }>;
}

let cachedPlugin: YadetoStatusPluginApi | null = null;

/**
 * Returns a plain-object wrapper around Capacitor's YadetoStatus native plugin
 * (registered via registerPlugin so it works in Capacitor 8 without relying on
 * window.Capacitor.Plugins and without exposing a raw Proxy thenable).
 */
export function getYadetoStatusPlugin(): YadetoStatusPluginApi | null {
  if (!isNativeApp()) return null;
  if (cachedPlugin) return cachedPlugin;

  try {
    const raw = registerPlugin<YadetoStatusPluginApi>('YadetoStatus');
    cachedPlugin = {
      updateStatus: (opts) => raw.updateStatus(opts),
      saveAlarmPrefs: (opts) => raw.saveAlarmPrefs(opts),
      scheduleAlarm: (opts) => raw.scheduleAlarm(opts),
      cancelAlarm: (opts) => raw.cancelAlarm(opts),
      stopActiveAlarm: () => raw.stopActiveAlarm(),
      consumeCompletedTasks: () => raw.consumeCompletedTasks(),
      checkAlarmPermissions: () => raw.checkAlarmPermissions(),
      requestAlarmPermission: (opts) => raw.requestAlarmPermission(opts),
      getAlarmDiagnostics: () => raw.getAlarmDiagnostics(),
      startSpeechListening: () => raw.startSpeechListening(),
      stopSpeechListening: () => raw.stopSpeechListening(),
      setAuthContext: (opts) => raw.setAuthContext(opts),
      setAiNudgesEnabled: (opts) => raw.setAiNudgesEnabled(opts),
      showAdminNotification: (opts) => raw.showAdminNotification(opts),
      consumePendingNotifRoute: () => raw.consumePendingNotifRoute(),
      addListener: (eventName, listenerFunc) => raw.addListener(eventName, listenerFunc),
    };
    return cachedPlugin;
  } catch {
    return null;
  }
}
