package com.yadeto.app;

import android.app.Notification;
import android.app.Service;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.ServiceInfo;
import android.os.Build;
import android.os.IBinder;
import android.os.PowerManager;
import android.provider.Settings;
import android.util.Log;

public class YadetoAlarmService extends Service {

    private static final String TAG = "YadetoAlarmService";

    public static final String ACTION_START = "com.yadeto.app.ACTION_ALARM_START";
    public static final String ACTION_STOP = "com.yadeto.app.ACTION_ALARM_STOP";

    private PowerManager.WakeLock wakeLock;

    @Override
    public IBinder onBind(Intent intent) {
        return null;
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        String action = intent != null ? intent.getAction() : ACTION_START;

        if (ACTION_STOP.equals(action)) {
            stopPlaybackAndWakeLock();
            stopForeground(STOP_FOREGROUND_REMOVE);
            stopSelf();
            return START_NOT_STICKY;
        }

        SharedPreferences prefs = getSharedPreferences(YadetoStatusHelper.PREFS_NAME, MODE_PRIVATE);
        int alarmId = intent != null ? intent.getIntExtra("alarmId", 1001) : 1001;
        String title = intent != null ? intent.getStringExtra("title") : "آلارم یادتو";
        String body = intent != null ? intent.getStringExtra("body") : "زمان برنامه شما رسید";
        String soundId = intent != null ? intent.getStringExtra("soundId") : null;
        if (soundId == null || soundId.isEmpty()) {
            soundId = prefs.getString(YadetoStatusHelper.KEY_ALARM_SOUND, "classic");
        }
        boolean vibrate = intent != null
            ? intent.getBooleanExtra("vibrate", prefs.getBoolean(YadetoStatusHelper.KEY_ALARM_VIBRATE, true))
            : prefs.getBoolean(YadetoStatusHelper.KEY_ALARM_VIBRATE, true);
        String itemId = intent != null ? intent.getStringExtra("itemId") : "";
        String kind = intent != null ? intent.getStringExtra("kind") : "event";

        int notifId = alarmId + 2000;
        Notification notification = YadetoStatusHelper.buildAlarmNotification(
            this, alarmId, notifId, title, body, soundId, vibrate, itemId, kind
        );

        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                startForeground(notifId, notification, ServiceInfo.FOREGROUND_SERVICE_TYPE_MEDIA_PLAYBACK);
            } else {
                startForeground(notifId, notification);
            }
        } catch (Exception e) {
            Log.e(TAG, "startForeground failed", e);
        }

        acquireWakeLock();
        YadetoAlarmSoundPlayer.start(this, vibrate);

        // Launch full-screen alarm activity from the foreground service context.
        // On Android 10+, startActivity from background is restricted, but a FGS
        // with SYSTEM_ALERT_WINDOW permission can bypass that restriction.
        tryLaunchAlarmActivity(alarmId, notifId, title, body);

        return START_NOT_STICKY;
    }

    private void tryLaunchAlarmActivity(int alarmId, int notifId, String title, String body) {
        try {
            // Check if we can draw overlays (SYSTEM_ALERT_WINDOW) — this is the
            // primary gate for launching activities from background on Android 10+.
            boolean canOverlay = true;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                canOverlay = Settings.canDrawOverlays(this);
            }

            if (canOverlay) {
                Intent openIntent = new Intent(this, YadetoAlarmActivity.class);
                openIntent.putExtra("alarmId", alarmId);
                openIntent.putExtra("notifId", notifId);
                openIntent.putExtra("title", title);
                openIntent.putExtra("body", body);
                openIntent.setFlags(
                    Intent.FLAG_ACTIVITY_NEW_TASK
                    | Intent.FLAG_ACTIVITY_SINGLE_TOP
                    | Intent.FLAG_ACTIVITY_CLEAR_TOP
                );
                startActivity(openIntent);
                Log.i(TAG, "Launched YadetoAlarmActivity from FGS (overlay granted)");
            } else {
                Log.w(TAG, "Cannot launch alarm activity: SYSTEM_ALERT_WINDOW not granted. " +
                    "Relying on notification fullScreenIntent.");
            }
        } catch (Exception e) {
            Log.w(TAG, "Failed to launch alarm activity from FGS", e);
        }
    }

    private void acquireWakeLock() {
        releaseWakeLock();
        try {
            PowerManager pm = (PowerManager) getSystemService(POWER_SERVICE);
            if (pm != null) {
                @SuppressWarnings("deprecation")
                int flags = PowerManager.SCREEN_BRIGHT_WAKE_LOCK
                    | PowerManager.ACQUIRE_CAUSES_WAKEUP
                    | PowerManager.ON_AFTER_RELEASE;
                wakeLock = pm.newWakeLock(flags, "yadeto:alarm_service_wakelock");
                wakeLock.acquire(5 * 60 * 1000L);
            }
        } catch (Exception ignored) {}
    }

    private void releaseWakeLock() {
        if (wakeLock != null && wakeLock.isHeld()) {
            try {
                wakeLock.release();
            } catch (Exception ignored) {}
        }
        wakeLock = null;
    }

    private void stopPlaybackAndWakeLock() {
        YadetoAlarmSoundPlayer.stop(this);
        releaseWakeLock();
    }

    @Override
    public void onDestroy() {
        stopPlaybackAndWakeLock();
        super.onDestroy();
    }
}
