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
        stop(context);

        requestAlarmAudioFocus(context);
        int usage = ensureAudibleAlarmVolume(context);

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
                startSynthesizedAlarm(usage);
                return true;
            });
            mp.prepare();
            mp.start();
            activePlayer = mp;
            startedPlayer = true;
            Log.i(TAG, "MediaPlayer started with R.raw.yadeto_alarm usage=" + usage);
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
            startSynthesizedAlarm(usage);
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

    private static void startSynthesizedAlarm(int usage) {
        playingTone = true;
        toneThread = new Thread(() -> {
            int sampleRate = 22050;
            int samplesPerHalfSec = sampleRate / 2;
            short[] buffer = new short[samplesPerHalfSec];
            for (int i = 0; i < samplesPerHalfSec; i++) {
                double freq = (i < samplesPerHalfSec / 2) ? 880.0 : 660.0;
                double angle = 2.0 * Math.PI * i * freq / sampleRate;
                buffer[i] = (short) (Math.sin(angle) * 20000);
            }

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
                    Thread.sleep(250);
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
