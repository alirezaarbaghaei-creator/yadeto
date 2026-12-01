package com.yadeto.app;

import android.content.Context;
import android.content.res.AssetFileDescriptor;
import android.media.AudioAttributes;
import android.media.AudioFocusRequest;
import android.media.AudioFormat;
import android.media.AudioManager;
import android.media.AudioTrack;
import android.media.MediaPlayer;
import android.net.Uri;
import android.os.Build;
import android.os.VibrationEffect;
import android.os.Vibrator;
import android.os.VibratorManager;
import android.util.Log;

/**
 * Single-owner native alarm sound + vibration player.
 * Uses MediaPlayer with R.raw.yadeto_alarm (USAGE_ALARM), requests AudioFocus,
 * falls back to synthesized AudioTrack if needed, and prevents concurrent players.
 */
public final class YadetoAlarmSoundPlayer {

    private static final String TAG = "YadetoAlarmSound";

    private static MediaPlayer activePlayer;
    private static Vibrator activeVibrator;
    private static AudioFocusRequest activeFocusRequest;
    private static int savedAlarmVolume = -1;
    private static volatile boolean playingTone = false;
    private static Thread toneThread;

    private YadetoAlarmSoundPlayer() {}

    public static synchronized void start(Context context, boolean vibrate) {
        String soundId = context.getSharedPreferences(YadetoStatusHelper.PREFS_NAME, Context.MODE_PRIVATE)
            .getString(YadetoStatusHelper.KEY_ALARM_SOUND, "classic");
        start(context, soundId, vibrate);
    }

    public static synchronized void start(Context context, String soundId, boolean vibrate) {
        stop(context);

        if (soundId == null || soundId.trim().isEmpty()) {
            soundId = context.getSharedPreferences(YadetoStatusHelper.PREFS_NAME, Context.MODE_PRIVATE)
                .getString(YadetoStatusHelper.KEY_ALARM_SOUND, "classic");
        }
        final String resolvedSound = soundId != null ? soundId.trim() : "classic";

        requestAlarmAudioFocus(context);
        int usage = ensureAudibleAlarmVolume(context);

        if ("chime".equals(resolvedSound) || "digital".equals(resolvedSound) || "marimba".equals(resolvedSound)) {
            startSynthesizedAlarm(usage, resolvedSound);
        } else {
            boolean startedPlayer = false;
            AssetFileDescriptor afd = null;
            try {
                MediaPlayer mp = new MediaPlayer();
                mp.setAudioAttributes(new AudioAttributes.Builder()
                    .setUsage(usage)
                    .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                    .build());
                afd = context.getResources().openRawResourceFd(R.raw.yadeto_alarm);
                if (afd != null) {
                    mp.setDataSource(afd.getFileDescriptor(), afd.getStartOffset(), afd.getLength());
                } else {
                    Uri uri = Uri.parse("android.resource://" + context.getPackageName() + "/" + R.raw.yadeto_alarm);
                    mp.setDataSource(context.getApplicationContext(), uri);
                }
                mp.setLooping(true);
                mp.setVolume(1.0f, 1.0f);
                mp.setOnErrorListener((player, what, extra) -> {
                    Log.w(TAG, "MediaPlayer async error what=" + what + " extra=" + extra);
                    startSynthesizedAlarm(usage, "classic");
                    return true;
                });
                mp.prepare();
                mp.start();
                activePlayer = mp;
                startedPlayer = true;
                Log.i(TAG, "MediaPlayer started with R.raw.yadeto_alarm soundId=" + resolvedSound + " usage=" + usage);
            } catch (Exception e) {
                Log.w(TAG, "MediaPlayer failed, falling back to AudioTrack", e);
            } finally {
                if (afd != null) {
                    try {
                        afd.close();
                    } catch (Exception ignored) {}
                }
            }

            if (!startedPlayer) {
                startSynthesizedAlarm(usage, "classic");
            }
        }

        if (vibrate) {
            try {
                Vibrator v;
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                    VibratorManager vm = (VibratorManager) context.getSystemService(Context.VIBRATOR_MANAGER_SERVICE);
                    v = vm != null ? vm.getDefaultVibrator() : null;
                } else {
                    v = (Vibrator) context.getSystemService(Context.VIBRATOR_SERVICE);
                }
                if (v != null && v.hasVibrator()) {
                    long[] pattern = new long[] { 0, 500, 350, 500, 350 };
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                        v.vibrate(VibrationEffect.createWaveform(pattern, 0));
                    } else {
                        v.vibrate(pattern, 0);
                    }
                    activeVibrator = v;
                }
            } catch (Exception e) {
                Log.w(TAG, "Vibrator start failed", e);
            }
        }
    }

    /**
     * Ensures alarm playback is audible even if STREAM_ALARM is muted (volume 0).
     * Temporarily raises STREAM_ALARM and falls back to USAGE_MEDIA if DND blocks it.
     */
    private static int ensureAudibleAlarmVolume(Context context) {
        try {
            AudioManager am = (AudioManager) context.getSystemService(Context.AUDIO_SERVICE);
            if (am == null) return AudioAttributes.USAGE_ALARM;

            int alarmVol = am.getStreamVolume(AudioManager.STREAM_ALARM);
            int alarmMax = am.getStreamMaxVolume(AudioManager.STREAM_ALARM);
            int musicVol = am.getStreamVolume(AudioManager.STREAM_MUSIC);

            // If STREAM_ALARM is muted or at 0, try to set a safe audible volume
            if (alarmVol == 0) {
                int target = Math.max(1, Math.round(alarmMax * 0.7f));
                try {
                    am.setStreamVolume(AudioManager.STREAM_ALARM, target, 0);
                    if (am.getStreamVolume(AudioManager.STREAM_ALARM) > 0) {
                        savedAlarmVolume = alarmVol;
                        return AudioAttributes.USAGE_ALARM;
                    }
                } catch (SecurityException se) {
                    Log.w(TAG, "Cannot raise STREAM_ALARM due to DND/permissions; falling back to USAGE_MEDIA", se);
                }
                // Fallback to media stream if alarm stream couldn't be unmuted
                if (musicVol > 0) {
                    return AudioAttributes.USAGE_MEDIA;
                }
            } else {
                return AudioAttributes.USAGE_ALARM;
            }
        } catch (Exception ignored) {}
        return AudioAttributes.USAGE_ALARM;
    }

    private static void restoreAlarmVolume(Context context) {
        if (savedAlarmVolume < 0) return;
        try {
            AudioManager am = (AudioManager) context.getSystemService(Context.AUDIO_SERVICE);
            if (am != null) {
                am.setStreamVolume(AudioManager.STREAM_ALARM, savedAlarmVolume, 0);
            }
        } catch (Exception ignored) {
        } finally {
            savedAlarmVolume = -1;
        }
    }

    private static void requestAlarmAudioFocus(Context context) {
        try {
            AudioManager am = (AudioManager) context.getSystemService(Context.AUDIO_SERVICE);
            if (am == null) return;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                AudioAttributes attrs = new AudioAttributes.Builder()
                    .setUsage(AudioAttributes.USAGE_ALARM)
                    .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                    .build();
                AudioFocusRequest req = new AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN_TRANSIENT)
                    .setAudioAttributes(attrs)
                    .setAcceptsDelayedFocusGain(false)
                    .build();
                am.requestAudioFocus(req);
                activeFocusRequest = req;
            } else {
                @SuppressWarnings("deprecation")
                int ignored = am.requestAudioFocus(null, AudioManager.STREAM_ALARM, AudioManager.AUDIOFOCUS_GAIN_TRANSIENT);
            }
        } catch (Exception ignored) {}
    }

    private static void abandonAlarmAudioFocus(Context context) {
        try {
            AudioManager am = (AudioManager) context.getSystemService(Context.AUDIO_SERVICE);
            if (am == null) return;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O && activeFocusRequest != null) {
                am.abandonAudioFocusRequest(activeFocusRequest);
                activeFocusRequest = null;
            } else {
                @SuppressWarnings("deprecation")
                int ignored = am.abandonAudioFocus(null);
            }
        } catch (Exception ignored) {}
    }

    private static short[] buildTonePattern(String soundId, int sampleRate) {
        if ("chime".equals(soundId)) {
            // Gentle ascending chord arpeggio (C5 - E5 - G5 - C6), ~1.4s loop
            double[] freqs = { 523.25, 659.25, 783.99, 1046.50 };
            int noteSamples = (int) (sampleRate * 0.25);
            int tailSamples = (int) (sampleRate * 0.40);
            short[] buf = new short[freqs.length * noteSamples + tailSamples];
            for (int n = 0; n < freqs.length; n++) {
                int offset = n * noteSamples;
                for (int i = 0; i < noteSamples; i++) {
                    double env = Math.sin(Math.PI * i / noteSamples);
                    double val = Math.sin(2.0 * Math.PI * i * freqs[n] / sampleRate) * 0.8
                        + Math.sin(4.0 * Math.PI * i * freqs[n] / sampleRate) * 0.2;
                    buf[offset + i] = (short) (val * env * 19000);
                }
            }
            return buf;
        }
        if ("digital".equals(soundId)) {
            // Crisp triple digital watch beeps, ~1.0s loop
            int total = sampleRate;
            short[] buf = new short[total];
            int beepLen = (int) (sampleRate * 0.08);
            int step = (int) (sampleRate * 0.15);
            for (int b = 0; b < 3; b++) {
                int start = b * step;
                for (int i = 0; i < beepLen && (start + i) < total; i++) {
                    double sq = Math.sin(2.0 * Math.PI * i * 1760.0 / sampleRate) >= 0 ? 1.0 : -1.0;
                    buf[start + i] = (short) (sq * 16000);
                }
            }
            return buf;
        }
        if ("marimba".equals(soundId)) {
            // Warm wooden marimba arpeggio (A4 - C#5 - E5 - C#5), ~1.2s loop
            double[] freqs = { 440.0, 554.37, 659.25, 554.37 };
            int noteSamples = (int) (sampleRate * 0.22);
            int tailSamples = (int) (sampleRate * 0.32);
            short[] buf = new short[freqs.length * noteSamples + tailSamples];
            for (int n = 0; n < freqs.length; n++) {
                int offset = n * noteSamples;
                for (int i = 0; i < noteSamples; i++) {
                    double t = (double) i / sampleRate;
                    double env = Math.exp(-t * 14.0) * Math.min(1.0, i / 120.0);
                    double val = Math.sin(2.0 * Math.PI * i * freqs[n] / sampleRate);
                    buf[offset + i] = (short) (val * env * 22000);
                }
            }
            return buf;
        }
        // Classic two-tone alarm pulse
        int samplesPerHalfSec = sampleRate / 2;
        short[] buf = new short[samplesPerHalfSec];
        for (int i = 0; i < samplesPerHalfSec; i++) {
            double freq = (i < samplesPerHalfSec / 2) ? 880.0 : 660.0;
            buf[i] = (short) (Math.sin(2.0 * Math.PI * i * freq / sampleRate) * 20000);
        }
        return buf;
    }

    private static void startSynthesizedAlarm(int usage, String soundId) {
        playingTone = true;
        toneThread = new Thread(() -> {
            int sampleRate = 22050;
            short[] buffer = buildTonePattern(soundId, sampleRate);

            AudioTrack track = null;
            try {
                track = new AudioTrack(
                    new AudioAttributes.Builder()
                        .setUsage(usage)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                        .build(),
                    new AudioFormat.Builder()
                        .setEncoding(AudioFormat.ENCODING_PCM_16BIT)
                        .setSampleRate(sampleRate)
                        .setChannelMask(AudioFormat.CHANNEL_OUT_MONO)
                        .build(),
                    buffer.length * 2,
                    AudioTrack.MODE_STREAM,
                    AudioManager.AUDIO_SESSION_ID_GENERATE
                );
                track.play();
                while (playingTone) {
                    track.write(buffer, 0, buffer.length);
                    Thread.sleep(200);
                }
            } catch (Exception ignored) {
            } finally {
                if (track != null) {
                    try {
                        track.stop();
                        track.release();
                    } catch (Exception ignored) {}
                }
            }
        });
        toneThread.start();
    }

    public static synchronized void stop(Context context) {
        playingTone = false;
        if (toneThread != null) {
            toneThread.interrupt();
            toneThread = null;
        }
        if (activePlayer != null) {
            try {
                if (activePlayer.isPlaying()) activePlayer.stop();
                activePlayer.release();
            } catch (Exception ignored) {}
            activePlayer = null;
        }
        if (activeVibrator != null) {
            try {
                activeVibrator.cancel();
            } catch (Exception ignored) {}
            activeVibrator = null;
        }
        try {
            Vibrator v = (Vibrator) context.getSystemService(Context.VIBRATOR_SERVICE);
            if (v != null) v.cancel();
        } catch (Exception ignored) {}
        abandonAlarmAudioFocus(context);
        restoreAlarmVolume(context);
    }
}
