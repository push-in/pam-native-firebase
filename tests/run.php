<?php

declare(strict_types=1);

$vendor = dirname(__DIR__).'/vendor/autoload.php';
if (is_file($vendor)) {
    require $vendor;
}

$ecosystemRoot = dirname(__DIR__, 2);
$roots = [
    'Pam\\Native\\Firebase\\' => dirname(__DIR__).'/src/',
    'Pam\\Native\\Testing\\' => $ecosystemRoot.'/pam-native-testing/src/',
    'Pam\\Native\\' => $ecosystemRoot.'/pam-native/packages/native/src/',
];
spl_autoload_register(static function (string $class) use ($roots): void {
    foreach ($roots as $prefix => $root) {
        if (str_starts_with($class, $prefix)) {
            $path = $root.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) { require $path; }
            return;
        }
    }
});

use Pam\Native\Firebase\Firebase;
use Pam\Native\Firebase\FirebaseAppOptions;
use Pam\Native\Firebase\FirebaseOperationState;
use Pam\Native\Firebase\RemoteFetchState;
use Pam\Native\Internal\Wire;
use Pam\Native\Testing\NativeTestHarness;

$tests = [];
$test = static function (string $name, Closure $callback) use (&$tests): void { $tests[$name] = $callback; };
$expect = static function (bool $condition, string $message = 'Expectation failed'): void {
    if (!$condition) { throw new RuntimeException($message); }
};

$test('configures named apps with bounded typed options', static function () use ($expect): void {
    $fake = NativeTestHarness::install();
    $fake->succeed('firebase', 'configure', ['name' => 'secondary']);
    $state = null;
    (new Firebase())->configure(new FirebaseAppOptions(
        '1:123:android:abc',
        'api-key',
        projectId: 'pam-production',
        messagingSenderId: '123',
    ), static function (FirebaseOperationState $value) use (&$state): void { $state = $value; }, 'secondary');
    $expect($state === FirebaseOperationState::Succeeded);
    $payload = Wire::decodeMap($fake->lastCall()?->payload ?? '');
    $expect($payload['name'] === 'secondary' && $payload['projectId'] === 'pam-production');
    $fake->assertSatisfied();
    NativeTestHarness::uninstall();
});

$test('encodes Analytics events without JSON', static function () use ($expect): void {
    $fake = NativeTestHarness::install();
    $fake->succeed('firebase', 'analyticsLog');
    (new Firebase())->logEvent('checkout_completed', [
        'order_id' => 'order-1',
        'amount' => 42.5,
        'first_purchase' => true,
    ], static fn () => null);
    $payload = Wire::decodeMap($fake->lastCall()?->payload ?? '');
    $expect($payload == [
        'event' => 'checkout_completed',
        'param_order_id' => 'order-1',
        'param_amount' => 42.5,
        'param_first_purchase' => true,
    ]);
    $fake->assertSatisfied();
    NativeTestHarness::uninstall();
});

$test('normalizes Remote Config fetch states', static function () use ($expect): void {
    $fake = NativeTestHarness::install();
    $fake->succeed('firebase', 'remoteFetch', ['state' => 3, 'changed' => false, 'message' => 'throttled']);
    $fetch = null;
    (new Firebase())->fetchRemoteConfig(static function ($value) use (&$fetch): void { $fetch = $value; }, 60);
    $expect($fetch?->state === RemoteFetchState::Throttled);
    $expect($fetch?->changed === false && $fetch?->message === 'throttled');
    $fake->assertSatisfied();
    NativeTestHarness::uninstall();
});

$test('exposes Remote Config documents without depending on their consumer', static function () use ($expect): void {
    $document = '{"version":1,"flags":[]}';
    $fake = NativeTestHarness::install();
    $fake->succeed('firebase', 'remoteValues', ['json' => json_encode(['pam_flags' => $document], JSON_THROW_ON_ERROR)]);
    $loaded = null;
    (new Firebase())->remoteValue(
        'pam_flags',
        static function (?string $value) use (&$loaded): void { $loaded = $value; },
    );
    $expect($loaded === $document);
    $fake->assertSatisfied();
    NativeTestHarness::uninstall();
});

$test('links the analytics core without IDFA support on iOS', static function () use ($expect): void {
    $plugin = json_decode((string) file_get_contents(dirname(__DIR__).'/pam-native.plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    $products = $plugin['ios']['swiftPackages'][0]['products'];
    $expect(in_array('FirebaseAnalyticsCore', $products, true));
    $expect(!in_array('FirebaseAnalytics', $products, true));
    $expect(!in_array('FirebaseAnalyticsIdentitySupport', $products, true));
});

// push-in/pam-team#739: the FirebaseMessaging product put Messaging into every iOS app with this
// plugin; PAM Native links it for push, so the module looks it up in the Objective-C runtime.
$test('leaves Firebase Messaging to the host on iOS', static function () use ($expect): void {
    $root = dirname(__DIR__);
    $plugin = json_decode((string) file_get_contents($root.'/pam-native.plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($plugin['ios']['swiftPackages'] as $package) {
        $expect(!in_array('FirebaseMessaging', $package['products'], true), 'the plugin does not link FirebaseMessaging');
    }
    $swift = (string) file_get_contents($root.'/ios/Sources/FirebaseModule.swift');
    $expect(preg_match('/^\s*import\s+FirebaseMessaging\b/m', $swift) === 0, 'the module does not compile against Firebase Messaging');
    $code = (string) preg_replace('#^\s*//.*$#m', '', $swift);
    $expect(preg_match('/\bMessaging\.messaging\(\)/', $code) === 0, 'the module does not call the Messaging Swift API');
    foreach (['NSClassFromString("FIRMessaging")', 'NSSelectorFromString("messaging")', 'NSSelectorFromString("tokenWithCompletion:")', 'NSSelectorFromString("deleteTokenWithCompletion:")'] as $lookup) {
        $expect(str_contains($swift, $lookup), "the module looks up {$lookup}");
    }
    $expect(str_contains($swift, 'static let missing = "Firebase Messaging is not in this app: install pushinbr/pam-native-notifications for push tokens"'), 'iOS names the notifications plugin, as Android does');
    $kotlin = (string) file_get_contents($root.'/android/src/main/kotlin/dev/pam/firebase/FirebaseModule.kt');
    $expect(str_contains($kotlin, '"Firebase Messaging is not in this app: install pushinbr/pam-native-notifications for push tokens"'), 'both platforms fail with the same message');
});

$test('turns Analytics collection on and off from PHP', static function () use ($expect): void {
    foreach ([true, false] as $enabled) {
        $fake = NativeTestHarness::install();
        $fake->succeed('firebase', 'analyticsCollection');
        $state = null;
        (new Firebase())->setAnalyticsCollectionEnabled($enabled, static function (FirebaseOperationState $value) use (&$state): void { $state = $value; });
        $expect(Wire::decodeMap($fake->lastCall()?->payload ?? '') === ['enabled' => $enabled], 'the flag goes to the analyticsCollection method');
        $expect($state === FirebaseOperationState::Succeeded);
        $fake->assertSatisfied();
        NativeTestHarness::uninstall();
    }
});

// push-in/pam-team#739: firebase-analytics brings play-services-measurement-api, whose manifest
// declares the advertising ID and AdServices permissions, and Analytics collects from the first launch.
$test('ships no advertising ID permission and starts with Analytics collection off', static function () use ($expect): void {
    $root = dirname(__DIR__);
    $plugin = json_decode((string) file_get_contents($root.'/pam-native.plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    $manifest = new DOMDocument();
    $expect($manifest->load($root.'/'.$plugin['android']['manifest'], LIBXML_NONET) === true);
    $xpath = new DOMXPath($manifest);
    $xpath->registerNamespace('a', 'http://schemas.android.com/apk/res/android');
    $xpath->registerNamespace('t', 'http://schemas.android.com/tools');
    foreach (['com.google.android.gms.permission.AD_ID', 'android.permission.ACCESS_ADSERVICES_AD_ID', 'android.permission.ACCESS_ADSERVICES_ATTRIBUTION'] as $permission) {
        $expect($xpath->query("/manifest/uses-permission[@a:name='{$permission}'][@t:node='remove']")->length === 1, "{$permission} is removed");
    }
    $meta = [];
    foreach ($xpath->query('/manifest/application/meta-data') ?: [] as $node) {
        $meta[$node->getAttributeNS('http://schemas.android.com/apk/res/android', 'name')] = $node->getAttributeNS('http://schemas.android.com/apk/res/android', 'value');
    }
    $off = ['firebase_analytics_collection_enabled', 'google_analytics_adid_collection_enabled', 'google_analytics_ssaid_collection_enabled', 'google_analytics_automatic_screen_reporting_enabled', 'google_analytics_default_allow_ad_storage', 'google_analytics_default_allow_ad_user_data', 'google_analytics_default_allow_ad_personalization_signals'];
    foreach ($off as $key) {
        $expect(($meta[$key] ?? null) === 'false', "Android {$key} is false");
    }
    $info = new DOMDocument();
    $expect(($plugin['ios']['infoPlist'] ?? null) === 'ios/Info.plist' && $info->load($root.'/ios/Info.plist', LIBXML_NONET) === true, 'the plugin merges an Info.plist');
    $plist = [];
    $key = null;
    foreach ($info->getElementsByTagName('dict')->item(0)?->childNodes ?? [] as $node) {
        if ($node instanceof DOMElement) {
            $node->tagName === 'key' ? $key = $node->textContent : $plist[$key] = $node->tagName;
        }
    }
    foreach (['FIREBASE_ANALYTICS_COLLECTION_ENABLED', 'GOOGLE_ANALYTICS_IDFV_COLLECTION_ENABLED', 'GOOGLE_ANALYTICS_REGISTRATION_WITH_AD_NETWORK_ENABLED', 'FirebaseAutomaticScreenReportingEnabled', 'GOOGLE_ANALYTICS_DEFAULT_ALLOW_AD_STORAGE', 'GOOGLE_ANALYTICS_DEFAULT_ALLOW_AD_USER_DATA', 'GOOGLE_ANALYTICS_DEFAULT_ALLOW_AD_PERSONALIZATION_SIGNALS'] as $key) {
        $expect(($plist[$key] ?? null) === 'false', "iOS {$key} is false");
    }
});

// push-in/pam-team#739: firebase-messaging merges POST_NOTIFICATIONS, the C2DM receiver and the FCM
// service; the host links it for push, so the plugin only reaches it when it is there.
$test('leaves Firebase Messaging to the host on Android', static function () use ($expect): void {
    $root = dirname(__DIR__);
    $plugin = json_decode((string) file_get_contents($root.'/pam-native.plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    $expect(preg_grep('/^com\.google\.firebase:firebase-messaging:/', $plugin['android']['dependencies']) === [], 'the plugin does not depend on firebase-messaging');
    $kotlin = (string) file_get_contents($root.'/android/src/main/kotlin/dev/pam/firebase/FirebaseModule.kt');
    $expect(!str_contains($kotlin, 'import com.google.firebase.messaging'), 'the module does not compile against Firebase Messaging');
    $expect(str_contains($kotlin, 'const val MESSAGING = "com.google.firebase.messaging.FirebaseMessaging"'), 'the module looks Firebase Messaging up by name');
    $rules = (string) file_get_contents($root.'/'.$plugin['android']['consumerRules']);
    foreach (['getInstance()', 'getToken()', 'deleteToken()'] as $member) {
        $expect(str_contains($rules, '-keep class com.google.firebase.messaging.FirebaseMessaging') && str_contains($rules, $member), "R8 keeps FirebaseMessaging.{$member}");
        $expect(str_contains($kotlin, 'getMethod("'.substr($member, 0, -2).'")') || $member !== 'getInstance()', "the module calls {$member} by name");
    }
});

// FirebaseCore on iOS names the default app "__FIRAPP_DEFAULT" and raises
// an Objective-C exception, which closes the app, for "[DEFAULT]" or any name with characters
// other than letters, digits, - and _.
$test('rejects Firebase app names that iOS cannot configure', static function () use ($expect): void {
    $fake = NativeTestHarness::install();
    $firebase = new Firebase();
    $options = new FirebaseAppOptions('1:123:ios:abc', 'api-key');
    $calls = [
        'configure' => static fn (string $name): int => $firebase->configure($options, static fn () => null, $name),
        'fetchRemoteConfig' => static fn (string $name): int => $firebase->fetchRemoteConfig(static fn () => null, 60, $name),
        'remoteValues' => static fn (string $name): int => $firebase->remoteValues(static fn () => null, $name),
        'remoteValue' => static fn (string $name): int => $firebase->remoteValue('welcome', static fn () => null, $name),
        'setRemoteDefaults' => static fn (string $name): int => $firebase->setRemoteDefaults(['a' => 'b'], static fn () => null, $name),
        'installationId' => static fn (string $name): int => $firebase->installationId(static fn () => null, $name),
    ];
    foreach ($calls as $method => $call) {
        foreach (['', 'secondary app', 'my.app', 'café', 'DEFAULT]', "a\n", '[default]'] as $name) {
            try {
                $call($name);
                throw new RuntimeException("{$method} accepted the app name ".json_encode($name));
            } catch (InvalidArgumentException) {
            }
        }
    }
    $expect($fake->calls() === [], 'no invalid name reaches the native module');
    NativeTestHarness::uninstall();
});

$test('sends the default and valid named apps to the native module', static function () use ($expect): void {
    $fake = NativeTestHarness::install();
    $firebase = new Firebase();
    $fake->succeed('firebase', 'configure', ['name' => Firebase::DEFAULT_APP]);
    $firebase->configure(new FirebaseAppOptions('1:123:ios:abc', 'api-key'), static fn () => null);
    $expect(Wire::decodeMap($fake->lastCall()?->payload ?? '')['name'] === '[DEFAULT]', 'configure() names the default app [DEFAULT]');
    $fake->succeed('firebase', 'configure', ['name' => 'Staging_2-eu']);
    $firebase->configure(new FirebaseAppOptions('1:123:ios:abc', 'api-key'), static fn () => null, 'Staging_2-eu');
    $expect(Wire::decodeMap($fake->lastCall()?->payload ?? '')['name'] === 'Staging_2-eu');
    $fake->succeed('firebase', 'installationId', ['identifier' => 'fid']);
    $firebase->installationId(static fn () => null);
    $expect(Wire::decodeMap($fake->lastCall()?->payload ?? '')['app'] === '[DEFAULT]', 'lookups default to [DEFAULT]');
    $fake->assertSatisfied();
    NativeTestHarness::uninstall();
});

// The Swift side of the app names, run where a Swift toolchain is installed (the CI's Ubuntu image ships one).
$test('resolves app names in Swift before FirebaseCore sees them', static function () use ($expect): void {
    $swiftc = trim((string) shell_exec('command -v swiftc 2>/dev/null'));
    if ($swiftc === '') {
        fwrite(STDOUT, "SKIP Swift app name cases: no swiftc on PATH\n");
        return;
    }
    $root = dirname(__DIR__);
    $module = (string) file_get_contents($root.'/ios/Sources/FirebaseModule.swift');
    $expect(substr_count($module, 'try FirebaseAppName(') === 2, 'configure and every lookup resolve the name first');
    $expect(preg_match('/FirebaseApp\.(app|configure)\(name: (?!name[,)])/', $module) !== 1, 'FirebaseCore only gets a resolved name');
    $work = sys_get_temp_dir().'/pam-firebase-app-name-'.getmypid();
    @mkdir($work, 0700, true);
    file_put_contents($work.'/main.swift', <<<'SWIFT'
        let cases: [(String, FirebaseAppName?)] = [
            ("[DEFAULT]", .defaultApp),
            ("secondary", .named("secondary")),
            ("Staging_2-eu", .named("Staging_2-eu")),
            ("__FIRAPP_DEFAULT", .named("__FIRAPP_DEFAULT")),
            ("", nil),
            ("[default]", nil),
            ("my.app", nil),
            ("secondary app", nil),
            ("café", nil),
            ("a\u{0}b", nil),
        ]
        for (input, expected) in cases {
            let resolved = try? FirebaseAppName(input)
            let wire = resolved?.wireName ?? "error"
            let ok = resolved == expected && (resolved == nil || wire == (input == "[DEFAULT]" ? "[DEFAULT]" : input))
            print("\(input.debugDescription) -> \(resolved.map { "\($0)" } ?? "error") \(ok ? "ok" : "WRONG")")
        }
        do {
            _ = try FirebaseAppName("my.app")
        } catch {
            print("\(error) \("\(error)".contains("\"my.app\"") ? "ok" : "WRONG")")
        }
        SWIFT);
    $output = [];
    exec(escapeshellarg($swiftc).' -module-name PamFirebaseAppNameTest -o '.escapeshellarg($work.'/check').' '
        .escapeshellarg($root.'/ios/Sources/FirebaseAppName.swift').' '.escapeshellarg($work.'/main.swift').' 2>&1', $output, $status);
    $expect($status === 0, 'FirebaseAppName.swift compiles: '.implode(' ', $output));
    $lines = [];
    exec(escapeshellarg($work.'/check').' 2>&1', $lines, $status);
    array_map('unlink', glob($work.'/*') ?: []);
    @rmdir($work);
    $expect($status === 0 && count($lines) === 11, 'the Swift cases run: '.implode(' | ', $lines));
    foreach ($lines as $line) {
        $expect(str_ends_with($line, ' ok'), 'Swift: '.$line);
    }
    fwrite(STDOUT, implode("\n", array_map(static fn (string $line): string => '  '.$line, $lines))."\n");
});

$failures = 0;
foreach ($tests as $name => $callback) {
    try {
        $callback();
        fwrite(STDOUT, "PASS {$name}\n");
    } catch (Throwable $throwable) {
        ++$failures;
        NativeTestHarness::uninstall();
        fwrite(STDERR, "FAIL {$name}: {$throwable->getMessage()}\n");
    }
}
fwrite(STDOUT, sprintf("%d tests, %d failures\n", count($tests), $failures));
exit($failures === 0 ? 0 : 1);
