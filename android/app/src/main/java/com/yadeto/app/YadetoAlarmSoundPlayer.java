package com.yadeto.app;

import android.content.Context;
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
    private static volatile boolean playingTone = false;
    private static Thread toneThread;

    private YadetoAlarmSoundPlayer() {}

    public static synchronized void start(Context context, boolean vibrate) {
        stop(context);

        requestAlarmAudioFocus(context);

        boolean startedPlayer = false;
        try {
            Uri uri = Uri.parse("android.resource://" + context.getPackageName() + "/" + R.raw.yadeto_alarm);
            MediaPlayer mp = new MediaPlayer();
            mp.setAudioAttributes(new AudioAttributes.Builder()
                .setUsage(AudioAttributes.USAGE_ALARM)
                .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                .build());
            mp.setDataSource(context.getApplicationContext(), uri);
            mp.setLooping(true);
            mp.prepare();
            mp.start();
            activePlayer = mp;
            startedPlayer = true;
            Log.i(TAG, "MediaPlayer started with R.raw.yadeto_alarm");
        } catch (Exception e) {
            Log.w(TAG, "MediaPlayer failed, falling back to AudioTrack", e);
        }

        if (!startedPlayer) {
            startSynthesizedAlarm();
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

    private static void startSynthesizedAlarm() {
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
                        .setUsage(AudioAttributes.USAGE_ALARM)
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
    }
}
