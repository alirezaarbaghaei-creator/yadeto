package com.yadeto.app.plugins;

import android.app.AlarmManager;
import android.app.NotificationManager;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.PowerManager;
import android.provider.Settings;
import android.speech.RecognitionListener;
import android.speech.RecognizerIntent;
import android.speech.SpeechRecognizer;

import androidx.core.app.NotificationManagerCompat;

import com.getcapacitor.JSArray;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.yadeto.app.YadetoAlarmActionReceiver;
import com.yadeto.app.YadetoAlarmService;
import com.yadeto.app.YadetoAlarmSoundPlayer;
import com.yadeto.app.YadetoStatusHelper;

import org.json.JSONArray;

import java.util.ArrayList;

@CapacitorPlugin(name = "YadetoStatus")
public class YadetoStatusPlugin extends Plugin {

    private SpeechRecognizer speechRecognizer;

    @Override
    protected void handleOnDestroy() {
        if (speechRecognizer != null) {
            try {
                speechRecognizer.destroy();
            } catch (Exception ignored) {}
            speechRecognizer = null;
        }
        super.handleOnDestroy();
    }

    @PluginMethod
    public void updateStatus(PluginCall call) {
        String dateLabel = call.getString("dateLabel", "Yadeto");
        String summaryLine = call.getString("summaryLine", "");
        String detailsText = call.getString("detailsText", "");
        boolean stickyEnabled = Boolean.TRUE.equals(call.getBoolean("stickyEnabled", true));
        String dailySchedulesJson = call.getString("dailySchedulesJson", "");

        YadetoStatusHelper.saveStatus(getContext(), dateLabel, summaryLine, detailsText, stickyEnabled, dailySchedulesJson);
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

    @PluginMethod
    public void startSpeechListening(PluginCall call) {
        if (getActivity() == null) {
            call.reject("Activity unavailable");
            return;
        }
        getActivity().runOnUiThread(() -> {
            Context ctx = getContext();
            if (!SpeechRecognizer.isRecognitionAvailable(ctx)) {
                call.reject("سرویس تشخیص گفتار روی این دستگاه در دسترس نیست");
                return;
            }
            if (speechRecognizer != null) {
                try {
                    speechRecognizer.destroy();
                } catch (Exception ignored) {}
                speechRecognizer = null;
            }

            speechRecognizer = SpeechRecognizer.createSpeechRecognizer(ctx);
            speechRecognizer.setRecognitionListener(new RecognitionListener() {
                @Override
                public void onReadyForSpeech(Bundle params) {}

                @Override
                public void onBeginningOfSpeech() {}

                @Override
                public void onRmsChanged(float rmsdB) {}

                @Override
                public void onBufferReceived(byte[] buffer) {}

                @Override
                public void onEndOfSpeech() {}

                @Override
                public void onError(int error) {
                    JSObject errObj = new JSObject();
                    errObj.put("code", error);
                    notifyListeners("speechError", errObj);
                    notifyListeners("speechEnd", new JSObject());
                }

                @Override
                public void onResults(Bundle results) {
                    ArrayList<String> matches = results != null
                        ? results.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)
                        : null;
                    String text = (matches != null && !matches.isEmpty()) ? matches.get(0) : "";
                    JSObject resObj = new JSObject();
                    resObj.put("text", text != null ? text.trim() : "");
                    notifyListeners("speechResult", resObj);
                    notifyListeners("speechEnd", new JSObject());
                }

                @Override
                public void onPartialResults(Bundle partialResults) {
                    ArrayList<String> matches = partialResults != null
                        ? partialResults.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)
                        : null;
                    String text = (matches != null && !matches.isEmpty()) ? matches.get(0) : "";
                    if (text != null && !text.trim().isEmpty()) {
                        JSObject pObj = new JSObject();
                        pObj.put("text", text.trim());
                        notifyListeners("speechPartial", pObj);
                    }
                }

                @Override
                public void onEvent(int eventType, Bundle params) {}
            });

            Intent intent = new Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH);
            intent.putExtra(RecognizerIntent.EXTRA_LANGUAGE_MODEL, RecognizerIntent.LANGUAGE_MODEL_FREE_FORM);
            intent.putExtra(RecognizerIntent.EXTRA_LANGUAGE, "fa-IR");
            intent.putExtra(RecognizerIntent.EXTRA_LANGUAGE_PREFERENCE, "fa-IR");
            intent.putExtra(RecognizerIntent.EXTRA_ONLY_RETURN_LANGUAGE_PREFERENCE, true);
            intent.putExtra(RecognizerIntent.EXTRA_PARTIAL_RESULTS, true);
            intent.putExtra(RecognizerIntent.EXTRA_MAX_RESULTS, 1);

            speechRecognizer.startListening(intent);
            call.resolve();
        });
    }

    @PluginMethod
    public void stopSpeechListening(PluginCall call) {
        if (getActivity() != null) {
            getActivity().runOnUiThread(() -> {
                if (speechRecognizer != null) {
                    try {
                        speechRecognizer.stopListening();
                    } catch (Exception ignored) {}
                }
                call.resolve();
            });
        } else {
            call.resolve();
        }
    }

    @PluginMethod
    public void setAuthContext(PluginCall call) {
        String apiUrl = call.getString("apiUrl", "");
        String token = call.getString("token", "");
        String userId = call.getString("userId", "");
        YadetoStatusHelper.saveAuthContext(getContext(), apiUrl, token, userId);
        call.resolve();
    }

    @PluginMethod
    public void setAiNudgesEnabled(PluginCall call) {
        boolean enabled = Boolean.TRUE.equals(call.getBoolean("enabled", true));
        YadetoStatusHelper.saveAiNudgesEnabled(getContext(), enabled);
        call.resolve();
    }

    @PluginMethod
    public void showAdminNotification(PluginCall call) {
        String id = call.getString("id", "");
        String title = call.getString("title", "");
        String body = call.getString("body", "");
        String targetPage = call.getString("targetPage", "home");
        String actionLabel = call.getString("actionLabel", "");
        String actionUrl = call.getString("actionUrl", "");
        String userId = call.getString("userId", "");
        if (id != null && !id.isEmpty() && title != null && !title.isEmpty()) {
            YadetoStatusHelper.showAdminNotification(
                getContext(),
                id,
                title,
                body != null ? body : "",
                targetPage,
                actionLabel,
                actionUrl,
                userId
            );
        }
        call.resolve();
    }

    @PluginMethod
    public void consumePendingNotifRoute(PluginCall call) {
        String[] pair = YadetoStatusHelper.consumePendingRoute(getContext());
        JSObject ret = new JSObject();
        if (pair != null) {
            ret.put("targetPage", pair[0]);
            ret.put("notifId", pair[1]);
        } else {
            ret.put("targetPage", "");
            ret.put("notifId", "");
        }
        call.resolve(ret);
    }
}
