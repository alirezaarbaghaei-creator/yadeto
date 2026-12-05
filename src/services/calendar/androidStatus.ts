import { isNativeApp } from '@/lib/capacitor';
import { getItem, setItem } from '@/lib/safeStorage';
import type { CalendarEvent, Task } from '@/types/calendar';
import { getVisibleTasksForDate, getTodaySchedule } from './schedulingEngine';
import { dateToJalali, formatJalali, getTodayISO, getTodayJalali, toFaDigits } from '@/utils/jalaliDate';
import { getYadetoStatusPlugin } from '@/services/yadetoStatusPlugin';

const STICKY_NOTIF_KEY = 'YADETO_sticky_status_notif';

export function isStickyStatusEnabled(): boolean {
  return getItem(STICKY_NOTIF_KEY) !== '0';
}

export function setStickyStatusEnabled(enabled: boolean): void {
  setItem(STICKY_NOTIF_KEY, enabled ? '1' : '0');
}

function buildDaySummary(
  isoDate: string,
  dateLabel: string,
  tasks: Task[],
  events: CalendarEvent[],
  workStart: string,
  workEnd: string,
) {
  const visible = getVisibleTasksForDate(tasks, isoDate);
  const pending = visible.filter((t) => t.status === 'pending');
  const dayEvents = events
    .filter((e) => e.date === isoDate)
    .sort((a, b) => a.startTime.localeCompare(b.startTime));

  const schedule = getTodaySchedule(events, visible, workStart, workEnd);

  const summaryParts = [
    `${toFaDigits(String(pending.length))} کار مانده`,
    `${toFaDigits(String(dayEvents.length))} رویداد`,
  ];

  const detailLines: string[] = [];
  for (const item of schedule.items.slice(0, 4)) {
    detailLines.push(`• ${toFaDigits(item.time)} — ${item.title}`);
  }
  if (detailLines.length < 4) {
    for (const t of pending.filter((x) => !x.dueTime).slice(0, 4 - detailLines.length)) {
      detailLines.push(`• ${t.title}`);
    }
  }

  return {
    dateLabel,
    summaryLine: summaryParts.join(' • '),
    detailsText: detailLines.join('\n'),
  };
}

export async function syncAndroidStatusAndWidgets(
  tasks: Task[],
  events: CalendarEvent[],
  workStart = '08:00',
  workEnd = '20:00',
): Promise<void> {
  if (!isNativeApp()) return;

  try {
    const plugin = getYadetoStatusPlugin();
    if (!plugin) return;

    const today = getTodayJalali();
    const todayISO = getTodayISO();
    const todaySummary = buildDaySummary(
      todayISO,
      formatJalali(today, 'full'),
      tasks,
      events,
      workStart,
      workEnd,
    );

    // Precompute the next 14 days so midnight rollover updates both the Jalali date
    // and that day's real tasks/events without needing to reopen the app.
    const dailySchedules: Record<string, { dateLabel: string; summaryLine: string; detailsText: string }> = {};
    const base = new Date();
    for (let offset = 0; offset < 14; offset++) {
      const d = new Date(base.getFullYear(), base.getMonth(), base.getDate() + offset);
      const iso = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
      const j = dateToJalali(d);
      dailySchedules[iso] = buildDaySummary(
        iso,
        formatJalali(j, 'full'),
        tasks,
        events,
        workStart,
        workEnd,
      );
    }

    await plugin.updateStatus({
      dateLabel: todaySummary.dateLabel,
      summaryLine: todaySummary.summaryLine,
      detailsText: todaySummary.detailsText,
      stickyEnabled: isStickyStatusEnabled(),
      dailySchedulesJson: JSON.stringify(dailySchedules),
    });
  } catch (err) {
    console.warn('[YadetoStatus] sync failed', err);
  }
}
