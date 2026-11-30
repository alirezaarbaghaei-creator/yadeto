package com.yadeto.app;

import android.app.Notification;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.os.PowerManager;
import android.util.Log;

import androidx.core.content.ContextCompat;

public class YadetoAlarmReceiver extends BroadcastReceiver {

    private static final String TAG = "YadetoAlarmReceiver";

    @Override
    public void onReceive(Context context, Intent intent) {
        if (intent == null) return;

        PowerManager pm = (PowerManager) context.getSystemService(Context.POWER_SERVICE);
        if (pm != null) {
            @SuppressWarnings("deprecation")
            PowerManager.WakeLock wl = pm.newWakeLock(
                PowerManager.FULL_WAKE_LOCK | PowerManager.ACQUIRE_CAUSES_WAKEUP | PowerManager.ON_AFTER_RELEASE,
                "yadeto:alarm_receiver_wakelock"
            );
            wl.acquire(15_000L);
        }

        int alarmId = intent.getIntExtra("alarmId", 1001);
        String title = intent.getStringExtra("title");
        String body = intent.getStringExtra("body");
        String soundId = intent.getStringExtra("soundId");
        boolean vibrate = intent.getBooleanExtra("vibrate", true);
        String itemId = intent.getStringExtra("itemId");
        String kind = intent.getStringExtra("kind");
        long expectedMs = intent.getLongExtra("triggerAtMillis", 0L);

        long actualMs = System.currentTimeMillis();
        Log.i(TAG, "Alarm fired id=" + alarmId + " title=" + title + " expected=" + expectedMs + " actual=" + actualMs);

        // Record firing telemetry & remove fired alarm from persisted future alarms
        YadetoStatusHelper.recordAlarmFired(context, title, expectedMs, actualMs);
        context.getSharedPreferences(YadetoStatusHelper.ALARMS_PREFS, Context.MODE_PRIVATE)
            .edit()
            .remove(String.valueOf(alarmId))
            .apply();

        int notifId = alarmId + 2000;

        // Primary path: startForegroundService (keeps process alive for reliable MediaPlayer playback)
        boolean fgsStarted = false;
        try {
            Intent svc = new Intent(context, YadetoAlarmService.class);
            svc.setAction(YadetoAlarmService.ACTION_START);
            svc.putExtra("alarmId", alarmId);
            svc.putExtra("title", title);
            svc.putExtra("body", body);
            svc.putExtra("soundId", soundId);
            svc.putExtra("vibrate", vibrate);
            svc.putExtra("itemId", itemId);
            svc.putExtra("kind", kind);
            ContextCompat.startForegroundService(context, svc);
            fgsStarted = true;
        } catch (Exception e) {
            Log.w(TAG, "ForegroundService blocked/failed, using direct notification fallback", e);
        }

        if (!fgsStarted) {
            YadetoAlarmSoundPlayer.start(context, vibrate);
            Notification notif = YadetoStatusHelper.buildAlarmNotification(
                context, alarmId, notifId, title, body, soundId, vibrate, itemId, kind
            );
            NotificationManager nm = (NotificationManager) context.getSystemService(Context.NOTIFICATION_SERVICE);
            if (nm != null) {
                try {
                    nm.notify(notifId, notif);
                } catch (SecurityException se) {
                    Log.e(TAG, "Notification permission denied", se);
                }
            }

            // FGS failed, try launching alarm activity directly as last resort
            try {
                boolean canOverlay = true;
                if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.M) {
                    canOverlay = android.provider.Settings.canDrawOverlays(context);
                }
                if (canOverlay) {
                    Intent openIntent = new Intent(context, YadetoAlarmActivity.class);
                    openIntent.putExtra("alarmId", alarmId);
                    openIntent.putExtra("notifId", notifId);
                    openIntent.putExtra("title", title);
                    openIntent.putExtra("body", body);
                    openIntent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP | Intent.FLAG_ACTIVITY_CLEAR_TOP);
                    context.startActivity(openIntent);
                }
            } catch (Exception ignored) {}
        }
    }
}
