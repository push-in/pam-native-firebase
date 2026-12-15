# Firebase Messaging comes from the host app (push), not from this plugin:
# FirebaseModule.kt reaches it by name, so R8 must keep these names in the
# host app. The rule is a no-op in apps without Firebase Messaging.
-keep class com.google.firebase.messaging.FirebaseMessaging {
    public static com.google.firebase.messaging.FirebaseMessaging getInstance();
    public com.google.android.gms.tasks.Task getToken();
    public com.google.android.gms.tasks.Task deleteToken();
}
