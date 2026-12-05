package com.yadeto.app;

import android.app.Activity;
import android.app.NotificationManager;
import android.content.Context;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;
import android.util.Log;

/**
 * Lightweight trampoline activity launched directly by notification body or
 * notification action buttons (complies with Android 12+ PendingIntent rules).
 * Cancels the notification, marks it read on the server, and opens either the
 * custom URL or MainActivity routed to the target page.
 */
public class YadetoNotifOpenActivity extends Activity {

    private static final String TAG = "YadetoNotifOpen";

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        Intent src = getIntent();
        String notifId = src != null ? src.getStringExtra("yadeto_notif_id") : null;
        String targetPage = src != null ? src.getStringExtra("yadeto_target_page") : null;
        String actionUrl = src != null ? src.getStringExtra("yadeto_action_url") : null;

        if (notifId != null && !notifId.isEmpty()) {
            try {
                NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
                if (nm != null) {
                    nm.cancel(YadetoStatusHelper.getAdminNotificationOsId(notifId));
                }
            } catch (Exception ignored) {}
            YadetoStatusHelper.markNotificationReadAsync(getApplicationContext(), notifId);
        }

        boolean openedExternal = false;
        if (actionUrl != null && !actionUrl.trim().isEmpty()) {
            try {
                Intent viewIntent = new Intent(Intent.ACTION_VIEW, Uri.parse(actionUrl.trim()));
                viewIntent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                startActivity(viewIntent);
                openedExternal = true;
            } catch (Exception e) {
                Log.w(TAG, "Failed opening actionUrl: " + actionUrl, e);
            }
        }

        if (!openedExternal) {
            YadetoStatusHelper.savePendingRoute(getApplicationContext(), targetPage, notifId);
            Intent launch = new Intent(this, MainActivity.class);
            launch.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_SINGLE_TOP | Intent.FLAG_ACTIVITY_CLEAR_TOP);
            if (targetPage != null && !targetPage.isEmpty()) {
                launch.putExtra("yadeto_target_page", targetPage);
            }
            if (notifId != null && !notifId.isEmpty()) {
                launch.putExtra("yadeto_notif_id", notifId);
            }
            startActivity(launch);
        }

        finish();
    }
}
