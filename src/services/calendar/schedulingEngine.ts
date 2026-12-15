/**
 * Scheduling engine — finds free time slots and builds today's schedule.
 * Pure functions, fully offline.
 */
import type { Task, CalendarEvent, Holiday, TimeSlot, FreeTimeResult, MJalaliDate } from '@/types/calendar';
import {
  toGregorian,
  getDayOfWeek,
  isFriday,
  getJalaliWeekdayName,
  formatJalali,
  toFaDigits,
  addJalaliDays,
  getTodayJalali,
  gregorianToISO,
  isoToJalali,
} from '@/utils/jalaliDate';

interface SchedulingParams {
  events: CalendarEvent[];
  tasks: Task[];
  holidays: Holiday[];
  workStart: string;
  workEnd: string;
  workDays: number[];
  durationMinutes: number;
  startDate?: MJalaliDate;
  daysAhead?: number;
}

function timeToMinutes(time: string): number {
  const [h, m] = time.split(':').map(Number);
  return h * 60 + m;
}

function minutesToTime(minutes: number): string {
  const h = Math.floor(minutes / 60);
  const m = minutes % 60;
  return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
}

function isoDay(raw?: string | null): string {
  return raw ? raw.slice(0, 10) : '';
}

function getEventsForDate(events: CalendarEvent[], gregorianDate: string): CalendarEvent[] {
  return getVisibleEventsForDate(events, gregorianDate).sort(
    (a, b) => timeToMinutes(a.startTime) - timeToMinutes(b.startTime),
  );
}

function getPendingTasksForDate(tasks: Task[], gregorianDate: string): Task[] {
  return getVisibleTasksForDate(tasks, gregorianDate)
    .filter((t) => t.status === 'pending' && t.dueTime)
    .sort((a, b) => timeToMinutes(a.dueTime!) - timeToMinutes(b.dueTime!));
}

function dateToGregorianISO(jalali: MJalaliDate): string {
  return gregorianToISO(toGregorian(jalali.year, jalali.month, jalali.day));
}

function isHolidayForDate(holidays: Holiday[], gregorianDate: string): Holiday | null {
  return holidays.find((h) => h.gregorianDate === gregorianDate && h.isOfficialHoliday) || null;
}

export function findFreeSlots(params: SchedulingParams): FreeTimeResult {
  const {
    events,
    tasks,
    holidays,
    workStart,
    workEnd,
    workDays,
    durationMinutes,
    startDate = getTodayJalali(),
    daysAhead = 7,
  } = params;

  const slots: TimeSlot[] = [];
  const workStartMin = timeToMinutes(workStart);
  const workEndMin = timeToMinutes(workEnd);
  let totalFreeMinutes = 0;

  for (let i = 0; i < daysAhead; i++) {
    const date = addJalaliDays(startDate, i);
    const dow = getDayOfWeek(date.year, date.month, date.day);
    const gregorianDate = dateToGregorianISO(date);
    const holiday = isHolidayForDate(holidays, gregorianDate);

    if (isFriday(date) || !workDays.includes(dow) || holiday) continue;

    const busySlots: { start: number; end: number }[] = [];
    for (const event of getEventsForDate(events, gregorianDate)) {
      const start = timeToMinutes(event.startTime);
      const end = event.endTime ? timeToMinutes(event.endTime) : start + 60;
      busySlots.push({ start, end });
    }

    for (const task of getPendingTasksForDate(tasks, gregorianDate)) {
      const start = timeToMinutes(task.dueTime!);
      const end = start + (task.duration || 60);
      busySlots.push({ start, end });
    }

    busySlots.sort((a, b) => a.start - b.start);

    const merged: { start: number; end: number }[] = [];
    for (const slot of busySlots) {
      if (merged.length > 0 && slot.start <= merged[merged.length - 1].end) {
        merged[merged.length - 1].end = Math.max(merged[merged.length - 1].end, slot.end);
      } else {
        merged.push({ ...slot });
      }
    }

    let currentTime = workStartMin;
    for (const busy of merged) {
      if (busy.start - currentTime >= durationMinutes) {
        const slotDuration = busy.start - currentTime;
        slots.push({
          date: gregorianDate,
          startTime: minutesToTime(currentTime),
          endTime: minutesToTime(busy.start),
          duration: slotDuration,
          jalaliDate: formatJalali(date, 'long'),
          weekdayName: getJalaliWeekdayName(date),
        });
        totalFreeMinutes += slotDuration;
      }
      currentTime = Math.max(currentTime, busy.end);
    }

    if (workEndMin - currentTime >= durationMinutes) {
      const slotDuration = workEndMin - currentTime;
      slots.push({
        date: gregorianDate,
        startTime: minutesToTime(currentTime),
        endTime: minutesToTime(workEndMin),
        duration: slotDuration,
        jalaliDate: formatJalali(date, 'long'),
        weekdayName: getJalaliWeekdayName(date),
      });
      totalFreeMinutes += slotDuration;
    }
  }

  const bestSlot = slots.length > 0 ? slots.reduce((best, s) => (s.duration > best.duration ? s : best)) : undefined;

  return { slots, totalFreeMinutes, bestSlot };
}

export interface ScheduleItem {
  id: string;
  type: 'event' | 'task';
  title: string;
  time: string;
  endTime?: string;
  color: string;
}

export function getTodaySchedule(
  events: CalendarEvent[],
  tasks: Task[],
  workStart: string,
  workEnd: string,
  targetISO?: string,
): { items: ScheduleItem[]; freeMinutes: number } {
  const gregorianDate = targetISO ? isoDay(targetISO) : dateToGregorianISO(getTodayJalali());
  const items: ScheduleItem[] = [];

  for (const event of getEventsForDate(events, gregorianDate)) {
    items.push({
      id: event.id,
      type: 'event',
      title: event.title,
      time: event.startTime,
      endTime: event.endTime,
      color: event.color,
    });
  }

  for (const task of getPendingTasksForDate(tasks, gregorianDate)) {
    items.push({
      id: task.id,
      type: 'task',
      title: task.title,
      time: task.dueTime!,
      color: '#13A89E',
    });
  }

  items.sort((a, b) => timeToMinutes(a.time) - timeToMinutes(b.time));

  const workStartMin = timeToMinutes(workStart);
  const workEndMin = timeToMinutes(workEnd);
  let freeMinutes = workEndMin - workStartMin;

  for (const item of items) {
    const start = timeToMinutes(item.time);
    const end = item.endTime ? timeToMinutes(item.endTime) : start + 60;
    const overlap = Math.min(end, workEndMin) - Math.max(start, workStartMin);
    if (overlap > 0) freeMinutes -= overlap;
  }

  return { items, freeMinutes: Math.max(0, freeMinutes) };
}

export function formatFreeTime(minutes: number): string {
  const hours = Math.floor(minutes / 60);
  const mins = minutes % 60;
  if (hours > 0 && mins > 0) return `${toFaDigits(hours)} ساعت و ${toFaDigits(mins)} دقیقه`;
  if (hours > 0) return `${toFaDigits(hours)} ساعت`;
  return `${toFaDigits(mins)} دقیقه`;
}


// ─── Recurrence expansion ─────────────────────────────────────
import type { RecurrenceType } from '@/types/calendar';

/**
 * Expands a recurring task into a virtual instance for `targetISO`.
 * The task itself lives on its origin dueDate; daily/weekly/monthly/yearly
 * recurrences produce a display copy on matching later dates.
 * Returns the task (same id/fields) when it recurs on the target date,
 * or null when it doesn't.
 */
function matchesRecurrenceOnDate(
  startIsoRaw: string,
  recurrence: RecurrenceType | undefined,
  endIsoRaw: string | undefined,
  dayOfMonth: number | undefined,
  targetIsoRaw: string,
): boolean {
  const startIso = isoDay(startIsoRaw);
  const targetIso = isoDay(targetIsoRaw);
  const endIso = isoDay(endIsoRaw);

  if (!startIso || !targetIso) return false;
  if (!recurrence || recurrence === 'none') {
    return targetIso === startIso;
  }
  if (targetIso < startIso) return false;
  if (endIso && targetIso > endIso) return false;

  const target = new Date(targetIso + 'T00:00:00');
  const jsDow = target.getDay(); // 0=Sun, 1=Mon, 2=Tue, 3=Wed, 4=Thu, 5=Fri, 6=Sat

  if (recurrence === 'even_days') {
    // Persian even days: Saturday (6), Monday (1), Wednesday (3)
    return jsDow === 6 || jsDow === 1 || jsDow === 3;
  }
  if (recurrence === 'odd_days') {
    // Persian odd days: Sunday (0), Tuesday (2), Thursday (4)
    return jsDow === 0 || jsDow === 2 || jsDow === 4;
  }

  if (targetIso === startIso) return true;

  const diffDays = Math.round(
    (target.getTime() - new Date(startIso + 'T00:00:00').getTime()) / 86400000,
  );

  switch (recurrence) {
    case 'daily':
      return true;
    case 'weekly':
      return diffDays % 7 === 0;
    case 'monthly': {
      const targetJ = isoToJalali(targetIso);
      const expectedDay = dayOfMonth ?? isoToJalali(startIso).day;
      return targetJ.day === expectedDay;
    }
    case 'yearly': {
      const originJ = isoToJalali(startIso);
      const targetJ = isoToJalali(targetIso);
      return originJ.month === targetJ.month && originJ.day === targetJ.day;
    }
    default:
      return false;
  }
}

export function expandRecurringTask(
  task: Task,
  targetISO: string,
): Task | null {
  if (task.recurrence === 'none' || task.recurrence === undefined) return null;
  return matchesRecurrenceOnDate(
    task.dueDate,
    task.recurrence,
    task.recurrenceEndDate,
    task.dayOfMonth,
    targetISO,
  )
    ? task
    : null;
}

/** All tasks visible on targetISO: real items + recurring virtual instances. */
export function getVisibleTasksForDate(
  allTasks: Task[],
  targetISO: string,
): Task[] {
  const tIso = isoDay(targetISO);
  return allTasks.filter((t) =>
    matchesRecurrenceOnDate(t.dueDate, t.recurrence, t.recurrenceEndDate, t.dayOfMonth, tIso),
  );
}

/** All events visible on targetISO: real events + recurring virtual instances. */
export function getVisibleEventsForDate(
  allEvents: CalendarEvent[],
  targetISO: string,
): CalendarEvent[] {
  const tIso = isoDay(targetISO);
  return allEvents.filter((e) =>
    matchesRecurrenceOnDate(e.date, e.recurrence, e.recurrenceEndDate, undefined, tIso),
  );
}
