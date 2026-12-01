package com.yadeto.app.plugins;

import android.app.Activity;
import android.app.AlarmManager;
import android.app.NotificationManager;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.media.AudioAttributes;
import android.media.MediaPlayer;
import android.net.Uri;
import android.os.Build;
import android.os.PowerManager;
import android.provider.Settings;
import android.speech.RecognizerIntent;
import android.speech.tts.TextToSpeech;

import androidx.activity.result.ActivityResult;
import androidx.core.app.NotificationManagerCompat;

import com.getcapacitor.JSArray;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.ActivityCallback;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.yadeto.app.YadetoAlarmActionReceiver;
import com.yadeto.app.YadetoAlarmService;
import com.yadeto.app.YadetoAlarmSoundPlayer;
import com.yadeto.app.YadetoStatusHelper;

import org.json.JSONArray;

import java.io.File;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;

@CapacitorPlugin(name = "YadetoStatus")
public class YadetoStatusPlugin extends Plugin {

    private TextToSpeech tts;
    private volatile boolean ttsReady = false;
    private MediaPlayer ttsMediaPlayer;
    private volatile boolean ttsCancelled = false;

    @Override
    protected void handleOnDestroy() {
        stopTtsPlayback();
        if (tts != null) {
            try {
                tts.stop();
                tts.shutdown();
            } catch (Exception ignored) {}
            tts = null;
            ttsReady = false;
        }
        super.handleOnDestroy();
    }

    @PluginMethod
    public void updateStatus(PluginCall call) {
        String dateLabel = call.getString("dateLabel", "Yadeto");
        String summaryLine = call.getString("summaryLine", "");
        String detailsText = call.getString("detailsText", "");
        boolean stickyEnabled = Boolean.TRUE.equals(call.getBoolean("stickyEnabled", true));

        YadetoStatusHelper.saveStatus(getContext(), dateLabel, summaryLine, detailsText, stickyEnabled);
        YadetoStatusHelper.showOrCancelOngoingNotification(getContext());
        YadetoStatusHelper.updateAllWidgets(getContext());

        call.resolve();
    }

    @PluginMethod
    public void saveAlarmPrefs(PluginCall call) {
        String soundId = call.getString("soundId", "classic");
        boolean vibrate = Boolean.TRUE.equals(call.getBoolean("vibrate", true));
        YadetoStatusHelper.saveAlarmPrefs(getContext(), soundId, vibrate);
        call.resolve();
    }

    @PluginMethod
    public void scheduleAlarm(PluginCall call) {
        int alarmId = call.getInt("alarmId", 1001);
        String title = call.getString("title", "آلارم یادتو");
        String body = call.getString("body", "زمان برنامه شما رسید");
        long triggerAtMs = 0L;
        Object rawTrigger = call.getData().opt("triggerAtMs");
        if (rawTrigger instanceof Number) {
            triggerAtMs = ((Number) rawTrigger).longValue();
        } else if (rawTrigger != null) {
            try {
                triggerAtMs = Long.parseLong(String.valueOf(rawTrigger));
            } catch (Exception ignored) {}
        }
        String soundId = call.getString("soundId", "classic");
        boolean vibrate = Boolean.TRUE.equals(call.getBoolean("vibrate", true));
        String itemId = call.getString("itemId", "");
        String kind = call.getString("kind", "event");

        String method = YadetoStatusHelper.scheduleExactAlarm(
            getContext(),
            alarmId,
            title,
            body,
            triggerAtMs,
            soundId,
            vibrate,
            itemId,
            kind
        );

        boolean canExact = true;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            AlarmManager am = (AlarmManager) getContext().getSystemService(Context.ALARM_SERVICE);
            canExact = am != null && am.canScheduleExactAlarms();
        }
        boolean notificationsEnabled = NotificationManagerCompat.from(getContext()).areNotificationsEnabled();

        JSObject ret = new JSObject();
        ret.put("scheduled", !"past".equals(method) && !method.startsWith("error:"));
        ret.put("method", method);
        ret.put("canExact", canExact);
        ret.put("notificationsEnabled", notificationsEnabled);
        ret.put("triggerAtMs", triggerAtMs);
        call.resolve(ret);
    }

    @PluginMethod
    public void getAlarmDiagnostics(PluginCall call) {
        Context ctx = getContext();
        SharedPreferences statusPrefs = ctx.getSharedPreferences(YadetoStatusHelper.PREFS_NAME, Context.MODE_PRIVATE);
        SharedPreferences alarmPrefs = ctx.getSharedPreferences(YadetoStatusHelper.ALARMS_PREFS, Context.MODE_PRIVATE);

        JSArray alarms = new JSArray();
        for (java.util.Map.Entry<String, ?> entry : alarmPrefs.getAll().entrySet()) {
            try {
                org.json.JSONObject obj = new org.json.JSONObject(String.valueOf(entry.getValue()));
                JSObject item = new JSObject();
                item.put("alarmId", obj.optInt("alarmId"));
                item.put("title", obj.optString("title"));
                item.put("triggerAtMillis", obj.optLong("triggerAtMillis"));
                item.put("kind", obj.optString("kind"));
                alarms.put(item);
            } catch (Exception ignored) {}
        }

        JSObject ret = new JSObject();
        ret.put("persistedCount", alarms.length());
        ret.put("alarms", alarms);
        ret.put("lastScheduleMethod", statusPrefs.getString(YadetoStatusHelper.KEY_LAST_SCHED_METHOD, "none"));
        ret.put("lastFiredTitle", statusPrefs.getString(YadetoStatusHelper.KEY_LAST_FIRED_TITLE, ""));
        ret.put("lastFiredExpectedMs", statusPrefs.getLong(YadetoStatusHelper.KEY_LAST_FIRED_EXPECTED, 0L));
        ret.put("lastFiredActualMs", statusPrefs.getLong(YadetoStatusHelper.KEY_LAST_FIRED_ACTUAL, 0L));
        call.resolve(ret);
    }

    @PluginMethod
    public void cancelAlarm(PluginCall call) {
        int alarmId = call.getInt("alarmId", 1001);
        YadetoStatusHelper.cancelScheduledAlarm(getContext(), alarmId);
        call.resolve();
    }

    @PluginMethod
    public void stopActiveAlarm(PluginCall call) {
        YadetoAlarmSoundPlayer.stop(getContext());
        try {
            Intent stopIntent = new Intent(getContext(), YadetoAlarmService.class);
            stopIntent.setAction(YadetoAlarmService.ACTION_STOP);
            getContext().stopService(stopIntent);
        } catch (Exception ignored) {}
        call.resolve();
    }

    @PluginMethod
    public void consumeCompletedTasks(PluginCall call) {
        SharedPreferences prefs = getContext().getSharedPreferences(
            YadetoAlarmActionReceiver.COMPLETED_PREFS,
            Context.MODE_PRIVATE
        );
        String raw = prefs.getString(YadetoAlarmActionReceiver.KEY_COMPLETED_IDS, "[]");
        prefs.edit().putString(YadetoAlarmActionReceiver.KEY_COMPLETED_IDS, "[]").apply();

        JSObject ret = new JSObject();
        try {
            JSONArray parsed = new JSONArray(raw);
            JSArray out = new JSArray();
            for (int i = 0; i < parsed.length(); i++) {
                out.put(parsed.getString(i));
            }
            ret.put("ids", out);
        } catch (Exception e) {
            ret.put("ids", new JSArray());
        }
        call.resolve(ret);
    }

    @PluginMethod
    public void checkAlarmPermissions(PluginCall call) {
        Context ctx = getContext();
        String pkg = ctx.getPackageName();

        boolean notifications = NotificationManagerCompat.from(ctx).areNotificationsEnabled();

        boolean exactAlarm = true;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            AlarmManager am = (AlarmManager) ctx.getSystemService(Context.ALARM_SERVICE);
            exactAlarm = am != null && am.canScheduleExactAlarms();
        }

        boolean batteryIgnored = true;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            PowerManager pm = (PowerManager) ctx.getSystemService(Context.POWER_SERVICE);
            batteryIgnored = pm != null && pm.isIgnoringBatteryOptimizations(pkg);
        }

        boolean fullScreenIntent = true;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
            NotificationManager nm = (NotificationManager) ctx.getSystemService(Context.NOTIFICATION_SERVICE);
            fullScreenIntent = nm != null && nm.canUseFullScreenIntent();
        }

        boolean canDrawOverlays = true;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            canDrawOverlays = Settings.canDrawOverlays(ctx);
        }

        JSObject ret = new JSObject();
        ret.put("notifications", notifications);
        ret.put("exactAlarm", exactAlarm);
        ret.put("batteryIgnored", batteryIgnored);
        ret.put("fullScreenIntent", fullScreenIntent);
        ret.put("canDrawOverlays", canDrawOverlays);
        ret.put("allGranted", notifications && exactAlarm && batteryIgnored && fullScreenIntent && canDrawOverlays);
        call.resolve(ret);
    }

    @PluginMethod
    public void requestAlarmPermission(PluginCall call) {
        String type = call.getString("type", "battery");
        Context ctx = getContext();
        String pkg = ctx.getPackageName();
        Intent intent = null;

        try {
            if ("battery".equals(type) && Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                intent = new Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS);
                intent.setData(Uri.parse("package:" + pkg));
            } else if ("exactAlarm".equals(type) && Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                intent = new Intent(Settings.ACTION_REQUEST_SCHEDULE_EXACT_ALARM);
                intent.setData(Uri.parse("package:" + pkg));
            } else if ("fullScreenIntent".equals(type) && Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
                intent = new Intent(Settings.ACTION_MANAGE_APP_USE_FULL_SCREEN_INTENT);
                intent.setData(Uri.parse("package:" + pkg));
            } else if ("overlay".equals(type) && Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                intent = new Intent(Settings.ACTION_MANAGE_OVERLAY_PERMISSION);
                intent.setData(Uri.parse("package:" + pkg));
            } else if ("notifications".equals(type) && Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                intent = new Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS);
                intent.putExtra(Settings.EXTRA_APP_PACKAGE, pkg);
            }

            if (intent == null) {
                intent = new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS);
                intent.setData(Uri.parse("package:" + pkg));
            }
            intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            ctx.startActivity(intent);
            call.resolve();
        } catch (Exception e) {
            try {
                Intent fallback = new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS);
                fallback.setData(Uri.parse("package:" + pkg));
                fallback.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                ctx.startActivity(fallback);
                call.resolve();
            } catch (Exception e2) {
                call.reject("Cannot open permission settings", e2);
            }
        }
    }

    private synchronized void stopTtsPlayback() {
        ttsCancelled = true;
        if (tts != null) {
            try {
                tts.stop();
            } catch (Exception ignored) {}
        }
        if (ttsMediaPlayer != null) {
            try {
                if (ttsMediaPlayer.isPlaying()) ttsMediaPlayer.stop();
                ttsMediaPlayer.release();
            } catch (Exception ignored) {}
            ttsMediaPlayer = null;
        }
    }

    private boolean isPersianTtsAvailable(TextToSpeech engine) {
        if (engine == null) return false;
        try {
            int r1 = engine.isLanguageAvailable(new Locale("fa", "IR"));
            int r2 = engine.isLanguageAvailable(new Locale("fa"));
            return r1 >= TextToSpeech.LANG_AVAILABLE || r2 >= TextToSpeech.LANG_AVAILABLE;
        } catch (Exception e) {
            return false;
        }
    }

    private List<String> splitTtsChunks(String text, int maxLen) {
        List<String> chunks = new ArrayList<>();
        String remaining = text.trim();
        while (!remaining.isEmpty()) {
            if (remaining.length() <= maxLen) {
                chunks.add(remaining);
                break;
            }
            int cut = remaining.lastIndexOf(' ', maxLen);
            if (cut <= 0) cut = maxLen;
            chunks.add(remaining.substring(0, cut).trim());
            remaining = remaining.substring(cut).trim();
        }
        return chunks;
    }

    private boolean playCillaTtsStream(String baseUrl, String text, String voice) {
        if (baseUrl == null || baseUrl.trim().isEmpty()) return false;
        String cleanUrl = baseUrl.trim().replaceAll("/+$", "");
        String endpoint = cleanUrl + "/api/tts/stream";
        String safeVoice = (voice != null && !voice.trim().isEmpty()) ? voice.trim() : "parisa.wav";

        File tempFile = null;
        try {
            HttpURLConnection conn = (HttpURLConnection) new URL(endpoint).openConnection();
            conn.setRequestMethod("POST");
            conn.setDoOutput(true);
            conn.setConnectTimeout(6000);
            conn.setReadTimeout(20000);
            conn.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8");

            String body = "text=" + URLEncoder.encode(text, "UTF-8")
                + "&model=" + URLEncoder.encode("mini", "UTF-8")
                + "&voice=" + URLEncoder.encode(safeVoice, "UTF-8");
            try (OutputStream os = conn.getOutputStream()) {
                os.write(body.getBytes(StandardCharsets.UTF_8));
            }

            if (conn.getResponseCode() != 200) {
                conn.disconnect();
                return false;
            }

            tempFile = new File(getContext().getCacheDir(), "yadeto_cilla_tts.wav");
            try (InputStream in = conn.getInputStream(); FileOutputStream out = new FileOutputStream(tempFile)) {
                byte[] buf = new byte[4096];
                int n;
                while ((n = in.read(buf)) != -1) {
                    if (ttsCancelled) break;
                    out.write(buf, 0, n);
                }
            }
            conn.disconnect();
            if (ttsCancelled || !tempFile.exists() || tempFile.length() == 0) return false;

            MediaPlayer mp = new MediaPlayer();
            mp.setAudioAttributes(new AudioAttributes.Builder()
                .setUsage(AudioAttributes.USAGE_MEDIA)
                .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH)
                .build());
            mp.setDataSource(tempFile.getAbsolutePath());
            mp.setVolume(1.0f, 1.0f);
            final File cleanupFile = tempFile;
            mp.setOnCompletionListener(p -> {
                try { p.release(); } catch (Exception ignored) {}
                synchronized (this) {
                    if (ttsMediaPlayer == p) ttsMediaPlayer = null;
                }
                if (cleanupFile.exists()) {
                    //noinspection ResultOfMethodCallIgnored
                    cleanupFile.delete();
                }
            });
            mp.setOnErrorListener((p, what, extra) -> {
                try { p.release(); } catch (Exception ignored) {}
                synchronized (this) {
                    if (ttsMediaPlayer == p) ttsMediaPlayer = null;
                }
                if (cleanupFile.exists()) {
                    //noinspection ResultOfMethodCallIgnored
                    cleanupFile.delete();
                }
                return true;
            });
            synchronized (this) {
                if (ttsCancelled) {
                    mp.release();
                    return false;
                }
                ttsMediaPlayer = mp;
            }
            mp.prepare();
            mp.start();
            return true;
        } catch (Exception e) {
            if (tempFile != null && tempFile.exists()) {
                //noinspection ResultOfMethodCallIgnored
                tempFile.delete();
            }
            return false;
        }
    }

    private boolean playOnlinePersianTts(String text) {
        List<String> chunks = splitTtsChunks(text, 170);
        if (chunks.isEmpty()) return false;
        ttsCancelled = false;

        final boolean[] firstChunkReady = { false };
        final Object initLock = new Object();

        new Thread(() -> {
            for (int idx = 0; idx < chunks.size(); idx++) {
                if (ttsCancelled) break;
                File tempFile = null;
                try {
                    String encoded = URLEncoder.encode(chunks.get(idx), "UTF-8");
                    String urlStr = "https://translate.google.com/translate_tts?ie=UTF-8&tl=fa&client=tw-ob&q=" + encoded;
                    HttpURLConnection conn = (HttpURLConnection) new URL(urlStr).openConnection();
                    conn.setRequestProperty("User-Agent", "Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36");
                    conn.setConnectTimeout(6000);
                    conn.setReadTimeout(7000);
                    if (conn.getResponseCode() != 200) {
                        conn.disconnect();
                        break;
                    }
                    tempFile = new File(getContext().getCacheDir(), "yadeto_tts_" + idx + ".mp3");
                    try (InputStream in = conn.getInputStream(); FileOutputStream out = new FileOutputStream(tempFile)) {
                        byte[] buf = new byte[4096];
                        int n;
                        while ((n = in.read(buf)) != -1) {
                            if (ttsCancelled) break;
                            out.write(buf, 0, n);
                        }
                    }
                    conn.disconnect();
                    if (ttsCancelled || !tempFile.exists() || tempFile.length() == 0) break;

                    if (idx == 0) {
                        synchronized (initLock) {
                            firstChunkReady[0] = true;
                            initLock.notifyAll();
                        }
                    }

                    final Object lock = new Object();
                    final boolean[] done = { false };
                    MediaPlayer mp = new MediaPlayer();
                    mp.setAudioAttributes(new AudioAttributes.Builder()
                        .setUsage(AudioAttributes.USAGE_MEDIA)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH)
                        .build());
                    mp.setDataSource(tempFile.getAbsolutePath());
                    mp.setVolume(1.0f, 1.0f);
                    mp.setOnCompletionListener(p -> {
                        synchronized (lock) {
                            done[0] = true;
                            lock.notifyAll();
                        }
                    });
                    mp.setOnErrorListener((p, what, extra) -> {
                        synchronized (lock) {
                            done[0] = true;
                            lock.notifyAll();
                        }
                        return true;
                    });
                    synchronized (this) {
                        if (ttsCancelled) {
                            mp.release();
                            break;
                        }
                        ttsMediaPlayer = mp;
                    }
                    mp.prepare();
                    mp.start();
                    synchronized (lock) {
                        while (!done[0] && !ttsCancelled) {
                            lock.wait(15000);
                        }
                    }
                    synchronized (this) {
                        if (ttsMediaPlayer == mp) ttsMediaPlayer = null;
                    }
                    try {
                        mp.release();
                    } catch (Exception ignored) {}
                } catch (Exception ignored) {
                    break;
                } finally {
                    if (tempFile != null && tempFile.exists()) {
                        //noinspection ResultOfMethodCallIgnored
                        tempFile.delete();
                    }
                }
            }
            synchronized (initLock) {
                initLock.notifyAll();
            }
        }).start();

        synchronized (initLock) {
            try {
                initLock.wait(6500);
            } catch (InterruptedException ignored) {}
        }
        return firstChunkReady[0];
    }

    @PluginMethod
    public void recognizeSpeech(PluginCall call) {
        try {
            Intent intent = new Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH);
            intent.putExtra(RecognizerIntent.EXTRA_LANGUAGE_MODEL, RecognizerIntent.LANGUAGE_MODEL_FREE_FORM);
            intent.putExtra(RecognizerIntent.EXTRA_LANGUAGE, "fa-IR");
            intent.putExtra(RecognizerIntent.EXTRA_LANGUAGE_PREFERENCE, "fa-IR");
            intent.putExtra(RecognizerIntent.EXTRA_ONLY_RETURN_LANGUAGE_PREFERENCE, true);
            intent.putExtra(RecognizerIntent.EXTRA_PROMPT, "به فارسی صحبت کنید...");
            startActivityForResult(call, intent, "handleSpeechResult");
        } catch (Exception e) {
            call.reject("سرویس تشخیص گفتار روی این دستگاه در دسترس نیست", e);
        }
    }

    @ActivityCallback
    private void handleSpeechResult(PluginCall call, ActivityResult result) {
        if (call == null) return;
        JSObject ret = new JSObject();
        if (result.getResultCode() == Activity.RESULT_OK && result.getData() != null) {
            ArrayList<String> matches = result.getData().getStringArrayListExtra(RecognizerIntent.EXTRA_RESULTS);
            String text = (matches != null && !matches.isEmpty()) ? matches.get(0) : "";
            ret.put("text", text != null ? text.trim() : "");
        } else {
            ret.put("text", "");
        }
        call.resolve(ret);
    }

    @PluginMethod
    public void speakText(PluginCall call) {
        String text = call.getString("text", "");
        String lang = call.getString("lang", "fa-IR");
        String cillaTtsUrl = call.getString("cillaTtsUrl", "");
        String voice = call.getString("voice", "parisa.wav");
        if (text == null || text.trim().isEmpty()) {
            JSObject ret = new JSObject();
            ret.put("spoken", false);
            call.resolve(ret);
            return;
        }
        final String cleanText = text.trim();
        final Locale targetLocale = Locale.forLanguageTag(lang != null && !lang.isEmpty() ? lang : "fa-IR");
        stopTtsPlayback();
        ttsCancelled = false;

        // 1. Primary if configured: Cilla Persian TTS REST API (/api/tts/stream)
        if (cillaTtsUrl != null && !cillaTtsUrl.trim().isEmpty()) {
            new Thread(() -> {
                boolean cillaOk = playCillaTtsStream(cillaTtsUrl, cleanText, voice);
                if (cillaOk) {
                    JSObject ret = new JSObject();
                    ret.put("spoken", true);
                    ret.put("engine", "cilla");
                    call.resolve(ret);
                } else {
                    speakViaDeviceOrOnline(call, cleanText, targetLocale);
                }
            }).start();
            return;
        }

        new Thread(() -> speakViaDeviceOrOnline(call, cleanText, targetLocale)).start();
    }

    private void speakViaDeviceOrOnline(PluginCall call, String cleanText, Locale targetLocale) {
        if (tts != null && ttsReady && isPersianTtsAvailable(tts)) {
            int langRes = tts.setLanguage(targetLocale);
            if (langRes == TextToSpeech.LANG_MISSING_DATA || langRes == TextToSpeech.LANG_NOT_SUPPORTED) {
                tts.setLanguage(new Locale("fa"));
            }
            tts.setSpeechRate(1.0f);
            int res = tts.speak(cleanText, TextToSpeech.QUEUE_FLUSH, null, "yadeto_tts");
            if (res == TextToSpeech.SUCCESS) {
                JSObject ret = new JSObject();
                ret.put("spoken", true);
                ret.put("engine", "android_tts");
                call.resolve(ret);
                return;
            }
        }

        if (tts == null) {
            final Object ttsInitLock = new Object();
            final boolean[] initDone = { false };
            tts = new TextToSpeech(getContext().getApplicationContext(), status -> {
                if (status == TextToSpeech.SUCCESS && tts != null) {
                    ttsReady = true;
                }
                synchronized (ttsInitLock) {
                    initDone[0] = true;
                    ttsInitLock.notifyAll();
                }
            });
            synchronized (ttsInitLock) {
                try {
                    if (!initDone[0]) ttsInitLock.wait(2500);
                } catch (InterruptedException ignored) {}
            }
            if (ttsReady && isPersianTtsAvailable(tts)) {
                int langRes = tts.setLanguage(targetLocale);
                if (langRes == TextToSpeech.LANG_MISSING_DATA || langRes == TextToSpeech.LANG_NOT_SUPPORTED) {
                    tts.setLanguage(new Locale("fa"));
                }
                tts.setSpeechRate(1.0f);
                int res = tts.speak(cleanText, TextToSpeech.QUEUE_FLUSH, null, "yadeto_tts");
                if (res == TextToSpeech.SUCCESS) {
                    JSObject ret = new JSObject();
                    ret.put("spoken", true);
                    ret.put("engine", "android_tts");
                    call.resolve(ret);
                    return;
                }
            }
        }

        boolean onlineOk = playOnlinePersianTts(cleanText);
        JSObject ret = new JSObject();
        ret.put("spoken", onlineOk);
        ret.put("engine", onlineOk ? "online_tts" : "none");
        call.resolve(ret);
    }

    @PluginMethod
    public void stopSpeaking(PluginCall call) {
        stopTtsPlayback();
        call.resolve();
    }
}
