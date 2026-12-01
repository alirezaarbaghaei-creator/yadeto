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
            Log.e(TAG, "startForeground failed, posting notification directly", e);
            try {
                android.app.NotificationManager nm = (android.app.NotificationManager) getSystemService(NOTIFICATION_SERVICE);
                if (nm != null) {
                    nm.notify(notifId, notification);
                }
            } catch (Exception ignored) {}
        }

        acquireWakeLock();
        YadetoAlarmSoundPlayer.start(this, soundId, vibrate);

        return START_NOT_STICKY;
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
