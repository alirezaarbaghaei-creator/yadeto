# Yadeto R8 / ProGuard optimization rules
# Keeps Capacitor plugins, CafeBazaar AIDL billing, widgets, alarms, and WebView JS bridges intact
# while shrinking unused AndroidX / Play Services classes to cut APK size & install time.

# Keep all Yadeto app classes (Activities, Receivers, Services, Widgets, Plugins)
-keep class com.yadeto.app.** { *; }

# Keep CafeBazaar In-App Billing AIDL interface & Binder Stub/Proxy
-keep class com.android.vending.billing.** { *; }

# Keep Capacitor core & all @CapacitorPlugin / @PluginMethod annotated plugins
-keep class com.getcapacitor.** { *; }
-keep @com.getcapacitor.annotation.CapacitorPlugin class * { *; }
-keepclassmembers class * {
    @com.getcapacitor.PluginMethod <methods>;
    @com.getcapacitor.annotation.ActivityCallback <methods>;
    @com.getcapacitor.annotation.PermissionCallback <methods>;
    @android.webkit.JavascriptInterface <methods>;
}

# Keep Capacitor official plugins (App, Browser, Filesystem, Network, LocalNotifications, Push, Share)
-keep class com.capacitorjs.plugins.** { *; }
-keep class org.apache.cordova.** { *; }

# Keep Google Play Services Auth API Phone (OTP autofill)
-keep class com.google.android.gms.auth.api.phone.** { *; }
-dontwarn com.google.android.gms.**
-dontwarn org.apache.cordova.**
-dontwarn com.getcapacitor.**
