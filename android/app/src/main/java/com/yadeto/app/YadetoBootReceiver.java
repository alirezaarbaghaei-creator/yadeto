package com.yadeto.app;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;

public class YadetoBootReceiver extends BroadcastReceiver {
    public static final String ACTION_MIDNIGHT_REFRESH = "com.yadeto.app.ACTION_MIDNIGHT_REFRESH";
    public static final String ACTION_POLL_NOTIFICATIONS = "com.yadeto.app.ACTION_POLL_NOTIFICATIONS";
    public static final String ACTION_TIME_SET_CUSTOM = "android.intent.action.TIME_SET";
    public static final String ACTION_QUICKBOOT_POWERON = "android.intent.action.QUICKBOOT_POWERON";
    public static final String ACTION_EXACT_ALARM_PERMISSION_CHANGED =
        "android.app.action.SCHEDULE_EXACT_ALARM_PERMISSION_STATE_CHANGED";

    @Override
    public void onReceive(Context context, Intent intent) {
        String action = intent != null ? intent.getAction() : null;
        if (ACTION_POLL_NOTIFICATIONS.equals(action)) {
            final PendingResult pendingResult = goAsync();
            final Context appCtx = context.getApplicationContext();
            new Thread(() -> {
                try {
                    YadetoStatusHelper.pollAdminNotificationsSync(appCtx);
                } finally {
                    YadetoStatusHelper.scheduleNotificationPolling(appCtx);
                    pendingResult.finish();
                }
            }).start();
            return;
        }
        if (Intent.ACTION_BOOT_COMPLETED.equals(action)
                || ACTION_QUICKBOOT_POWERON.equals(action)
                || Intent.ACTION_MY_PACKAGE_REPLACED.equals(action)
                || Intent.ACTION_DATE_CHANGED.equals(action)
                || ACTION_MIDNIGHT_REFRESH.equals(action)
                || Intent.ACTION_TIMEZONE_CHANGED.equals(action)
                || ACTION_TIME_SET_CUSTOM.equals(action)
                || ACTION_EXACT_ALARM_PERMISSION_CHANGED.equals(action)) {
            YadetoStatusHelper.showOrCancelOngoingNotification(context);
            YadetoStatusHelper.updateAllWidgets(context);
            // Restore alarms after reboot, app update, clock/time-zone changes,
            // and when exact-alarm access is granted from Android Settings.
            YadetoStatusHelper.rescheduleAllPersistedAlarms(context);
            if (Intent.ACTION_DATE_CHANGED.equals(action)
                    || ACTION_MIDNIGHT_REFRESH.equals(action)
                    || Intent.ACTION_TIMEZONE_CHANGED.equals(action)
                    || ACTION_TIME_SET_CUSTOM.equals(action)
                    || Intent.ACTION_BOOT_COMPLETED.equals(action)) {
                YadetoStatusHelper.scheduleMidnightUpdate(context);
            }
            if (Intent.ACTION_BOOT_COMPLETED.equals(action)
                    || ACTION_QUICKBOOT_POWERON.equals(action)
                    || Intent.ACTION_MY_PACKAGE_REPLACED.equals(action)) {
                YadetoStatusHelper.scheduleNotificationPolling(context);
            }
        }
    }
}
