package com.yadeto.app;

import android.content.Intent;
import android.os.Bundle;

import com.getcapacitor.BridgeActivity;
import com.yadeto.app.plugins.CafeBazaarBillingPlugin;
import com.yadeto.app.plugins.DownloadsPlugin;
import com.yadeto.app.plugins.OtpAutofillPlugin;
import com.yadeto.app.plugins.YadetoStatusPlugin;

public class MainActivity extends BridgeActivity {
    @Override
    public void onCreate(Bundle savedInstanceState) {
        // FIX (pay): registerPlugin() only appends to BridgeActivity.bridgeBuilder,
        // and that builder is consumed inside super.onCreate() ->
        // load() -> bridgeBuilder.create(). Registering AFTER super.onCreate()
        // therefore never reaches the live Bridge, and the web layer gets
        // "CafeBazaarBilling plugin is not implemented on android" -> the
        // checkout falls back to "کافه‌بازار روی این دستگاه نصب یا در دسترس نیست".
        // The same rule applies to DownloadsPlugin and SmsAutofillPlugin: they must
        // be registered before super.onCreate() or the web layer gets
        // "X plugin is not implemented on android" back — the PDF export falls back
        // to the share sheet, and OTP autofill silently never fills anything in.
        registerPlugin(CafeBazaarBillingPlugin.class);
        registerPlugin(DownloadsPlugin.class);
        registerPlugin(OtpAutofillPlugin.class);
        registerPlugin(YadetoStatusPlugin.class);
        super.onCreate(savedInstanceState);
        captureNotificationRoute(getIntent());
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        captureNotificationRoute(intent);
    }

    private void captureNotificationRoute(Intent intent) {
        if (intent == null) return;
        String targetPage = intent.getStringExtra("yadeto_target_page");
        String notifId = intent.getStringExtra("yadeto_notif_id");
        if (targetPage != null && !targetPage.isEmpty()) {
            YadetoStatusHelper.savePendingRoute(getApplicationContext(), targetPage, notifId);
            intent.removeExtra("yadeto_target_page");
            intent.removeExtra("yadeto_notif_id");
        }
    }
}
