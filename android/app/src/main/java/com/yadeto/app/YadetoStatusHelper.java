package com.yadeto.app;

import android.app.AlarmManager;
import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.appwidget.AppWidgetManager;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.graphics.Canvas;
import android.graphics.Color;
import android.graphics.Paint;
import android.graphics.Typeface;
import android.media.AudioAttributes;
import android.net.Uri;
import android.os.Build;
import android.os.SystemClock;
import android.util.Log;
import android.widget.RemoteViews;

import androidx.core.app.NotificationCompat;
import androidx.core.graphics.drawable.IconCompat;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.Map;

public final class YadetoStatusHelper {

    public static final String PREFS_NAME = "yadeto_status";
    public static final String ALARMS_PREFS = "yadeto_alarms";
    public static final String KEY_DATE = "dateLabel";
    public static final String KEY_SUMMARY = "summaryLine";
    public static final String KEY_DETAILS = "detailsText";
    public static final String KEY_STICKY = "stickyEnabled";
    public static final String KEY_ALARM_SOUND = "alarmSound";
    public static final String KEY_ALARM_VIBRATE = "alarmVibrate";

    public static final String KEY_SAVED_DATE = "savedDateIso";
    public static final String KEY_DAILY_SCHEDULES = "dailySchedulesJson";
    public static final String KEY_LAST_FIRED_TITLE = "lastFiredTitle";
    public static final String KEY_LAST_FIRED_EXPECTED = "lastFiredExpectedMs";
    public static final String KEY_LAST_FIRED_ACTUAL = "lastFiredActualMs";
    public static final String KEY_LAST_SCHED_METHOD = "lastSchedMethod";
    public static final String KEY_API_URL = "apiUrl";
    public static final String KEY_AUTH_TOKEN = "authToken";
    public static final String KEY_AUTH_USER_ID = "authUserId";
    public static final String KEY_SHOWN_ADMIN_NOTIFS = "shownAdminNotifsJson";
    public static final String KEY_SHOWN_ADMIN_USER = "shownAdminNotifsUser";
    public static final String KEY_PENDING_ROUTE_PAGE = "pendingNotifTargetPage";
    public static final String KEY_PENDING_ROUTE_ID = "pendingNotifId";
    public static final String KEY_AI_NUDGES_ENABLED = "aiNudgesEnabled";
    public static final String KEY_LAST_NUDGE_POLL_MS = "lastNudgePollMs";

    private static final String TAG = "YadetoStatusHelper";
    private static final String CHANNEL_ID = "yadeto_daily_status";
    private static final String ADMIN_CHANNEL_ID = "yadeto_admin_announcements";
    private static final String ALARM_CHANNEL_ID = "yadeto_alarm_custom_v6";
    private static final int NOTIFICATION_ID = 90210;
    private static final int DAILY_ALARM_ID = 90211;
    private static final int POLL_ALARM_ID = 90212;
    private static final long POLL_INTERVAL_MS = 10L * 60L * 1000L;

    private static final String[] JALALI_MONTHS = {
        "فروردین", "اردیبهشت", "خرداد", "تیر", "مرداد", "شهریور",
        "مهر", "آبان", "آذر", "دی", "بهمن", "اسفند"
    };

    private static final String[] JALALI_WEEKDAYS = {
        "یکشنبه", "دوشنبه", "سه‌شنبه", "چهارشنبه", "پنجشنبه", "جمعه", "شنبه"
    };

    private YadetoStatusHelper() {}

    public static String toFaDigits(int num) {
        return toFaDigits(String.valueOf(num));
    }

    public static String toFaDigits(String input) {
        if (input == null) return "";
        char[] faDigits = {'۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'};
        StringBuilder sb = new StringBuilder(input.length());
        for (char c : input.toCharArray()) {
            if (c >= '0' && c <= '9') {
                sb.append(faDigits[c - '0']);
            } else {
                sb.append(c);
            }
        }
        return sb.toString();
    }

    private static int[] getTodayJalaliRaw() {
        java.util.Calendar cal = java.util.Calendar.getInstance();
        int gy = cal.get(java.util.Calendar.YEAR);
        int gm = cal.get(java.util.Calendar.MONTH) + 1;
        int gd = cal.get(java.util.Calendar.DAY_OF_MONTH);
        int dayOfWeek = cal.get(java.util.Calendar.DAY_OF_WEEK);

        int[] g_d_m = {0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334};
        int jy = (gy > 1600) ? 979 : 0;
        gy -= (gy > 1600) ? 1600 : 621;
        int gy2 = (gm > 2) ? (gy + 1) : gy;
        int days = 365 * gy + (gy2 + 3) / 4 - (gy2 + 99) / 100 + (gy2 + 399) / 400 - 80 + gd + g_d_m[gm - 1];
        jy += 33 * (days / 12053);
        days %= 12053;
        jy += 4 * (days / 1461);
        days %= 1461;
        jy += (days - 1) / 365;
        if (days > 0) {
            days = (days - 1) % 365;
        }
        int jm, jd;
        if (days < 186) {
            jm = 1 + (days / 31);
            jd = 1 + (days % 31);
        } else {
            jm = 7 + ((days - 186) / 30);
            jd = 1 + ((days - 186) % 30);
        }
        return new int[]{jy, jm, jd, dayOfWeek};
    }

    public static String getTodayJalaliFull() {
        int[] j = getTodayJalaliRaw();
        String weekday = JALALI_WEEKDAYS[j[3] - 1];
        String monthName = (j[1] >= 1 && j[1] <= 12) ? JALALI_MONTHS[j[1] - 1] : "";
        return weekday + " " + toFaDigits(j[2]) + " " + monthName + " " + toFaDigits(j[0]);
    }

    public static String getTodayJalaliDayFa() {
        return toFaDigits(getTodayJalaliRaw()[2]);
    }

    public static String getTodayJalaliMonthName() {
        int jm = getTodayJalaliRaw()[1];
        return (jm >= 1 && jm <= 12) ? JALALI_MONTHS[jm - 1] : "";
    }

    private static Bitmap createDayStatusBitmap(String dayFa) {
        int size = 96;
        Bitmap bmp = Bitmap.createBitmap(size, size, Bitmap.Config.ARGB_8888);
        Canvas canvas = new Canvas(bmp);
        Paint paint = new Paint(Paint.ANTI_ALIAS_FLAG);
        paint.setColor(Color.WHITE);
        paint.setTextAlign(Paint.Align.CENTER);
        paint.setTypeface(Typeface.create(Typeface.DEFAULT, Typeface.BOLD));
        paint.setTextSize(dayFa.length() > 1 ? 66f : 78f);

        Paint.FontMetrics fm = paint.getFontMetrics();
        float x = size / 2f;
        float y = (size / 2f) - ((fm.ascent + fm.descent) / 2f);
        canvas.drawText(dayFa, x, y, paint);
        return bmp;
    }

    public static String getTodayIso() {
        java.util.Calendar cal = java.util.Calendar.getInstance();
        return String.format(
            java.util.Locale.US,
            "%04d-%02d-%02d",
            cal.get(java.util.Calendar.YEAR),
            cal.get(java.util.Calendar.MONTH) + 1,
            cal.get(java.util.Calendar.DAY_OF_MONTH)
        );
    }

    public static void scheduleMidnightUpdate(Context context) {
        AlarmManager am = (AlarmManager) context.getSystemService(Context.ALARM_SERVICE);
        if (am == null) return;

        java.util.Calendar nextMidnight = java.util.Calendar.getInstance();
        nextMidnight.add(java.util.Calendar.DAY_OF_YEAR, 1);
        nextMidnight.set(java.util.Calendar.HOUR_OF_DAY, 0);
        nextMidnight.set(java.util.Calendar.MINUTE, 0);
        nextMidnight.set(java.util.Calendar.SECOND, 5);
        nextMidnight.set(java.util.Calendar.MILLISECOND, 0);

        Intent intent = new Intent(context, YadetoBootReceiver.class);
        intent.setAction(YadetoBootReceiver.ACTION_MIDNIGHT_REFRESH);
        intent.setPackage(context.getPackageName());
        PendingIntent pi = PendingIntent.getBroadcast(
            context,
            DAILY_ALARM_ID,
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
        );

        long triggerAt = nextMidnight.getTimeInMillis();
        try {
            // Use RTC_WAKEUP so the device wakes up briefly at 00:00:05 to roll over
            // the Jalali date, day badge icon, daily tasks summary, and widgets.
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                if (am.canScheduleExactAlarms()) {
                    am.setExactAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, triggerAt, pi);
                } else {
                    am.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, triggerAt, pi);
                }
            } else if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                am.setExactAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, triggerAt, pi);
            } else {
                am.setExact(AlarmManager.RTC_WAKEUP, triggerAt, pi);
            }
        } catch (SecurityException se) {
            Log.w(TAG, "scheduleMidnightUpdate security exception, fallback to setAndAllowWhileIdle", se);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                am.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, triggerAt, pi);
            } else {
                am.set(AlarmManager.RTC_WAKEUP, triggerAt, pi);
            }
        }
    }

    public static void saveStatus(
        Context context,
        String dateLabel,
        String summaryLine,
        String detailsText,
        boolean stickyEnabled
    ) {
        saveStatus(context, dateLabel, summaryLine, detailsText, stickyEnabled, null);
    }

    public static void saveStatus(
        Context context,
        String dateLabel,
        String summaryLine,
        String detailsText,
        boolean stickyEnabled,
        String dailySchedulesJson
    ) {
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        SharedPreferences.Editor editor = prefs.edit()
            .putString(KEY_DATE, dateLabel)
            .putString(KEY_SUMMARY, summaryLine)
            .putString(KEY_DETAILS, detailsText)
            .putBoolean(KEY_STICKY, stickyEnabled)
            .putString(KEY_SAVED_DATE, getTodayIso());
        if (dailySchedulesJson != null && !dailySchedulesJson.trim().isEmpty()) {
            editor.putString(KEY_DAILY_SCHEDULES, dailySchedulesJson);
        }
        editor.apply();
        scheduleMidnightUpdate(context);
    }

    /**
     * Checks whether the calendar date has rolled over since the last save.
     * If so, automatically updates the Jalali date label and loads that day's
     * pre-cached tasks/events summary (if synced) without needing to reopen the app.
     */
    public static void refreshDailyStatusPrefsIfDateChanged(Context context) {
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        String todayIso = getTodayIso();
        String savedIso = prefs.getString(KEY_SAVED_DATE, "");
        String dateLabel = prefs.getString(KEY_DATE, "");

        if (!todayIso.equals(savedIso) || dateLabel.isEmpty() || dateLabel.equals("تقویم یادتو")) {
            String nextDateLabel = getTodayJalaliFull();
            String nextSummary = "برای مشاهده و مدیریت برنامه روز لمس کنید";
            String nextDetails = "امروز برنامه‌ای ثبت نشده — برای ثبت کار یا رویداد ضربه بزنید";

            String rawSchedules = prefs.getString(KEY_DAILY_SCHEDULES, "");
            if (rawSchedules != null && !rawSchedules.isEmpty()) {
                try {
                    JSONObject allDays = new JSONObject(rawSchedules);
                    JSONObject dayObj = allDays.optJSONObject(todayIso);
                    if (dayObj != null) {
                        String dl = dayObj.optString("dateLabel", "");
                        String sl = dayObj.optString("summaryLine", "");
                        String dt = dayObj.optString("detailsText", "");
                        if (!dl.isEmpty()) nextDateLabel = dl;
                        if (!sl.isEmpty()) nextSummary = sl;
                        nextDetails = dt;
                    }
                } catch (Exception ignored) {}
            }

            prefs.edit()
                .putString(KEY_DATE, nextDateLabel)
                .putString(KEY_SUMMARY, nextSummary)
                .putString(KEY_DETAILS, nextDetails)
                .putString(KEY_SAVED_DATE, todayIso)
                .apply();
        }
    }

    public static void showOrCancelOngoingNotification(Context context) {
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        boolean sticky = prefs.getBoolean(KEY_STICKY, true);
        NotificationManager nm = (NotificationManager) context.getSystemService(Context.NOTIFICATION_SERVICE);
        if (nm == null) return;

        refreshDailyStatusPrefsIfDateChanged(context);
        scheduleMidnightUpdate(context);

        if (!sticky) {
            nm.cancel(NOTIFICATION_ID);
            return;
        }

        String dateLabel = prefs.getString(KEY_DATE, getTodayJalaliFull());
        String summaryLine = prefs.getString(KEY_SUMMARY, "برنامه امروز آماده است");
        String detailsText = prefs.getString(KEY_DETAILS, "");

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationChannel channel = new NotificationChannel(
                CHANNEL_ID,
                "وضعیت روزانه تقویم و کارها",
                NotificationManager.IMPORTANCE_LOW
            );
            channel.setDescription("نمایش تاریخ روز، کارها و رویدادها در نوار اعلان");
            channel.setShowBadge(false);
            nm.createNotificationChannel(channel);
        }

        String safeDetails = (detailsText != null && !detailsText.trim().isEmpty())
            ? detailsText
            : "امروز برنامه‌ای ثبت نشده — برای ثبت کار یا رویداد ضربه بزنید";

        Intent openIntent = new Intent(context, MainActivity.class);
        openIntent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        PendingIntent pendingIntent = PendingIntent.getActivity(
            context,
            101,
            openIntent,
            PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
        );

        String dayFa = getTodayJalaliDayFa();
        String monthName = getTodayJalaliMonthName();

        RemoteViews compactView = new RemoteViews(context.getPackageName(), R.layout.notification_status);
        compactView.setTextViewText(R.id.notif_day_num, dayFa);
        compactView.setTextViewText(R.id.notif_month_name, monthName);
        compactView.setTextViewText(R.id.notif_date, dateLabel);
        compactView.setTextViewText(R.id.notif_summary, summaryLine);

        RemoteViews expandedView = new RemoteViews(context.getPackageName(), R.layout.notification_status_expanded);
        expandedView.setTextViewText(R.id.notif_exp_day_num, dayFa);
        expandedView.setTextViewText(R.id.notif_exp_month_name, monthName);
        expandedView.setTextViewText(R.id.notif_exp_date, dateLabel);
        expandedView.setTextViewText(R.id.notif_exp_summary, summaryLine);
        expandedView.setTextViewText(R.id.notif_exp_details, safeDetails);

        NotificationCompat.Builder builder = new NotificationCompat.Builder(context, CHANNEL_ID)
            .setColor(0xFF4F46E5)
            .setContentTitle(dateLabel)
            .setContentText(summaryLine)
            .setCustomContentView(compactView)
            .setCustomBigContentView(expandedView)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setSilent(true)
            .setPriority(NotificationCompat.PRIORITY_LOW)
            .setContentIntent(pendingIntent);

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            builder.setSmallIcon(IconCompat.createWithBitmap(createDayStatusBitmap(dayFa)));
        } else {
            builder.setSmallIcon(R.mipmap.ic_launcher);
        }

        try {
            nm.notify(NOTIFICATION_ID, builder.build());
        } catch (SecurityException ignored) {
            // POST_NOTIFICATIONS not granted yet on Android 13+
        }
    }

    public static void updateAllWidgets(Context context) {
        refreshDailyStatusPrefsIfDateChanged(context);
        AppWidgetManager manager = AppWidgetManager.getInstance(context);
        if (manager == null) return;

        ComponentName todayComp = new ComponentName(context, YadetoTodayWidgetProvider.class);
        int[] todayIds = manager.getAppWidgetIds(todayComp);
        if (todayIds != null && todayIds.length > 0) {
            YadetoTodayWidgetProvider.updateWidgets(context, manager, todayIds);
        }

        ComponentName quickComp = new ComponentName(context, YadetoQuickWidgetProvider.class);
        int[] quickIds = manager.getAppWidgetIds(quickComp);
        if (quickIds != null && quickIds.length > 0) {
            YadetoQuickWidgetProvider.updateWidgets(context, manager, quickIds);
        }
    }

    public static void saveAlarmPrefs(Context context, String soundId, boolean vibrate) {
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        prefs.edit()
            .putString(KEY_ALARM_SOUND, soundId)
            .putBoolean(KEY_ALARM_VIBRATE, vibrate)
            .apply();
    }

    public static void recordAlarmFired(Context context, String title, long expectedMs, long actualMs) {
        context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .edit()
            .putString(KEY_LAST_FIRED_TITLE, title != null ? title : "")
            .putLong(KEY_LAST_FIRED_EXPECTED, expectedMs)
            .putLong(KEY_LAST_FIRED_ACTUAL, actualMs)
            .apply();
    }

    public static Notification buildAlarmNotification(
        Context context,
        int alarmId,
        int notifId,
        String title,
        String body,
        String soundId,
        boolean vibrate,
        String itemId,
        String kind
    ) {
        NotificationManager nm = (NotificationManager) context.getSystemService(Context.NOTIFICATION_SERVICE);

        if (nm != null && Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationChannel ch = new NotificationChannel(
                ALARM_CHANNEL_ID,
                "زنگ و یادآوری برنامه",
                NotificationManager.IMPORTANCE_HIGH
            );
            ch.setDescription("هشدار و زنگ یادآوری کارها و رویدادها");
            // Sound is played by YadetoAlarmSoundPlayer according to user's selected soundId
            ch.setSound(null, null);
            ch.enableVibration(false);
            ch.setBypassDnd(true);
            ch.setLockscreenVisibility(Notification.VISIBILITY_PUBLIC);
            nm.createNotificationChannel(ch);
        }

        Intent openIntent = new Intent(context, MainActivity.class);
        openIntent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        PendingIntent openPending = PendingIntent.getActivity(
            context,
            alarmId + 1000,
            openIntent,
            PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
        );

        Intent stopIntent = new Intent(context, YadetoAlarmActionReceiver.class);
        stopIntent.setAction(YadetoAlarmActionReceiver.ACTION_STOP_ALARM);
        stopIntent.putExtra("alarmId", alarmId);
        stopIntent.putExtra("notifId", notifId);
        PendingIntent stopPending = PendingIntent.getBroadcast(
            context,
            alarmId + 3000,
            stopIntent,
            PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
        );

        Intent snoozeIntent = new Intent(context, YadetoAlarmActionReceiver.class);
        snoozeIntent.setAction(YadetoAlarmActionReceiver.ACTION_SNOOZE_ALARM);
        snoozeIntent.putExtra("alarmId", alarmId);
        snoozeIntent.putExtra("notifId", notifId);
        snoozeIntent.putExtra("title", title);
        snoozeIntent.putExtra("body", body);
        snoozeIntent.putExtra("soundId", soundId);
        snoozeIntent.putExtra("vibrate", vibrate);
        snoozeIntent.putExtra("itemId", itemId);
        snoozeIntent.putExtra("kind", kind);
        PendingIntent snoozePending = PendingIntent.getBroadcast(
            context,
            alarmId + 4000,
            snoozeIntent,
            PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
        );

        String safeTitle = (title != null && !title.trim().isEmpty()) ? title : "یادآوری یادتو";
        String safeBody = (body != null && !body.trim().isEmpty()) ? body : "زمان برنامه شما فرا رسیده است";

        NotificationCompat.Builder builder = new NotificationCompat.Builder(context, ALARM_CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_stat_yadeto)
            .setLargeIcon(BitmapFactory.decodeResource(context.getResources(), R.mipmap.ic_launcher_foreground))
            .setColor(0xFF0EA5E9)
            .setContentTitle(safeTitle)
            .setContentText(safeBody)
            .setStyle(new NotificationCompat.BigTextStyle().bigText(safeBody))
            .setCategory(NotificationCompat.CATEGORY_ALARM)
            .setPriority(NotificationCompat.PRIORITY_MAX)
            .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
            .setOngoing(true)
            .setAutoCancel(false)
            .setSound(null)
            .setContentIntent(openPending)
            .setDeleteIntent(stopPending);

        if ("task".equals(kind)) {
            // Task actions:
            // 1) Done ("انجام شد ✓") if itemId present
            if (itemId != null && !itemId.isEmpty()) {
                Intent completeIntent = new Intent(context, YadetoAlarmActionReceiver.class);
                completeIntent.setAction(YadetoAlarmActionReceiver.ACTION_COMPLETE_TASK);
                completeIntent.putExtra("alarmId", alarmId);
                completeIntent.putExtra("notifId", notifId);
                completeIntent.putExtra("itemId", itemId);
                PendingIntent completePending = PendingIntent.getBroadcast(
                    context,
                    alarmId + 5000,
                    completeIntent,
                    PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
                );
                builder.addAction(0, "انجام دادم ✓", completePending);
            }
            // 2) Stop / Not Done ("توقف / انجام نشد ✕")
            builder.addAction(0, "انجام ندادم (توقف)", stopPending);
            // 3) Snooze ("تعویق ۱۰ دقیقه")
            builder.addAction(0, "تعویق ۱۰ دقیقه", snoozePending);
        } else {
            // Event actions:
            // 1) Stop ("توقف زنگ")
            builder.addAction(0, "توقف زنگ", stopPending);
            // 2) Snooze ("تعویق ۱۰ دقیقه")
            builder.addAction(0, "تعویق ۱۰ دقیقه", snoozePending);
        }

        Notification notif = builder.build();
        notif.flags |= Notification.FLAG_INSISTENT;
        return notif;
    }

    public static String scheduleExactAlarm(
        Context context,
        int alarmId,
        String title,
        String body,
        long triggerAtMillis,
        String soundId,
        boolean vibrate
    ) {
        return scheduleExactAlarm(context, alarmId, title, body, triggerAtMillis, soundId, vibrate, "", "event");
    }

    public static String scheduleExactAlarm(
        Context context,
        int alarmId,
        String title,
        String body,
        long triggerAtMillis,
        String soundId,
        boolean vibrate,
        String itemId,
        String kind
    ) {
        if (triggerAtMillis <= System.currentTimeMillis()) return "past";
        AlarmManager am = (AlarmManager) context.getSystemService(Context.ALARM_SERVICE);
        if (am == null) return "error:no_alarm_manager";

        // Persist alarm so it survives device reboot
        try {
            JSONObject obj = new JSONObject();
            obj.put("alarmId", alarmId);
            obj.put("title", title);
            obj.put("body", body);
            obj.put("triggerAtMillis", triggerAtMillis);
            obj.put("soundId", soundId);
            obj.put("vibrate", vibrate);
            obj.put("itemId", itemId != null ? itemId : "");
            obj.put("kind", kind != null ? kind : "event");
            context.getSharedPreferences(ALARMS_PREFS, Context.MODE_PRIVATE)
                .edit()
                .putString(String.valueOf(alarmId), obj.toString())
                .apply();
        } catch (Exception ignored) {}

        Intent intent = new Intent(context, YadetoAlarmReceiver.class);
        intent.setPackage(context.getPackageName());
        intent.putExtra("alarmId", alarmId);
        intent.putExtra("title", title);
        intent.putExtra("body", body);
        intent.putExtra("soundId", soundId);
        intent.putExtra("vibrate", vibrate);
        intent.putExtra("triggerAtMillis", triggerAtMillis);
        intent.putExtra("itemId", itemId != null ? itemId : "");
        intent.putExtra("kind", kind != null ? kind : "event");

        PendingIntent pi = PendingIntent.getBroadcast(
            context,
            alarmId,
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
        );

        Intent openIntent = new Intent(context, MainActivity.class);
        PendingIntent showIntent = PendingIntent.getActivity(
            context,
            alarmId + 50000,
            openIntent,
            PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
        );

        String method;
        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && !am.canScheduleExactAlarms()) {
                am.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, triggerAtMillis, pi);
                method = "setAndAllowWhileIdle";
            } else {
                // setAlarmClock is never deferred by Doze mode and works reliably even when app is closed
                AlarmManager.AlarmClockInfo clockInfo = new AlarmManager.AlarmClockInfo(triggerAtMillis, showIntent);
                am.setAlarmClock(clockInfo, pi);
                method = "setAlarmClock";
            }
        } catch (SecurityException se) {
            Log.w(TAG, "Exact alarm SecurityException, falling back", se);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                am.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, triggerAtMillis, pi);
                method = "fallback_setAndAllowWhileIdle";
            } else {
                am.set(AlarmManager.RTC_WAKEUP, triggerAtMillis, pi);
                method = "fallback_set";
            }
        }

        Log.i(TAG, "Scheduled alarm id=" + alarmId + " method=" + method + " at=" + triggerAtMillis);
        context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .edit()
            .putString(KEY_LAST_SCHED_METHOD, method)
            .apply();
        return method;
    }

    public static void rescheduleAllPersistedAlarms(Context context) {
        SharedPreferences prefs = context.getSharedPreferences(ALARMS_PREFS, Context.MODE_PRIVATE);
        Map<String, ?> all = prefs.getAll();
        long now = System.currentTimeMillis();
        for (Map.Entry<String, ?> entry : all.entrySet()) {
            try {
                JSONObject obj = new JSONObject(String.valueOf(entry.getValue()));
                long triggerAt = obj.getLong("triggerAtMillis");
                if (triggerAt <= now) {
                    prefs.edit().remove(entry.getKey()).apply();
                    continue;
                }
                scheduleExactAlarm(
                    context,
                    obj.getInt("alarmId"),
                    obj.optString("title", "آلارم یادتو"),
                    obj.optString("body", ""),
                    triggerAt,
                    obj.optString("soundId", "classic"),
                    obj.optBoolean("vibrate", true),
                    obj.optString("itemId", ""),
                    obj.optString("kind", "event")
                );
            } catch (Exception ignored) {}
        }
    }

    public static void cancelScheduledAlarm(Context context, int alarmId) {
        context.getSharedPreferences(ALARMS_PREFS, Context.MODE_PRIVATE)
            .edit()
            .remove(String.valueOf(alarmId))
            .apply();

        AlarmManager am = (AlarmManager) context.getSystemService(Context.ALARM_SERVICE);
        if (am == null) return;
        Intent intent = new Intent(context, YadetoAlarmReceiver.class);
        PendingIntent pi = PendingIntent.getBroadcast(
            context,
            alarmId,
            intent,
            PendingIntent.FLAG_NO_CREATE | PendingIntent.FLAG_IMMUTABLE
        );
        if (pi != null) {
            am.cancel(pi);
            pi.cancel();
        }
    }

    // ─── Admin System Notifications & Background Polling ──────────

    public static void saveAuthContext(Context context, String apiUrl, String token, String userId) {
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        String prevUser = prefs.getString(KEY_AUTH_USER_ID, "");
        SharedPreferences.Editor ed = prefs.edit();
        if (apiUrl != null && !apiUrl.trim().isEmpty()) {
            ed.putString(KEY_API_URL, apiUrl.trim());
        }
        ed.putString(KEY_AUTH_TOKEN, token != null ? token.trim() : "");
        ed.putString(KEY_AUTH_USER_ID, userId != null ? userId.trim() : "");
        if (userId != null && !userId.equals(prevUser)) {
            ed.remove(KEY_SHOWN_ADMIN_NOTIFS);
            ed.putString(KEY_SHOWN_ADMIN_USER, userId);
        }
        ed.apply();

        if (token != null && !token.trim().isEmpty()) {
            scheduleNotificationPolling(context);
        }
    }

    public static void saveAiNudgesEnabled(Context context, boolean enabled) {
        context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .edit()
            .putBoolean(KEY_AI_NUDGES_ENABLED, enabled)
            .apply();
    }

    public static void savePendingRoute(Context context, String targetPage, String notifId) {
        context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .edit()
            .putString(KEY_PENDING_ROUTE_PAGE, targetPage != null ? targetPage : "")
            .putString(KEY_PENDING_ROUTE_ID, notifId != null ? notifId : "")
            .apply();
    }

    public static String[] consumePendingRoute(Context context) {
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        String page = prefs.getString(KEY_PENDING_ROUTE_PAGE, "");
        String nid = prefs.getString(KEY_PENDING_ROUTE_ID, "");
        if ((page == null || page.isEmpty()) && (nid == null || nid.isEmpty())) {
            return null;
        }
        prefs.edit()
            .remove(KEY_PENDING_ROUTE_PAGE)
            .remove(KEY_PENDING_ROUTE_ID)
            .apply();
        return new String[] { page != null ? page : "", nid != null ? nid : "" };
    }

    public static int getAdminNotificationOsId(String notifId) {
        if (notifId == null || notifId.isEmpty()) return 95000;
        return 95000 + Math.abs(notifId.hashCode() % 100000);
    }

    private static synchronized boolean markShownIfNew(Context context, String notifId, String userId) {
        if (notifId == null || notifId.trim().isEmpty()) return false;
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        String uid = userId != null ? userId : prefs.getString(KEY_AUTH_USER_ID, "");
        String lastUid = prefs.getString(KEY_SHOWN_ADMIN_USER, "");
        JSONArray arr;
        if (!uid.equals(lastUid)) {
            arr = new JSONArray();
        } else {
            try {
                arr = new JSONArray(prefs.getString(KEY_SHOWN_ADMIN_NOTIFS, "[]"));
            } catch (Exception e) {
                arr = new JSONArray();
            }
        }
        for (int i = 0; i < arr.length(); i++) {
            if (notifId.equals(arr.optString(i))) {
                return false;
            }
        }
        arr.put(notifId);
        // Cap stored IDs to avoid unbounded growth
        if (arr.length() > 100) {
            JSONArray trimmed = new JSONArray();
            for (int i = arr.length() - 100; i < arr.length(); i++) {
                trimmed.put(arr.optString(i));
            }
            arr = trimmed;
        }
        prefs.edit()
            .putString(KEY_SHOWN_ADMIN_NOTIFS, arr.toString())
            .putString(KEY_SHOWN_ADMIN_USER, uid)
            .apply();
        return true;
    }

    private static String defaultLabelForPage(String targetPage) {
        if ("calendar".equals(targetPage)) return "مشاهده تقویم";
        if ("tasks".equals(targetPage)) return "مشاهده کارها";
        if ("notes".equals(targetPage)) return "مشاهده یادداشت‌ها";
        if ("assistant".equals(targetPage)) return "باز کردن دستیار هوشمند";
        if ("pricing".equals(targetPage)) return "مشاهده اشتراک‌ها";
        if ("account".equals(targetPage)) return "حساب کاربری";
        return "باز کردن یادتو";
    }

    public static void showAdminNotification(
        Context context,
        String notifId,
        String title,
        String body,
        String targetPage,
        String actionLabel,
        String actionUrl,
        String userId
    ) {
        if (!markShownIfNew(context, notifId, userId)) {
            return;
        }

        NotificationManager nm = (NotificationManager) context.getSystemService(Context.NOTIFICATION_SERVICE);
        if (nm == null) return;

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationChannel ch = new NotificationChannel(
                ADMIN_CHANNEL_ID,
                "اعلان‌ها و اطلاعیه‌های یادتو",
                NotificationManager.IMPORTANCE_HIGH
            );
            ch.setDescription("اطلاعیه‌ها، پیام‌ها و پیشنهادهای ارسالی از مدیریت یادتو");
            ch.enableVibration(true);
            ch.setShowBadge(true);
            nm.createNotificationChannel(ch);
        }

        String safeTargetPage = (targetPage != null && !targetPage.trim().isEmpty()) ? targetPage.trim() : "home";
        String safeActionUrl = (actionUrl != null) ? actionUrl.trim() : "";

        Intent tapIntent = new Intent(context, YadetoNotifOpenActivity.class);
        tapIntent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        tapIntent.putExtra("yadeto_notif_id", notifId);
        tapIntent.putExtra("yadeto_target_page", safeTargetPage);
        if (!safeActionUrl.isEmpty()) {
            tapIntent.putExtra("yadeto_action_url", safeActionUrl);
        }

        int osId = getAdminNotificationOsId(notifId);
        PendingIntent contentPi = PendingIntent.getActivity(
            context,
            osId,
            tapIntent,
            PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
        );

        String btnLabel = (actionLabel != null && !actionLabel.trim().isEmpty())
            ? actionLabel.trim()
            : (!safeActionUrl.isEmpty() ? "باز کردن لینک" : defaultLabelForPage(safeTargetPage));

        NotificationCompat.Builder builder = new NotificationCompat.Builder(context, ADMIN_CHANNEL_ID)
            .setSmallIcon(R.mipmap.ic_launcher)
            .setColor(0xFF4F46E5)
            .setContentTitle(title != null && !title.isEmpty() ? title : "یادتو")
            .setContentText(body != null ? body : "")
            .setStyle(new NotificationCompat.BigTextStyle().bigText(body != null ? body : ""))
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setCategory(NotificationCompat.CATEGORY_MESSAGE)
            .setAutoCancel(true)
            .setOnlyAlertOnce(true)
            .setContentIntent(contentPi)
            .addAction(0, btnLabel, contentPi);

        try {
            Bitmap largeIcon = BitmapFactory.decodeResource(context.getResources(), R.mipmap.ic_launcher);
            if (largeIcon != null) {
                builder.setLargeIcon(largeIcon);
            }
        } catch (Exception ignored) {}

        try {
            nm.notify(osId, builder.build());
        } catch (SecurityException ignored) {
            // POST_NOTIFICATIONS not granted yet on Android 13+
        }
    }

    public static void scheduleNotificationPolling(Context context) {
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        String token = prefs.getString(KEY_AUTH_TOKEN, "");
        if (token == null || token.trim().isEmpty()) return;

        AlarmManager am = (AlarmManager) context.getSystemService(Context.ALARM_SERVICE);
        if (am == null) return;

        Intent intent = new Intent(context, YadetoBootReceiver.class);
        intent.setAction(YadetoBootReceiver.ACTION_POLL_NOTIFICATIONS);
        PendingIntent pi = PendingIntent.getBroadcast(
            context,
            POLL_ALARM_ID,
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
        );

        long triggerAt = SystemClock.elapsedRealtime() + POLL_INTERVAL_MS;
        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                am.setAndAllowWhileIdle(AlarmManager.ELAPSED_REALTIME_WAKEUP, triggerAt, pi);
            } else {
                am.set(AlarmManager.ELAPSED_REALTIME_WAKEUP, triggerAt, pi);
            }
        } catch (Exception e) {
            Log.w(TAG, "scheduleNotificationPolling failed", e);
        }
    }

    public static void pollAdminNotificationsSync(Context context) {
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        String apiUrl = prefs.getString(KEY_API_URL, "https://app.yadeto.site/api/index.php");
        String token = prefs.getString(KEY_AUTH_TOKEN, "");
        String userId = prefs.getString(KEY_AUTH_USER_ID, "");
        if (token == null || token.trim().isEmpty() || apiUrl == null || apiUrl.trim().isEmpty()) {
            return;
        }

        HttpURLConnection conn = null;
        try {
            conn = (HttpURLConnection) new URL(apiUrl).openConnection();
            conn.setRequestMethod("POST");
            conn.setConnectTimeout(8000);
            conn.setReadTimeout(8000);
            conn.setDoOutput(true);
            conn.setRequestProperty("Content-Type", "application/json");
            conn.setRequestProperty("Authorization", "Bearer " + token);

            byte[] payload = "{\"action\":\"notifications_fetch\"}".getBytes(StandardCharsets.UTF_8);
            try (OutputStream os = conn.getOutputStream()) {
                os.write(payload);
            }

            if (conn.getResponseCode() != 200) {
                return;
            }
            String resp = readStreamUtf8(conn.getInputStream());
            if (!resp.trim().startsWith("[")) {
                return;
            }
            JSONArray arr = new JSONArray(resp);
            for (int i = 0; i < arr.length(); i++) {
                JSONObject obj = arr.optJSONObject(i);
                if (obj == null) continue;
                String id = obj.optString("id", "");
                String title = obj.optString("title", "");
                String body = obj.optString("body", "");
                if (id.isEmpty() || title.isEmpty()) continue;
                String targetPage = obj.optString("target_page", "home");
                String actionLabel = obj.isNull("action_label") ? "" : obj.optString("action_label", "");
                String actionUrl = obj.isNull("action_url") ? "" : obj.optString("action_url", "");
                showAdminNotification(context, id, title, body, targetPage, actionLabel, actionUrl, userId);
            }
        } catch (Exception e) {
            Log.d(TAG, "pollAdminNotificationsSync skipped: " + e.getMessage());
        } finally {
            if (conn != null) conn.disconnect();
        }

        // Proactive AI Agent Nudge (throttled to at most once every 30 min client-side;
        // server enforces 4-hour cooldown, quiet hours, and max 3/day)
        boolean nudgesEnabled = prefs.getBoolean(KEY_AI_NUDGES_ENABLED, true);
        long nowMs = System.currentTimeMillis();
        long lastNudgeMs = prefs.getLong(KEY_LAST_NUDGE_POLL_MS, 0L);
        if (nudgesEnabled && (nowMs - lastNudgeMs) >= 30L * 60L * 1000L) {
            prefs.edit().putLong(KEY_LAST_NUDGE_POLL_MS, nowMs).apply();
            HttpURLConnection nConn = null;
            try {
                nConn = (HttpURLConnection) new URL(apiUrl).openConnection();
                nConn.setRequestMethod("POST");
                nConn.setConnectTimeout(10000);
                nConn.setReadTimeout(20000);
                nConn.setDoOutput(true);
                nConn.setRequestProperty("Content-Type", "application/json");
                nConn.setRequestProperty("Authorization", "Bearer " + token);

                byte[] nPayload = "{\"action\":\"ai_agent_nudge\"}".getBytes(StandardCharsets.UTF_8);
                try (OutputStream os = nConn.getOutputStream()) {
                    os.write(nPayload);
                }

                if (nConn.getResponseCode() == 200) {
                    String nResp = readStreamUtf8(nConn.getInputStream());
                    JSONObject root = new JSONObject(nResp);
                    JSONObject nudge = root.optJSONObject("nudge");
                    if (nudge != null) {
                        String id = nudge.optString("id", "");
                        String title = nudge.optString("title", "");
                        String body = nudge.optString("body", "");
                        String targetPage = nudge.optString("target_page", "home");
                        String actionLabel = nudge.optString("action_label", "مشاهده در یادتو");
                        if (!id.isEmpty() && !title.isEmpty() && !body.isEmpty()) {
                            showAdminNotification(context, id, title, body, targetPage, actionLabel, "", userId);
                        }
                    }
                }
            } catch (Exception e) {
                Log.d(TAG, "ai_agent_nudge poll skipped: " + e.getMessage());
            } finally {
                if (nConn != null) nConn.disconnect();
            }
        }
    }

    public static void markNotificationReadAsync(Context context, String notifId) {
        if (notifId == null || notifId.trim().isEmpty()) return;
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        final String apiUrl = prefs.getString(KEY_API_URL, "https://app.yadeto.site/api/index.php");
        final String token = prefs.getString(KEY_AUTH_TOKEN, "");
        if (token == null || token.trim().isEmpty() || apiUrl == null || apiUrl.trim().isEmpty()) {
            return;
        }
        new Thread(() -> {
            HttpURLConnection conn = null;
            try {
                JSONObject body = new JSONObject();
                body.put("action", "notifications_mark_read");
                body.put("notification_id", notifId);

                conn = (HttpURLConnection) new URL(apiUrl).openConnection();
                conn.setRequestMethod("POST");
                conn.setConnectTimeout(8000);
                conn.setReadTimeout(8000);
                conn.setDoOutput(true);
                conn.setRequestProperty("Content-Type", "application/json");
                conn.setRequestProperty("Authorization", "Bearer " + token);

                try (OutputStream os = conn.getOutputStream()) {
                    os.write(body.toString().getBytes(StandardCharsets.UTF_8));
                }
                conn.getResponseCode();
            } catch (Exception ignored) {
            } finally {
                if (conn != null) conn.disconnect();
            }
        }).start();
    }

    private static String readStreamUtf8(InputStream is) throws Exception {
        if (is == null) return "";
        StringBuilder sb = new StringBuilder();
        try (BufferedReader br = new BufferedReader(new InputStreamReader(is, StandardCharsets.UTF_8))) {
            String line;
            while ((line = br.readLine()) != null) {
                sb.append(line);
            }
        }
        return sb.toString();
    }
}
