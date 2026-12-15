import { useMemo, useState } from 'react';
import { motion, AnimatePresence } from 'framer-motion';
import { ChevronRight, ChevronLeft, CalendarDays, Sparkles } from 'lucide-react';
import type { MJalaliDate } from '@/types/calendar';
import {
  JALALI_MONTHS,
  JALALI_WEEKDAYS,
  HIJRI_MONTHS,
  getMonthMatrix,
  getMonthDays,
  getTodayJalali,
  getGregorianForJalali,
  getHijriForDate,
  isFriday,
  isSameDay,
  toFaDigits,
  toGregorian,
  gregorianToISO,
} from '@/utils/jalaliDate';

const GREGORIAN_MONTHS_SHORT = [
  'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
  'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec',
];

interface MiniCalendarProps {
  view: MJalaliDate;
  selected: MJalaliDate;
  onSelect: (d: MJalaliDate) => void;
  onNavigate: (dir: -1 | 1) => void;
  /** Optional direct month/year jump (used by quick month picker) */
  onJumpToView?: (v: MJalaliDate) => void;
  /** Optional dot marker (tasks/events) keyed by Gregorian ISO date */
  hasItems?: (iso: string) => boolean;
  /** Optional detailed task/event counts for multi-dot indicators */
  getDayCounts?: (iso: string) => { tasks: number; events: number };
  /** Highlight official holidays */
  isHoliday?: (iso: string) => boolean;
  /** Show Gregorian & Hijri day numbers inside cells (best for full CalendarPage) */
  showSubDates?: boolean;
}

export function toISO(d: MJalaliDate): string {
  return gregorianToISO(toGregorian(d.year, d.month, d.day));
}

export function MiniCalendar({
  view,
  selected,
  onSelect,
  onNavigate,
  onJumpToView,
  hasItems,
  getDayCounts,
  isHoliday,
  showSubDates = false,
}: MiniCalendarProps) {
  const [showMonthPicker, setShowMonthPicker] = useState(false);
  const [pickerYear, setPickerYear] = useState(view.year);
  const matrix = useMemo(() => getMonthMatrix(view), [view.year, view.month]);
  const today = getTodayJalali();
  const isViewingCurrentMonth = view.year === today.year && view.month === today.month;

  // Compute Gregorian & Hijri month spans for the current Jalali month header
  const subHeader = useMemo(() => {
    const daysCount = getMonthDays(view.year, view.month);
    const firstG = getGregorianForJalali({ year: view.year, month: view.month, day: 1 });
    const lastG = getGregorianForJalali({ year: view.year, month: view.month, day: daysCount });
    const firstH = getHijriForDate(firstG.gy, firstG.gm, firstG.gd);
    const lastH = getHijriForDate(lastG.gy, lastG.gm, lastG.gd);

    const gregSpan =
      firstG.gm === lastG.gm
        ? `${GREGORIAN_MONTHS_SHORT[firstG.gm - 1]} ${firstG.gy}`
        : firstG.gy === lastG.gy
          ? `${GREGORIAN_MONTHS_SHORT[firstG.gm - 1]} – ${GREGORIAN_MONTHS_SHORT[lastG.gm - 1]} ${firstG.gy}`
          : `${GREGORIAN_MONTHS_SHORT[firstG.gm - 1]} ${firstG.gy} – ${GREGORIAN_MONTHS_SHORT[lastG.gm - 1]} ${lastG.gy}`;

    const hijriSpan =
      firstH.hm === lastH.hm
        ? `${HIJRI_MONTHS[firstH.hm - 1]} ${toFaDigits(firstH.hy)}`
        : `${HIJRI_MONTHS[firstH.hm - 1]} – ${HIJRI_MONTHS[lastH.hm - 1]} ${toFaDigits(lastH.hy)}`;

    return { gregSpan, hijriSpan };
  }, [view.year, view.month]);

  const handleToggleMonthPicker = () => {
    if (!onJumpToView) return;
    setPickerYear(view.year);
    setShowMonthPicker((v) => !v);
  };

  return (
    <div className="overflow-hidden rounded-3xl border border-slate-200/80 bg-white shadow-premium">
      {/* Rich Gradient Month Header */}
      <div className="relative overflow-hidden bg-gradient-to-br from-slate-900 via-primary-950 to-primary-900 px-4 py-4 sm:px-5 sm:py-5 text-white">
        {/* Ambient decorative glows */}
        <div className="pointer-events-none absolute -top-10 -left-10 h-32 w-32 rounded-full bg-accent-400/20 blur-2xl" />
        <div className="pointer-events-none absolute -bottom-12 -right-8 h-32 w-32 rounded-full bg-primary-400/25 blur-2xl" />

        <div className="relative z-10 flex items-center justify-between gap-2">
          <button
            type="button"
            onClick={() => onNavigate(-1)}
            className="flex h-10 w-10 items-center justify-center rounded-2xl border border-white/15 bg-white/10 text-white/90 backdrop-blur-md transition-all hover:bg-white/20 active:scale-95"
            aria-label="ماه قبل"
          >
            <ChevronRight className="h-5 w-5" />
          </button>

          <button
            type="button"
            onClick={handleToggleMonthPicker}
            className={`group flex flex-col items-center rounded-2xl px-3.5 py-1.5 transition-all ${
              onJumpToView ? 'hover:bg-white/10 cursor-pointer' : 'cursor-default'
            }`}
          >
            <div className="flex items-center gap-2">
              <span className="text-lg sm:text-xl font-black tracking-tight text-white">
                {JALALI_MONTHS[view.month - 1]}
              </span>
              <span className="rounded-lg bg-white/15 px-2 py-0.5 text-xs font-extrabold text-accent-200 backdrop-blur-sm">
                {toFaDigits(view.year)}
              </span>
            </div>
            {showSubDates && (
              <div className="mt-1 flex items-center gap-2 text-[10px] font-medium text-slate-300/90">
                <span>{subHeader.hijriSpan}</span>
                <span className="text-white/30">•</span>
                <span dir="ltr">{subHeader.gregSpan}</span>
              </div>
            )}
          </button>

          <button
            type="button"
            onClick={() => onNavigate(1)}
            className="flex h-10 w-10 items-center justify-center rounded-2xl border border-white/15 bg-white/10 text-white/90 backdrop-blur-md transition-all hover:bg-white/20 active:scale-95"
            aria-label="ماه بعد"
          >
            <ChevronLeft className="h-5 w-5" />
          </button>
        </div>

        {/* Quick jump to today pill when browsing other months */}
        {!isViewingCurrentMonth && (
          <div className="relative z-10 mt-3 flex justify-center">
            <button
              type="button"
              onClick={() => {
                onSelect(today);
                onJumpToView?.({ year: today.year, month: today.month, day: 1 });
                setShowMonthPicker(false);
              }}
              className="inline-flex items-center gap-1.5 rounded-full border border-accent-300/30 bg-white/10 px-3 py-1 text-[11px] font-bold text-accent-200 backdrop-blur-md transition-all hover:bg-white/20"
            >
              <Sparkles className="h-3 w-3" />
              بازگشت به امروز ({toFaDigits(today.day)} {JALALI_MONTHS[today.month - 1]})
            </button>
          </div>
        )}
      </div>

      {/* Body */}
      <div className="p-3.5 sm:p-4">
        <AnimatePresence mode="wait">
          {showMonthPicker && onJumpToView ? (
            <motion.div
              key="month-picker"
              initial={{ opacity: 0, y: 6 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -6 }}
              transition={{ duration: 0.18 }}
              className="space-y-3 py-1"
            >
              <div className="flex items-center justify-between rounded-2xl bg-surface-2 px-3 py-2">
                <button
                  type="button"
                  onClick={() => setPickerYear((y) => y - 1)}
                  className="flex h-8 w-8 items-center justify-center rounded-xl bg-white text-slate-600 shadow-xs hover:text-primary-700"
                >
                  <ChevronRight className="h-4 w-4" />
                </button>
                <span className="flex items-center gap-1.5 text-sm font-black text-slate-800">
                  <CalendarDays className="h-4 w-4 text-primary-600" />
                  سال {toFaDigits(pickerYear)}
                </span>
                <button
                  type="button"
                  onClick={() => setPickerYear((y) => y + 1)}
                  className="flex h-8 w-8 items-center justify-center rounded-xl bg-white text-slate-600 shadow-xs hover:text-primary-700"
                >
                  <ChevronLeft className="h-4 w-4" />
                </button>
              </div>
              <div className="grid grid-cols-3 gap-2">
                {JALALI_MONTHS.map((mName, idx) => {
                  const mNum = idx + 1;
                  const active = pickerYear === view.year && mNum === view.month;
                  const isCurrent = pickerYear === today.year && mNum === today.month;
                  return (
                    <button
                      key={mName}
                      type="button"
                      onClick={() => {
                        onJumpToView({ year: pickerYear, month: mNum, day: 1 });
                        setShowMonthPicker(false);
                      }}
                      className={`rounded-2xl py-2.5 text-xs font-bold transition-all ${
                        active
                          ? 'bg-gradient-to-br from-primary-600 to-primary-800 text-white shadow-md shadow-primary-700/25'
                          : isCurrent
                            ? 'bg-primary-50 text-primary-700 ring-1 ring-primary-300'
                            : 'bg-surface/80 text-slate-700 hover:bg-primary-50 hover:text-primary-700'
                      }`}
                    >
                      {mName}
                    </button>
                  );
                })}
              </div>
            </motion.div>
          ) : (
            <motion.div
              key={`${view.year}-${view.month}`}
              initial={{ opacity: 0, y: 4 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: -4 }}
              transition={{ duration: 0.18 }}
            >
              {/* Weekday headers */}
              <div className="mb-2.5 grid grid-cols-7 gap-1">
                {JALALI_WEEKDAYS.map((w, i) => (
                  <div
                    key={w}
                    className={`py-1.5 px-0.5 text-center text-[9px] sm:text-[11px] font-bold tracking-tight whitespace-nowrap rounded-xl ${
                      i === 6
                        ? 'text-rose-500 bg-rose-50/90'
                        : 'text-slate-500 bg-slate-50/90'
                    }`}
                  >
                    {w}
                  </div>
                ))}
              </div>

              {/* Day cells */}
              <div className="space-y-1.5">
                {matrix.map((week, wi) => (
                  <div key={wi} className="grid grid-cols-7 gap-1.5">
                    {week.map((day, di) => {
                      if (!day) {
                        return (
                          <div
                            key={`e-${di}`}
                            className={showSubDates ? 'h-12 sm:h-13 rounded-2xl bg-slate-50/40' : 'h-11'}
                          />
                        );
                      }
                      const iso = toISO(day);
                      const isSelected = isSameDay(day, selected);
                      const isToday = isSameDay(day, today);
                      const holiday = isHoliday?.(iso);
                      const counts = getDayCounts?.(iso);
                      const hasTask = counts ? counts.tasks > 0 : false;
                      const hasEvent = counts ? counts.events > 0 : false;
                      const marker = counts ? hasTask || hasEvent : Boolean(hasItems?.(iso));
                      const friday = isFriday(day);

                      return (
                        <button
                          key={iso}
                          type="button"
                          onClick={() => onSelect(day)}
                          className={`group relative flex flex-col items-center justify-center rounded-2xl transition-all duration-150 active:scale-95 ${
                            showSubDates ? 'h-12 sm:h-13' : 'h-11'
                          } ${
                            isSelected
                              ? 'bg-gradient-to-br from-primary-600 via-primary-700 to-accent-600 text-white shadow-lg shadow-primary-700/30 ring-2 ring-primary-300/60 scale-[1.03] z-10'
                              : isToday
                                ? 'bg-gradient-to-b from-primary-50 to-accent-50/70 text-primary-800 ring-2 ring-primary-500/80 shadow-sm'
                                : holiday
                                  ? 'bg-rose-50/90 text-rose-600 border border-rose-200/70 hover:bg-rose-100/80'
                                  : friday
                                    ? 'bg-rose-50/40 text-rose-500 hover:bg-rose-50/90 border border-transparent hover:border-rose-100'
                                    : 'bg-white text-slate-700 border border-slate-100/90 hover:border-primary-200 hover:bg-primary-50/40 hover:text-primary-800'
                          }`}
                        >
                          {/* Today tiny corner indicator */}
                          {isToday && !isSelected && (
                            <span className="absolute top-1.5 right-1.5 h-1.5 w-1.5 rounded-full bg-primary-600" />
                          )}

                          {/* Main Jalali Day Number */}
                          <span
                            className={`leading-none font-extrabold ${
                              showSubDates ? 'text-sm sm:text-base' : 'text-sm'
                            }`}
                          >
                            {toFaDigits(day.day)}
                          </span>

                          {/* Multi-dot item markers */}
                          {marker && (
                            <div className="mt-1 flex items-center justify-center gap-0.5">
                              {counts ? (
                                <>
                                  {hasTask && (
                                    <span
                                      className={`h-1.5 w-1.5 rounded-full ${
                                        isSelected ? 'bg-amber-300' : 'bg-primary-500'
                                      }`}
                                    />
                                  )}
                                  {hasEvent && (
                                    <span
                                      className={`h-1.5 w-1.5 rounded-full ${
                                        isSelected ? 'bg-cyan-200' : 'bg-accent-500'
                                      }`}
                                    />
                                  )}
                                </>
                              ) : (
                                <span
                                  className={`h-1.5 w-1.5 rounded-full ${
                                    isSelected
                                      ? 'bg-accent-300'
                                      : holiday
                                        ? 'bg-rose-500'
                                        : 'bg-accent-500'
                                  }`}
                                />
                              )}
                            </div>
                          )}
                        </button>
                      );
                    })}
                  </div>
                ))}
              </div>
            </motion.div>
          )}
        </AnimatePresence>
      </div>
    </div>
  );
}
