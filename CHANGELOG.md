# Changelog

## Unreleased

- Android: the plugin requires `androidx.datastore:datastore-preferences` 1.2.1 (and so the whole
  DataStore group). `firebase-common` 22.2.0 brings 1.1.7, whose
  `libdatastore_shared_counter.so` ends its RELRO segment off a 16 KB boundary, so
  `pam mobile build` warned about RELRO on 16 KB page devices for every app with this plugin.
  The 1.2.1 library passes the check. Nothing changes in the plugin's API or behaviour.

## 0.2.2 - 2026-10-28

- iOS links `FirebaseAnalyticsCore` instead of `FirebaseAnalytics`: no IDFA
  support (`GoogleAppMeasurementIdentitySupport`) or ad conversion SDK in the
  app by default. Every exposed API is unchanged. IDFA stays an explicit
  opt-in: add the `FirebaseAnalyticsIdentitySupport` product in the app.

## 0.1.0 - 2026-08-01

- Initial public release of the documented PAM Native package contract.
- Add bounded input validation, sequential integer protocol enums, automated
  package tests, and PHP 8.4/8.5 continuous integration.

