import { Suspense, lazy, useCallback, useEffect, useState } from 'react';
import { AnimatePresence, motion } from 'framer-motion';
import { Bell, ArrowLeft, ExternalLink, X } from 'lucide-react';
import { App as CapacitorApp } from '@capacitor/app';
import { Browser } from '@capacitor/browser';
import { Sidebar, BottomNav } from '@/components/Navigation';
import { MobileHeader } from '@/components/MobileHeader';
import { Dashboard } from '@/pages/Dashboard';
import { UpgradeModal } from '@/components/UpgradeModal';
import { QuickAddModal } from '@/components/QuickAddModal';
import { AlarmOverlay } from '@/components/AlarmOverlay';

const CalendarPage = lazy(() => import('@/pages/CalendarPage').then((m) => ({ default: m.CalendarPage })));
const TasksPage = lazy(() => import('@/pages/TasksPage').then((m) => ({ default: m.TasksPage })));
const NotesPage = lazy(() => import('@/pages/NotesPage').then((m) => ({ default: m.NotesPage })));
const AssistantPage = lazy(() => import('@/pages/AssistantPage').then((m) => ({ default: m.AssistantPage })));
const AuthPage = lazy(() => import('@/pages/AuthPage').then((m) => ({ default: m.AuthPage })));
const AdminPage = lazy(() => import('@/pages/AdminPage').then((m) => ({ default: m.AdminPage })));
const AccountPage = lazy(() => import('@/pages/AccountPage').then((m) => ({ default: m.AccountPage })));
const PricingPage = lazy(() => import('@/pages/PricingPage').then((m) => ({ default: m.PricingPage })));
const PaymentCallback = lazy(() => import('@/pages/PaymentCallback').then((m) => ({ default: m.PaymentCallback })));
const PaymentResult = lazy(() => import('@/pages/PaymentResult').then((m) => ({ default: m.PaymentResult })));
import { startReminderWatcher, requestNotificationPermissions, syncNativeAlarms, consumeNotificationCompletedTasks } from '@/services/calendar/notifications';
import { syncAndroidStatusAndWidgets } from '@/services/calendar/androidStatus';
import { useAppStore } from '@/store/appStore';
import { useAuthStore } from '@/store/authStore';
import { useCalendarStore } from '@/store/calendarStore';
import { useDeepLinks, parseDeepLink } from '@/hooks/useDeepLinks';
import { initPushNotifications, cleanupPushNotifications } from '@/services/pushNotifications';
import { IntroTour, INTRO_SEEN_KEY } from '@/components/IntroTour';
import { getItem as getStoredItem, setItem as setStoredItem } from '@/lib/safeStorage';
import { installDiagnostics } from '@/services/diagnostics';
import { isNativeApp } from '@/lib/capacitor';
import { getYadetoStatusPlugin } from '@/services/yadetoStatusPlugin';
import {
  aiAgentNudgeApi,
  getStoredApiUrl,
  getStoredToken,
  notificationsFetchApi,
  notificationsMarkReadApi,
  type InAppNotification,
} from '@/lib/api';

const PAGE_LABELS: Record<string, string> = {
  home: 'داشبورد',
  calendar: 'تقویم',
  tasks: 'کارها',
  notes: 'یادداشت‌ها',
  assistant: 'دستیار هوشمند',
  pricing: 'خرید اشتراک',
  account: 'حساب کاربری',
};

// Install the global error capture at module load, before React mounts, so early
// failures are recorded too. Safe to call repeatedly.
installDiagnostics();

function AppShell() {
  const currentPage = useAppStore((s) => s.currentPage);
  const setPage = useAppStore((s) => s.setPage);
  const session = useAuthStore((s) => s.session);
  const user = useAuthStore((s) => s.user);
  const loading = useAuthStore((s) => s.loading);
  const restoreSession = useAuthStore((s) => s.restoreSession);
  const refresh = useCalendarStore((s) => s.refresh);
  const loaded = useCalendarStore((s) => s.loaded);
  const tasks = useCalendarStore((s) => s.tasks);
  const events = useCalendarStore((s) => s.events);
  const preferences = useCalendarStore((s) => s.preferences);

  const [inAppNotifs, setInAppNotifs] = useState<InAppNotification[]>([]);

  const consumeNativeNotifRoute = useCallback(async () => {
    if (!isNativeApp()) return;
    try {
      const plugin = getYadetoStatusPlugin();
      const pending = await plugin?.consumePendingNotifRoute?.();
      if (pending?.targetPage) {
        setPage(pending.targetPage as Parameters<typeof setPage>[0]);
      }
      if (pending?.notifId) {
        setInAppNotifs((prev) => prev.filter((n) => n.id !== pending.notifId));
        void notificationsMarkReadApi(pending.notifId).catch(() => {});
      }
    } catch {
      // Ignore on unsupported platforms
    }
  }, [setPage]);

  const fetchInAppNotifs = useCallback(async () => {
    const authState = useAuthStore.getState();
    if (!authState.session) return;
    try {
      const items = await notificationsFetchApi();
      setInAppNotifs(items);
      if (isNativeApp() && items.length > 0) {
        const plugin = getYadetoStatusPlugin();
        if (plugin?.showAdminNotification) {
          const uid = authState.user?.id ?? '';
          for (const item of items) {
            void plugin.showAdminNotification({
              id: item.id,
              title: item.title,
              body: item.body,
              targetPage: item.target_page || 'home',
              actionLabel: item.action_label || undefined,
              actionUrl: item.action_url || undefined,
              userId: uid,
            }).catch(() => {});
          }
        }
      }

      // Proactive AI Agent Nudge when online and enabled (client throttled to 30m; server enforces 4h cooldown)
      const nudgesEnabled = getStoredItem('YADETO_ai_nudges_enabled') !== '0';
      if (nudgesEnabled && (typeof navigator === 'undefined' || navigator.onLine)) {
        const lastCheck = Number(getStoredItem('YADETO_last_ai_nudge_check') || '0');
        if (Date.now() - lastCheck >= 30 * 60 * 1000) {
          setStoredItem('YADETO_last_ai_nudge_check', String(Date.now()));
          const nudge = await aiAgentNudgeApi().catch(() => null);
          if (nudge) {
            try {
              const todayStr = new Date().toISOString().slice(0, 10);
              setStoredItem(
                'YADETO_daily_ai_message',
                JSON.stringify({ date: todayStr, title: nudge.title, body: nudge.body }),
              );
              window.dispatchEvent(new CustomEvent('yadeto:daily-ai-message'));
            } catch {
              /* ignore */
            }
            if (isNativeApp()) {
              void getYadetoStatusPlugin()?.showAdminNotification?.({
                id: nudge.id,
                title: nudge.title,
                body: nudge.body,
                targetPage: nudge.target_page || 'home',
                actionLabel: nudge.action_label || 'مشاهده در یادتو',
                userId: authState.user?.id ?? '',
              }).catch(() => {});
            } else {
              setInAppNotifs((prev) => (prev.some((x) => x.id === nudge.id) ? prev : [nudge, ...prev]));
            }
          }
        }
      }
    } catch {
      // Offline or session expired: ignore silently
    }
  }, []);

  useEffect(() => {
    if (isNativeApp()) {
      const token = session?.access_token || getStoredToken() || '';
      const uid = user?.id || '';
      void getYadetoStatusPlugin()?.setAuthContext?.({
        apiUrl: getStoredApiUrl(),
        token: session && uid ? token : '',
        userId: session && uid ? uid : '',
      }).catch(() => {});
      void getYadetoStatusPlugin()?.setAiNudgesEnabled?.({
        enabled: getStoredItem('YADETO_ai_nudges_enabled') !== '0',
      }).catch(() => {});
    }

    if (!session || !user?.id) {
      setInAppNotifs([]);
      return;
    }

    void consumeNativeNotifRoute();
    void fetchInAppNotifs();
    const timer = window.setInterval(() => {
      void fetchInAppNotifs();
    }, 60_000);
    const onVis = () => {
      if (document.visibilityState === 'visible') {
        void consumeNativeNotifRoute();
        void fetchInAppNotifs();
      }
    };
    document.addEventListener('visibilitychange', onVis);

    let appStateHandle: { remove: () => Promise<void> } | null = null;
    if (isNativeApp()) {
      CapacitorApp.addListener('appStateChange', ({ isActive }) => {
        if (isActive) {
          void consumeNativeNotifRoute();
          void fetchInAppNotifs();
        }
      }).then((h) => {
        appStateHandle = h;
      }).catch(() => {});
    }

    return () => {
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', onVis);
      void appStateHandle?.remove();
    };
  }, [session, user?.id, fetchInAppNotifs, consumeNativeNotifRoute]);

  const dismissNotif = useCallback(async (id: string) => {
    setInAppNotifs((prev) => prev.filter((n) => n.id !== id));
    try {
      await notificationsMarkReadApi(id);
    } catch {
      // Best-effort mark-read
    }
  }, []);

  const handleOpenNotifTarget = useCallback(async (n: InAppNotification) => {
    setInAppNotifs((prev) => prev.filter((item) => item.id !== n.id));
    if (n.action_url) {
      const url = n.action_url.trim();
      if (isNativeApp()) {
        void Browser.open({ url }).catch(() => {
          window.open(url, '_blank', 'noopener,noreferrer');
        });
      } else {
        window.open(url, '_blank', 'noopener,noreferrer');
      }
    } else {
      setPage(n.target_page || 'home');
    }
    try {
      await notificationsMarkReadApi(n.id);
    } catch {
      // Best-effort mark-read
    }
  }, [setPage]);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      void syncAndroidStatusAndWidgets(
        tasks,
        events,
        preferences?.workStart ?? '08:00',
        preferences?.workEnd ?? '20:00',
      );
      const defaultMin = preferences?.defaultReminder ?? 15;
      const enabled = preferences?.notificationsEnabled !== false;
      const items = [
        ...tasks
          .filter((t) => t.status === 'pending' && t.dueTime)
          .map((t) => ({
            id: t.id,
            title: t.title,
            date: t.dueDate,
            time: t.dueTime,
            reminder: t.reminder ?? -1,
            kind: 'task' as const,
          })),
        ...events.map((e) => ({
          id: e.id,
          title: e.title,
          date: e.date,
          time: e.startTime,
          reminder: e.reminder ?? defaultMin,
          kind: 'event' as const,
        })),
      ];
      void syncNativeAlarms(items, enabled);
    }, 250);
    return () => window.clearTimeout(timer);
  }, [tasks, events, preferences]);

  // Keep date, time, persistent notification, and notification-completed tasks in sync
  useEffect(() => {
    const syncCompletedFromNotif = async () => {
      const doneIds = await consumeNotificationCompletedTasks();
      if (doneIds.length > 0) {
        const st = useCalendarStore.getState();
        for (const id of doneIds) {
          const task = st.tasks.find((t) => t.id === id);
          if (task && task.status !== 'completed') {
            st.toggleTask(id);
          }
        }
      }
    };

    const handleClockTick = () => {
      void syncCompletedFromNotif();
      const st = useCalendarStore.getState();
      void syncAndroidStatusAndWidgets(
        st.tasks,
        st.events,
        st.preferences?.workStart ?? '08:00',
        st.preferences?.workEnd ?? '20:00',
      );
    };

    void syncCompletedFromNotif();

    // Sync every minute on device clock
    const interval = setInterval(handleClockTick, 60_000);

    // Sync immediately when app returns to foreground from background
    const handleVisibility = () => {
      if (document.visibilityState === 'visible') {
        handleClockTick();
      }
    };
    document.addEventListener('visibilitychange', handleVisibility);

    return () => {
      clearInterval(interval);
      document.removeEventListener('visibilitychange', handleVisibility);
    };
  }, []);

  // Track whether we're showing a standalone payment page (not part of the SPA)
  const [paymentView, setPaymentView] = useState<'callback' | 'result' | null>(() => {
    const path = window.location.pathname;
    if (path === '/payment/callback') return 'callback';
    if (path === '/payment/result') return 'result';
    return null;
  });

  // First-run onboarding: shown once before the login page, then remembered
  // in safeStorage (memory fallback on WebViews where localStorage is blocked).
  const [introSeen, setIntroSeen] = useState(() => getStoredItem(INTRO_SEEN_KEY) === '1');

  const handleIntroDone = () => {
    setStoredItem(INTRO_SEEN_KEY, '1');
    setIntroSeen(true);
  };

  useEffect(() => {
    restoreSession();
  }, [restoreSession]);

  // Request notification permission on startup so sticky status bar & alarms work immediately
  useEffect(() => {
    requestNotificationPermissions()
      .then((granted) => {
        if (granted) {
          const st = useCalendarStore.getState();
          void syncAndroidStatusAndWidgets(
            st.tasks,
            st.events,
            st.preferences?.workStart ?? '08:00',
            st.preferences?.workEnd ?? '20:00',
          );
        }
      })
      .catch(() => {});
  }, []);

  // Initialize FCM push notifications on native (Android) builds.
  useEffect(() => {
    initPushNotifications().catch((err) => {
      console.error('[SmartCalendar] Push init failed', err);
    });
    return () => {
      cleanupPushNotifications().catch(() => {});
    };
  }, []);

  // Watch tasks & events for due reminder alarms & notifications
  useEffect(() => {
    return startReminderWatcher(() => {
      const state = useCalendarStore.getState();
      const prefs = state.preferences;
      if (prefs && prefs.notificationsEnabled === false) return [];
      const defaultMin = prefs?.defaultReminder ?? 15;
      const items = [
        ...state.tasks
          .filter((t) => t.status === 'pending' && t.dueTime)
          .map((t) => ({
            id: t.id,
            title: t.title,
            date: t.dueDate,
            time: t.dueTime,
            reminder: t.reminder ?? defaultMin,
            kind: 'task' as const,
          })),
        ...state.events.map((e) => ({
          id: e.id,
          title: e.title,
          date: e.date,
          time: e.startTime,
          reminder: e.reminder ?? defaultMin,
          kind: 'event' as const,
        })),
      ];
      return items;
    });
  }, []);

  // Load calendar data (local-first; cloud sync kicks in when a session exists)
  useEffect(() => {
    if (!loaded) {
      refresh().catch((err) => {
        console.warn('[SmartCalendar] calendar refresh failed', err);
      });
    }
  }, [loaded, refresh]);

  // Handle deep links from Capacitor (Android)
  useDeepLinks((url) => {
    const parsed = parseDeepLink(url);
    if (!parsed) return;
    let { pathname, search } = parsed;

    // Normalize YADETO://payment/callback → /payment/callback
    if (pathname === '/callback') pathname = '/payment/callback';
    if (pathname === '/result') pathname = '/payment/result';

    if (pathname === '/payment/callback') {
      const queryString = search.toString();
      const newUrl = queryString ? `/payment/callback?${queryString}` : '/payment/callback';
      window.history.replaceState({}, '', newUrl);
      setPaymentView('callback');
    } else if (pathname === '/payment/result') {
      const orderId = search.get('order_id');
      const newUrl = orderId
        ? `/payment/result?order_id=${orderId}`
        : '/payment/result';
      window.history.replaceState({}, '', newUrl);
      setPaymentView('result');
    }
  });

  // Handle Android back button
  useEffect(() => {
    let listener: { remove: () => Promise<void> } | null = null;
    try {
      CapacitorApp.addListener('backButton', () => {
        // If we're on a sub-page, go back to home
        if (currentPage !== 'home') {
          setPage('home');
        } else {
          // On home, exit the app
          CapacitorApp.exitApp().catch((error: unknown) => {
            console.error('[SmartCalendar] app exit failed', error);
          });
        }
      })
        .then((l) => { listener = l; })
        .catch((error: unknown) => {
          console.error('[SmartCalendar] back-button listener unavailable', error);
        });
    } catch (error) {
      console.error('[SmartCalendar] back-button initialization failed', error);
    }

    return () => {
      if (listener) listener.remove().catch(() => {});
    };
  }, [currentPage, setPage]);

  // Payment callback route: standalone page, no auth required
  if (paymentView === 'callback') {
    return (
      <Suspense fallback={<div className="min-h-screen bg-surface" />}>
        <PaymentCallback onDone={(oid) => {
          const newUrl = oid ? `/payment/result?order_id=${oid}` : '/payment/result';
          window.history.replaceState({}, '', newUrl);
          setPaymentView('result');
        }} />
      </Suspense>
    );
  }

  // Payment result route: standalone page, no auth required
  if (paymentView === 'result') {
    return (
      <Suspense fallback={<div className="min-h-screen bg-surface" />}>
        <PaymentResult onDone={() => {
          window.history.replaceState({}, '', '/');
          setPaymentView(null);
        }} />
      </Suspense>
    );
  }

  if (loading) {
    return (
      <div className="min-h-screen flex flex-col items-center justify-center bg-gradient-to-br from-slate-950 via-primary-950 to-slate-900 p-6 relative overflow-hidden">
        {/* Ambient glowing blobs */}
        <div className="pointer-events-none absolute -top-24 -right-24 h-72 w-72 rounded-full bg-primary-600/25 blur-3xl animate-pulse" />
        <div className="pointer-events-none absolute -bottom-24 -left-24 h-72 w-72 rounded-full bg-accent-500/20 blur-3xl animate-pulse" />

        <div className="relative flex flex-col items-center">
          {/* Orbiting ring */}
          <div className="relative flex h-28 w-28 items-center justify-center">
            <motion.div
              animate={{ rotate: 360 }}
              transition={{ repeat: Infinity, duration: 2.6, ease: 'linear' }}
              className="absolute inset-0 rounded-full border-2 border-transparent border-t-accent-400 border-r-primary-400"
            />
            <motion.div
              animate={{ rotate: -360 }}
              transition={{ repeat: Infinity, duration: 4, ease: 'linear' }}
              className="absolute inset-2 rounded-full border border-transparent border-b-primary-300/60 border-l-accent-300/60"
            />
            <motion.img
              src="/logo.png"
              alt="Yadeto"
              animate={{ scale: [1, 1.06, 1] }}
              transition={{ repeat: Infinity, duration: 2, ease: 'easeInOut' }}
              className="h-16 w-16 rounded-2xl object-cover shadow-2xl shadow-primary-500/40 bg-white"
            />
          </div>

          <motion.h2
            initial={{ opacity: 0, y: 8 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ delay: 0.15 }}
            className="mt-6 text-2xl font-black tracking-tight bg-gradient-to-l from-white via-primary-200 to-accent-300 bg-clip-text text-transparent"
          >
            یادتو
          </motion.h2>
          <p className="mt-1.5 text-xs font-medium text-slate-300/80">
            در حال آماده‌سازی دستیار و تقویم هوشمند...
          </p>

          {/* Animated shimmer progress bar */}
          <div className="mt-5 h-1.5 w-44 overflow-hidden rounded-full bg-white/10">
            <motion.div
              animate={{ x: ['-100%', '200%'] }}
              transition={{ repeat: Infinity, duration: 1.4, ease: 'easeInOut' }}
              className="h-full w-1/2 rounded-full bg-gradient-to-r from-primary-400 via-accent-400 to-primary-400"
            />
          </div>
        </div>
      </div>
    );
  }

  if (!session) {
    // First launch: multi-step intro first, login page only after it's done
    // (or skipped). The seen-flag makes sure it never shows a second time.
    if (!introSeen) {
      return <IntroTour onDone={handleIntroDone} />;
    }
    return (
      <Suspense fallback={<div className="min-h-screen bg-surface" />}>
        <AuthPage />
      </Suspense>
    );
  }

  const pages: Record<string, React.ReactNode> = {
    home: <Dashboard />,
    calendar: <CalendarPage />,
    tasks: <TasksPage />,
    notes: <NotesPage />,
    assistant: <AssistantPage />,
    admin: user?.is_admin ? <AdminPage /> : <Dashboard />,
    account: <AccountPage />,
    pricing: <PricingPage />,
  };

  return (
    <div className="min-h-screen bg-surface">
      {/* Ambient background blobs */}
      <div className="fixed inset-0 overflow-hidden pointer-events-none">
        <div className="absolute -top-40 -right-40 h-96 w-96 rounded-full bg-primary-200/25 blur-3xl" />
        <div className="absolute top-1/2 -left-40 h-96 w-96 rounded-full bg-accent-200/20 blur-3xl" />
        <div className="absolute bottom-0 right-1/3 h-80 w-80 rounded-full bg-primary-100/30 blur-3xl" />
      </div>

      <Sidebar />
      <MobileHeader />

      <main className="relative lg:mr-72">
        <div className="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8 py-5 sm:py-7 pb-32 lg:pb-10">
          <AnimatePresence mode="wait">
            <motion.div
              key={currentPage}
              initial={{ opacity: 0, y: 12 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -8 }}
              transition={{ duration: 0.22, ease: [0.22, 1, 0.36, 1] }}
            >
              <Suspense
                fallback={
                  <div className="flex min-h-[40vh] items-center justify-center">
                    <div className="h-7 w-7 animate-spin rounded-full border-2 border-primary-200 border-t-primary-600" />
                  </div>
                }
              >
                {pages[currentPage] ?? <Dashboard />}
              </Suspense>
            </motion.div>
          </AnimatePresence>
        </div>
      </main>

      <BottomNav />
      <QuickAddModal />
      <UpgradeModal />
      <AlarmOverlay />

      <AnimatePresence>
        {inAppNotifs.length > 0 && (
          <motion.div
            key={inAppNotifs[0].id}
            initial={{ opacity: 0, y: -24, scale: 0.96 }}
            animate={{ opacity: 1, y: 0, scale: 1 }}
            exit={{ opacity: 0, y: -16, scale: 0.96 }}
            transition={{ duration: 0.22 }}
            className="fixed top-3 inset-x-3 z-50 pointer-events-none lg:mr-72"
          >
            <div className="mx-auto max-w-lg pointer-events-auto rounded-2xl border border-primary-200/80 bg-white/95 p-4 shadow-xl backdrop-blur-md">
              <div className="flex items-start gap-3">
                <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-primary-600 to-accent-600 text-white shadow-sm">
                  <Bell className="h-5 w-5" />
                </div>
                <div className="min-w-0 flex-1">
                  <div className="flex items-center justify-between gap-2">
                    <h4 className="text-sm font-bold text-slate-900 truncate">
                      {inAppNotifs[0].title}
                    </h4>
                    {inAppNotifs.length > 1 && (
                      <span className="shrink-0 rounded-full bg-primary-50 px-2 py-0.5 text-[11px] font-semibold text-primary-700">
                        +{inAppNotifs.length - 1} اعلان دیگر
                      </span>
                    )}
                  </div>
                  <p className="mt-1 text-xs leading-relaxed text-slate-600 whitespace-pre-line">
                    {inAppNotifs[0].body}
                  </p>
                  <div className="mt-3 flex flex-wrap items-center gap-2">
                    <button
                      type="button"
                      onClick={() => void handleOpenNotifTarget(inAppNotifs[0])}
                      className="inline-flex items-center gap-1.5 rounded-xl bg-primary-600 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-primary-700 transition-colors"
                    >
                      <span>
                        {inAppNotifs[0].action_label ||
                          (inAppNotifs[0].action_url
                            ? 'باز کردن لینک'
                            : `رفتن به ${PAGE_LABELS[inAppNotifs[0].target_page] ?? 'برنامه'}`)}
                      </span>
                      {inAppNotifs[0].action_url ? (
                        <ExternalLink className="h-3.5 w-3.5" />
                      ) : (
                        <ArrowLeft className="h-3.5 w-3.5" />
                      )}
                    </button>
                    <button
                      type="button"
                      onClick={() => void dismissNotif(inAppNotifs[0].id)}
                      className="rounded-xl bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-200 transition-colors"
                    >
                      متوجه شدم
                    </button>
                  </div>
                </div>
                <button
                  type="button"
                  onClick={() => void dismissNotif(inAppNotifs[0].id)}
                  aria-label="بستن اعلان"
                  className="shrink-0 rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600"
                >
                  <X className="h-4 w-4" />
                </button>
              </div>
            </div>
          </motion.div>
        )}
      </AnimatePresence>
    </div>
  );
}

// Kept as a thin wrapper so the root stays a stable mount point.
function App() {
  return <AppShell />;
}

export default App;
