# Changelog

## Unreleased

### Changed

- iOS: the plugin no longer links the `FirebaseMessaging` Swift product (push-in/pam-team#739).
  It put Firebase Messaging into every iOS app with this plugin, including apps that only used
  Analytics, Remote Config or Crashlytics. `messagingToken()` and `deleteMessagingToken()` now
  reach the Firebase Messaging that PAM Native links for push through the Objective-C runtime, as
  Android does since 0.3.0. Without it, they fail with the same message as on Android, which
  names `pushinbr/pam-native-notifications`.

### Upgrading

- Firebase app names other than `[DEFAULT]` must use ASCII letters, digits, `-` and `_`. Any other
  name now throws `InvalidArgumentException` in PHP instead of closing the iOS app. On Android such
  a name worked, so an app that used one renames it.
- An app that uses `messagingToken()` on iOS installs `pushinbr/pam-native-notifications`
  (0.4.0 or later, with PAM Native 1.60.0 or later). With an earlier PAM Native, Firebase Messaging is
  linked whenever the app ships `GoogleService-Info.plist`, and nothing changes.

### Fixed

- iOS: the default app is `[DEFAULT]` on iOS too. FirebaseCore on iOS names its default app
  differently, so `fetchRemoteConfig()`, `remoteValues()`, `remoteValue()`,
  `setRemoteDefaults()` and `installationId()` without an `$app` failed with `appNotConfigured`
  even with `GoogleService-Info.plist` in the app, and `configure()` with the default name raised an
  Objective-C exception that closed the app. They now use the default app, as on Android, and
  `configure()` responds with the existing default app or configures it.
- The plugin declares PAM Native 1.0.0 as its minimum (`pushinbr/pam-native` `^1.0`, manifest
  `pamNative.minimum` `1.0.0`). The manifest requires the `runtime.modules.v1` and
  `wire.binary.v1` capabilities, and the `capabilities` field only exists in the plugin schema
  from PAM Native 1.0.0: with a 0.x core, Composer installed the plugin and the manifest was then
  rejected as invalid.

## 0.3.0 - 2026-12-15

### Changed

- Analytics collection starts off (push-in/pam-team#739). The plugin's Android manifest and iOS
  Info.plist turn off collection, automatic screen reporting, SSAID/IDFV collection and the ad
  storage, ad user data and ad personalization defaults, as `pam-native-analytics` does.
- Android: the plugin removes `com.google.android.gms.permission.AD_ID`,
  `ACCESS_ADSERVICES_AD_ID` and `ACCESS_ADSERVICES_ATTRIBUTION`. `play-services-measurement-api`
  merged them into every app with this plugin, which then had to declare advertising ID use in the
  Play Console and failed the Families policy.
- Android: the plugin no longer depends on `firebase-messaging`, which merged `POST_NOTIFICATIONS`,
  the C2DM receiver and the FCM service into apps that only used Analytics, Remote Config or
  Crashlytics. `messagingToken()` and `deleteMessagingToken()` reach the Firebase Messaging that
  PAM Native links for push (`android/consumer-rules.pro` keeps the names for R8). Without it, they
  fail with a message that names `pushinbr/pam-native-notifications`.

### Added

- `Firebase::setAnalyticsCollectionEnabled(bool $enabled, Closure $complete)`.

### Upgrading

1. Call `setAnalyticsCollectionEnabled(true, ...)` when the user consents to analytics. Until then,
   events are dropped.
2. An app that uses `messagingToken()` on Android without push installs
   `pushinbr/pam-native-notifications`.

## 0.2.3 - 2026-12-14

- Android: the plugin requires `androidx.datastore:datastore-preferences` 1.2.1 (and so the whole
  DataStore group). `firebase-common` 22.2.0 brings 1.1.7, whose
  `libdatastore_shared_counter.so` ends its RELRO segment off a 16 KB boundary, so
  `pam mobile build` warned about RELRO on 16 KB page devices for every app with this plugin.
  The 1.2.1 library passes the check. Nothing changes in the plugin's API or behaviour.

- iOS: this is the first release whose Packagist dist carries the FirebaseAnalyticsCore change
  (no IDFA by default) listed under 0.2.2. Packagist indexed 0.2.2 with the 0.2.1 commit
  (`1b1ccb63`), so apps that installed 0.2.2 still linked FirebaseAnalytics. Update to 0.2.3.

## 0.2.2 - 2026-10-28

- iOS links `FirebaseAnalyticsCore` instead of `FirebaseAnalytics`: no IDFA
  support (`GoogleAppMeasurementIdentitySupport`) or ad conversion SDK in the
  app by default. Every exposed API is unchanged. IDFA stays an explicit
  opt-in: add the `FirebaseAnalyticsIdentitySupport` product in the app.

## 0.1.0 - 2026-08-01

- Initial public release of the documented PAM Native package contract.
- Add bounded input validation, sequential integer protocol enums, automated
  package tests, and PHP 8.4/8.5 continuous integration.

