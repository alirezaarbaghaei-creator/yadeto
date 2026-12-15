import { useEffect, useState } from 'react';
import { motion } from 'framer-motion';
import { X, Calendar as CalendarIcon, CalendarPlus, BellRing } from 'lucide-react';
import type { Task, Priority, TaskCategory, RecurrenceType, MJalaliDate } from '@/types/calendar';
import { MiniCalendar, toISO } from './MiniCalendar';
import { TimePicker } from './TimePicker';
import { addJalaliDays, getTodayJalali, isoDateToJalali, formatJalali } from '@/utils/jalaliDate';
import { scheduleTaskReminder, requestNotificationPermissions } from '@/services/calendar/notifications';

interface TaskModalProps {
  open: boolean;
  onClose: () => void;
  onSave: (task: Partial<Task>) => void;
  task?: Task | null;
  defaultDate?: string;
}

const PRIORITIES: { value: Priority; label: string; active: string }[] = [
  { value: 'low', label: 'کم', active: 'bg-green-100 border-green-400 text-green-700' },
  { value: 'medium', label: 'متوسط', active: 'bg-amber-100 border-amber-400 text-amber-700' },
  { value: 'high', label: 'مهم', active: 'bg-red-100 border-red-400 text-red-700' },
];

const CATEGORIES: { value: TaskCategory; label: string }[] = [
  { value: 'work', label: 'کاری' },
  { value: 'personal', label: 'شخصی' },
  { value: 'health', label: 'سلامتی' },
  { value: 'finance', label: 'مالی' },
  { value: 'education', label: 'تحصیلی' },
  { value: 'social', label: 'اجتماعی' },
  { value: 'other', label: 'سایر' },
];

const RECURRENCES: { value: RecurrenceType; label: string }[] = [
  { value: 'none', label: 'بدون تکرار' },
  { value: 'daily', label: 'هر روز' },
  { value: 'even_days', label: 'روزهای زوج (ش/د/چ)' },
  { value: 'odd_days', label: 'روزهای فرد (ی/س/پ)' },
  { value: 'weekly', label: 'هفتگی' },
  { value: 'monthly', label: 'ماهانه' },
  { value: 'yearly', label: 'سالانه' },
];

const REMINDER_OPTIONS: { value: number; label: string }[] = [
  { value: -1, label: 'بدون یادآوری' },
  { value: 0, label: 'در لحظه شروع' },
  { value: 5, label: '۵ دقیقه قبل' },
  { value: 15, label: '۱۵ دقیقه قبل' },
  { value: 30, label: '۳۰ دقیقه قبل' },
  { value: 60, label: '۱ ساعت قبل' },
  { value: 1440, label: '۱ روز قبل' },
];

export function TaskModal({ open, onClose, onSave, task, defaultDate }: TaskModalProps) {
  const [title, setTitle] = useState('');
  const [selectedJalali, setSelectedJalali] = useState<MJalaliDate>(getTodayJalali());
  const [startCalView, setStartCalView] = useState<MJalaliDate>(() => ({
    ...getTodayJalali(),
    day: 1,
  }));
  const [hasTime, setHasTime] = useState(false);
  const [time, setTime] = useState('10:00');
  const [endTime, setEndTime] = useState('11:00');
  const [priority, setPriority] = useState<Priority>('medium');
  const [category, setCategory] = useState<TaskCategory>('other');
  const [recurrence, setRecurrence] = useState<RecurrenceType>('none');
  const [hasEndDate, setHasEndDate] = useState(false);
  const [endJalali, setEndJalali] = useState<MJalaliDate>(getTodayJalali());
  const [endCalView, setEndCalView] = useState<MJalaliDate>(() => ({
    ...getTodayJalali(),
    day: 1,
  }));
  const [showEndCalendar, setShowEndCalendar] = useState(false);
  const [reminder, setReminder] = useState<number>(-1);
  const [showCalendar, setShowCalendar] = useState(false);

  useEffect(() => {
    if (!open) return;
    setTitle(task?.title || '');
    const dateStr = task?.dueDate || defaultDate || '';
    const startJ = dateStr ? isoDateToJalali(dateStr) : getTodayJalali();
    setSelectedJalali(startJ);
    setStartCalView({ year: startJ.year, month: startJ.month, day: 1 });
    if (task?.dueTime) {
      setTime(task.dueTime);
      setHasTime(true);
    } else {
      setTime('10:00');
      setHasTime(false);
    }
    setEndTime('11:00');
    setPriority(task?.priority || 'medium');
    setCategory(task?.category || 'other');
    setRecurrence(task?.recurrence || 'none');
    if (task?.recurrenceEndDate) {
      const endJ = isoDateToJalali(task.recurrenceEndDate);
      setHasEndDate(true);
      setEndJalali(endJ);
      setEndCalView({ year: endJ.year, month: endJ.month, day: 1 });
    } else {
      const defaultEnd = addJalaliDays(startJ, 7);
      setHasEndDate(false);
      setEndJalali(defaultEnd);
      setEndCalView({ year: defaultEnd.year, month: defaultEnd.month, day: 1 });
    }
    setShowEndCalendar(false);
    setReminder(task?.reminder ?? -1);
    setShowCalendar(false);
  }, [open, task, defaultDate]);

  if (!open) return null;

  const handleSave = () => {
    if (!title.trim()) return;
    const dueDate = toISO(selectedJalali);
    let recurrenceEndDate: string | undefined;
    if (recurrence !== 'none' && hasEndDate) {
      const rawEndIso = toISO(endJalali);
      recurrenceEndDate = rawEndIso >= dueDate ? rawEndIso : dueDate;
    }
    const dueTime = hasTime ? time : undefined;
    if (dueTime && reminder >= 0) {
      void requestNotificationPermissions();
      void scheduleTaskReminder(title.trim(), dueDate, dueTime, reminder);
    }
    onSave({
      title: title.trim(),
      dueDate,
      dueTime,
      duration: hasTime ? Math.max(15, Math.round(
        ((new Date(`2000-01-01T${endTime}:00`).getTime() - new Date(`2000-01-01T${time}:00`).getTime()) / 60000)
      )) || 60 : undefined,
      priority,
      category,
      recurrence,
      recurrenceEndDate,
      dayOfMonth: recurrence === 'monthly' ? selectedJalali.day : undefined,
      reminder,
    });
    onClose();
  };

  const chip = (active: boolean, activeCls: string) =>
    `rounded-full border px-3 py-1.5 text-xs transition-all ${
      active ? activeCls : 'border-slate-200 bg-white text-slate-500 hover:border-primary-300'
    }`;

  return (
    <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/40 sm:items-center">
      <motion.div
        initial={{ opacity: 0, y: 40 }}
        animate={{ opacity: 1, y: 0 }}
        className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-t-3xl bg-white p-6 shadow-card-lg sm:rounded-3xl"
      >
        <div className="mb-4 flex items-center justify-between">
          <h3 className="text-lg font-bold text-slate-800">
            {task ? 'ویرایش کار' : 'کار جدید'}
          </h3>
          <button
            onClick={onClose}
            className="flex h-9 w-9 items-center justify-center rounded-xl text-slate-400 hover:bg-slate-100"
          >
            <X className="h-5 w-5" />
          </button>
        </div>

        <div className="space-y-4">
          <div>
            <label className="mb-1 block text-xs text-slate-500">عنوان کار</label>
            <input
              value={title}
              onChange={(e) => setTitle(e.target.value)}
              placeholder="مثلاً پرداخت قبض برق"
              className="w-full rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-800 placeholder:text-slate-400 focus-ring"
              autoFocus
            />
          </div>

          <div>
            <label className="mb-1 block text-xs text-slate-500">تاریخ سررسید</label>
            <button
              onClick={() => setShowCalendar((v) => !v)}
              className="flex w-full items-center justify-between rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700 hover:border-primary-300"
            >
              <span className="flex items-center gap-2">
                <CalendarIcon className="h-4 w-4 text-primary-600" />
                {formatJalali(selectedJalali, 'long')}
              </span>
              <span className="text-xs text-primary-600">تغییر</span>
            </button>
            {showCalendar && (
              <div className="mt-2">
                <MiniCalendar
                  view={startCalView}
                  selected={selectedJalali}
                  onSelect={(d) => {
                    setSelectedJalali(d);
                    setStartCalView({ year: d.year, month: d.month, day: 1 });
                    if (toISO(endJalali) < toISO(d)) {
                      const nextEnd = addJalaliDays(d, 7);
                      setEndJalali(nextEnd);
                      setEndCalView({ year: nextEnd.year, month: nextEnd.month, day: 1 });
                    }
                    setShowCalendar(false);
                  }}
                  onNavigate={(dir) => {
                    setStartCalView((prev) => {
                      let month = prev.month + dir;
                      let year = prev.year;
                      if (month < 1) {
                        month = 12;
                        year -= 1;
                      } else if (month > 12) {
                        month = 1;
                        year += 1;
                      }
                      return { year, month, day: 1 };
                    });
                  }}
                />
              </div>
            )}
          </div>

          <div>
            <div className="mb-1 flex items-center justify-between">
              <label className="text-xs text-slate-500">ساعت (اختیاری)</label>
              <button
                onClick={() => setHasTime((v) => !v)}
                className={`rounded-full border px-3 py-1 text-[11px] transition-all ${
                  hasTime
                    ? 'border-primary-400 bg-primary-50 text-primary-700'
                    : 'border-slate-200 text-slate-400'
                }`}
              >
                {hasTime ? 'فعال' : 'بدون ساعت'}
              </button>
            </div>
            {hasTime && (
              <div className="space-y-2">
                <div className="grid grid-cols-2 gap-3">
                  <TimePicker label="ساعت شروع" value={time} onChange={setTime} />
                  <TimePicker label="ساعت پایان" value={endTime} onChange={setEndTime} />
                </div>
                <p className="text-[10px] text-slate-400">فرمت ۲۴ ساعته — انتخاب دقیق ساعت و دقیقه</p>
              </div>
            )}
          </div>

          <div>
            <label className="mb-1 block text-xs text-slate-500">اولویت</label>
            <div className="flex flex-wrap gap-2">
              {PRIORITIES.map((p) => (
                <button
                  key={p.value}
                  onClick={() => setPriority(p.value)}
                  className={chip(priority === p.value, p.active)}
                >
                  {p.label}
                </button>
              ))}
            </div>
          </div>


          <div>
            <label className="mb-1 block text-xs text-slate-500">دسته‌بندی</label>
            <div className="flex flex-wrap gap-2">
              {CATEGORIES.map((c) => (
                <button
                  key={c.value}
                  onClick={() => setCategory(c.value)}
                  className={chip(category === c.value, 'border-primary-400 bg-primary-50 text-primary-700')}
                >
                  {c.label}
                </button>
              ))}
            </div>
          </div>

          <div>
            <label className="mb-1 block text-xs text-slate-500">تکرار</label>
            <div className="flex flex-wrap gap-2">
              {RECURRENCES.map((r) => (
                <button
                  key={r.value}
                  onClick={() => setRecurrence(r.value)}
                  className={chip(recurrence === r.value, 'border-accent-400 bg-accent-50 text-accent-700')}
                >
                  {r.label}
                </button>
              ))}
            </div>
            {recurrence !== 'none' && (
              <div className="mt-3 rounded-xl border border-slate-200 bg-slate-50/70 p-3 space-y-2">
                <div className="flex items-center justify-between">
                  <span className="text-xs text-slate-600">تاریخ پایان تکرار (اختیاری)</span>
                  <button
                    type="button"
                    onClick={() => {
                      setHasEndDate((v) => {
                        const next = !v;
                        if (next && toISO(endJalali) <= toISO(selectedJalali)) {
                          const suggested = addJalaliDays(selectedJalali, 7);
                          setEndJalali(suggested);
                          setEndCalView({ year: suggested.year, month: suggested.month, day: 1 });
                        }
                        setShowEndCalendar(next);
                        return next;
                      });
                    }}
                    className={`rounded-full border px-3 py-1 text-[11px] transition-all ${
                      hasEndDate
                        ? 'border-primary-400 bg-primary-50 text-primary-700'
                        : 'border-slate-200 bg-white text-slate-400'
                    }`}
                  >
                    {hasEndDate ? 'تا تاریخ مشخص' : 'نامحدود'}
                  </button>
                </div>
                {hasEndDate && (
                  <div>
                    <button
                      type="button"
                      onClick={() => setShowEndCalendar((v) => !v)}
                      className="flex w-full items-center justify-between rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-700 hover:border-primary-300"
                    >
                      <span className="flex items-center gap-2">
                        <CalendarIcon className="h-4 w-4 text-primary-600" />
                        {formatJalali(endJalali, 'long')}
                      </span>
                      <span className="text-xs text-primary-600">تغییر</span>
                    </button>
                    {showEndCalendar && (
                      <div className="mt-2">
                        <MiniCalendar
                          view={endCalView}
                          selected={endJalali}
                          onSelect={(d) => {
                            setEndJalali(d);
                            setEndCalView({ year: d.year, month: d.month, day: 1 });
                            setShowEndCalendar(false);
                          }}
                          onNavigate={(dir) => {
                            setEndCalView((prev) => {
                              let month = prev.month + dir;
                              let year = prev.year;
                              if (month < 1) {
                                month = 12;
                                year -= 1;
                              } else if (month > 12) {
                                month = 1;
                                year += 1;
                              }
                              return { year, month, day: 1 };
                            });
                          }}
                        />
                      </div>
                    )}
                    <p className="mt-1.5 text-[11px] text-slate-500">
                      بازه تکرار: از {formatJalali(selectedJalali, 'long')} تا {formatJalali(endJalali, 'long')}
                    </p>
                  </div>
                )}
              </div>
            )}
          </div>

          {hasTime && (
            <div>
              <label className="mb-1 flex items-center gap-1 text-xs text-slate-500">
                <BellRing className="h-3.5 w-3.5 text-amber-500" />
                یادآوری و آلارم
              </label>
              <div className="flex flex-wrap gap-2">
                {REMINDER_OPTIONS.map((opt) => (
                  <button
                    key={opt.value}
                    type="button"
                    onClick={() => setReminder(opt.value)}
                    className={chip(reminder === opt.value, 'border-amber-400 bg-amber-50 text-amber-800')}
                  >
                    {opt.label}
                  </button>
                ))}
              </div>
            </div>
          )}
        </div>

        <button
          onClick={handleSave}
          disabled={!title.trim()}
          className="mt-6 flex w-full items-center justify-center gap-2 rounded-xl bg-primary-700 py-3 text-sm font-semibold text-white transition-colors hover:bg-primary-800 disabled:opacity-50"
        >
          <CalendarPlus className="h-4 w-4" />
          ذخیره
        </button>
      </motion.div>
    </div>
  );
}

