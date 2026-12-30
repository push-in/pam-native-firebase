import FirebaseAnalytics
import FirebaseCore
import FirebaseCrashlytics
import FirebaseInstallations
import FirebaseRemoteConfig
import Foundation
import PamNative

public final class FirebaseModule: NativeModule, @unchecked Sendable {
    public init() {}

    public func invoke(method: String, payload: Data, completion: @escaping ModuleCompletion) {
        do {
            let values = try WireMap.decode(payload)
            switch method {
            case "configure": try configure(values, completion: completion)
            case "analyticsLog": try analyticsLog(values, completion: completion)
            case "analyticsCollection": try analyticsCollection(values, completion: completion)
            case "analyticsUserId": try analyticsUserId(values, completion: completion)
            case "analyticsUserProperty": try analyticsUserProperty(values, completion: completion)
            case "remoteFetch": try remoteFetch(values, completion: completion)
            case "remoteValues": try remoteValues(values, completion: completion)
            case "remoteDefaults": try remoteDefaults(values, completion: completion)
            case "messagingToken": messagingToken(completion: completion)
            case "messagingDeleteToken": messagingDeleteToken(completion: completion)
            case "installationId": try installationId(values, completion: completion)
            case "crashLog": try crashLog(values, completion: completion)
            case "crashRecord": try crashRecord(values, completion: completion)
            default: failure("Unknown method: \(method)", completion: completion)
            }
        } catch {
            failure(String(describing: error), completion: completion)
        }
    }

    private func configure(_ values: [String: WireValue], completion: ModuleCompletion) throws {
        let name = try FirebaseAppName(try values.text("name"))
        if let app = existingApp(name) {
            try success(describe(app, name), completion: completion)
            return
        }
        let options = FirebaseOptions(
            googleAppID: try values.text("applicationId"),
            gcmSenderID: values.optionalText("senderId") ?? ""
        )
        options.apiKey = try values.text("apiKey")
        options.projectID = values.optionalText("projectId")
        options.storageBucket = values.optionalText("storageBucket")
        options.databaseURL = values.optionalText("databaseUrl")
        switch name {
        case .defaultApp: FirebaseApp.configure(options: options)
        case let .named(name): FirebaseApp.configure(name: name, options: options)
        }
        guard let app = existingApp(name) else {
            throw FirebaseBridgeError.configurationFailed
        }
        try success(describe(app, name), completion: completion)
    }

    private func describe(_ app: FirebaseApp, _ name: FirebaseAppName) -> [String: WireValue] {
        [
            "name": .text(name.wireName),
            "applicationId": .text(app.options.googleAppID),
            "projectId": .text(app.options.projectID ?? ""),
        ]
    }

    private func analyticsLog(_ values: [String: WireValue], completion: ModuleCompletion) throws {
        var parameters: [String: Any] = [:]
        for (key, value) in values where key.hasPrefix("param_") {
            let parameter = String(key.dropFirst(6))
            switch value {
            case let .text(value): parameters[parameter] = value
            case let .integer(value): parameters[parameter] = value
            case let .decimal(value): parameters[parameter] = value
            case let .flag(value): parameters[parameter] = value ? 1 : 0
            }
        }
        Analytics.logEvent(try values.text("event"), parameters: parameters)
        try success(completion: completion)
    }

    private func analyticsCollection(_ values: [String: WireValue], completion: ModuleCompletion) throws {
        guard case let .flag(enabled)? = values["enabled"] else {
            throw FirebaseBridgeError.missingValue("enabled")
        }
        Analytics.setAnalyticsCollectionEnabled(enabled)
        try success(completion: completion)
    }

    private func analyticsUserId(_ values: [String: WireValue], completion: ModuleCompletion) throws {
        let value = try values.text("userId")
        Analytics.setUserID(value.isEmpty ? nil : value)
        try success(completion: completion)
    }

    private func analyticsUserProperty(_ values: [String: WireValue], completion: ModuleCompletion) throws {
        let value = try values.text("value")
        Analytics.setUserProperty(value.isEmpty ? nil : value, forName: try values.text("name"))
        try success(completion: completion)
    }

    private func remoteFetch(_ values: [String: WireValue], completion: @escaping ModuleCompletion) throws {
        let remote = try remoteConfig(values)
        let settings = RemoteConfigSettings()
        settings.minimumFetchInterval = TimeInterval(try values.integer("minimumInterval"))
        remote.configSettings = settings
        remote.fetchAndActivate { status, error in
            if let error {
                let state: Int64 = (error as NSError).code == 8002 ? 3 : 4
                try? self.success([
                    "state": .integer(state),
                    "changed": .flag(false),
                    "message": .text(error.localizedDescription),
                ], completion: completion)
                return
            }
            let changed = status == .successFetchedFromRemote
            try? self.success([
                "state": .integer(changed ? 1 : 2),
                "changed": .flag(changed),
            ], completion: completion)
        }
    }

    private func remoteValues(_ values: [String: WireValue], completion: ModuleCompletion) throws {
        let remote = try remoteConfig(values)
        let keys = Set(remote.allKeys(from: .remote) + remote.allKeys(from: .default))
        let dictionary = Dictionary(uniqueKeysWithValues: keys.sorted().map {
            ($0, remote.configValue(forKey: $0).stringValue)
        })
        let data = try JSONSerialization.data(withJSONObject: dictionary, options: [.sortedKeys])
        try success(["json": .text(String(decoding: data, as: UTF8.self))], completion: completion)
    }

    private func remoteDefaults(_ values: [String: WireValue], completion: ModuleCompletion) throws {
        let data = Data(try values.text("json").utf8)
        guard let dictionary = try JSONSerialization.jsonObject(with: data) as? [String: NSObject] else {
            throw FirebaseBridgeError.invalidDefaults
        }
        try remoteConfig(values).setDefaults(dictionary)
        try success(completion: completion)
    }

    private func messagingToken(completion: @escaping ModuleCompletion) {
        guard let messaging = HostMessaging.shared() else {
            failure(HostMessaging.missing, completion: completion)
            return
        }
        HostMessaging.token(messaging) { token, error in
            if let error {
                self.failure(error.localizedDescription, completion: completion)
            } else {
                try? self.success(["token": .text((token as String?) ?? "")], completion: completion)
            }
        }
    }

    private func messagingDeleteToken(completion: @escaping ModuleCompletion) {
        guard let messaging = HostMessaging.shared() else {
            failure(HostMessaging.missing, completion: completion)
            return
        }
        HostMessaging.deleteToken(messaging) { error in
            if let error {
                self.failure(error.localizedDescription, completion: completion)
            } else {
                try? self.success(completion: completion)
            }
        }
    }

    private func installationId(_ values: [String: WireValue], completion: @escaping ModuleCompletion) throws {
        Installations.installations(app: try app(values)).installationID { identifier, error in
            if let error {
                self.failure(error.localizedDescription, completion: completion)
            } else {
                try? self.success(["identifier": .text(identifier ?? "")], completion: completion)
            }
        }
    }

    private func crashLog(_ values: [String: WireValue], completion: ModuleCompletion) throws {
        Crashlytics.crashlytics().log(try values.text("message"))
        try success(completion: completion)
    }

    private func crashRecord(_ values: [String: WireValue], completion: ModuleCompletion) throws {
        let error = NSError(
            domain: try values.text("name"),
            code: 1,
            userInfo: [NSLocalizedDescriptionKey: try values.text("message")]
        )
        Crashlytics.crashlytics().record(error: error)
        try success(completion: completion)
    }

    private func app(_ values: [String: WireValue]) throws -> FirebaseApp {
        let name = try FirebaseAppName(values.optionalText("app") ?? FirebaseAppName.defaultName)
        guard let app = existingApp(name) else { throw FirebaseBridgeError.appNotConfigured }
        return app
    }

    /// The configured app, without configuring one. PAM Native configures the default app from
    /// the app's `GoogleService-Info.plist` before PHP starts; `configure` with `[DEFAULT]` does
    /// it in an app without one.
    private func existingApp(_ name: FirebaseAppName) -> FirebaseApp? {
        switch name {
        case .defaultApp: return FirebaseApp.app()
        case let .named(name): return FirebaseApp.app(name: name)
        }
    }

    private func remoteConfig(_ values: [String: WireValue]) throws -> RemoteConfig {
        RemoteConfig.remoteConfig(app: try app(values))
    }

    private func success(
        _ values: [String: WireValue] = [:],
        completion: ModuleCompletion
    ) throws {
        completion(.success, try WireMap.encode(values))
    }

    private func failure(_ message: String, completion: ModuleCompletion) {
        completion(.failure, Data(message.utf8))
    }
}

/// Firebase Messaging comes from the host, not from this plugin: PAM Native links it for push
/// (pushinbr/pam-native-notifications), and linking it here put Messaging into every app that only
/// wanted Analytics or Remote Config. A plugin target cannot declare an optional Swift package
/// product, so the two calls reach `FIRMessaging` through the Objective-C runtime, as the Android
/// module does through reflection. The selectors are the Objective-C names of
/// `Messaging.messaging()`, `token(completion:)` and `deleteToken(completion:)`.
private enum HostMessaging {
    static let missing = "Firebase Messaging is not in this app: install pushinbr/pam-native-notifications for push tokens"

    private typealias TokenCall = @convention(c) (
        NSObject, Selector, @escaping @convention(block) (NSString?, NSError?) -> Void
    ) -> Void
    private typealias DeleteCall = @convention(c) (
        NSObject, Selector, @escaping @convention(block) (NSError?) -> Void
    ) -> Void

    private static let tokenSelector = NSSelectorFromString("tokenWithCompletion:")
    private static let deleteSelector = NSSelectorFromString("deleteTokenWithCompletion:")

    /// `[FIRMessaging messaging]`, or nil when the app does not link Firebase Messaging.
    static func shared() -> NSObject? {
        let selector = NSSelectorFromString("messaging")
        guard let type = NSClassFromString("FIRMessaging") as? NSObject.Type,
              type.responds(to: selector),
              let messaging = type.perform(selector)?.takeUnretainedValue() as? NSObject,
              messaging.responds(to: tokenSelector),
              messaging.responds(to: deleteSelector) else {
            return nil
        }
        return messaging
    }

    static func token(_ messaging: NSObject, completion: @escaping (NSString?, NSError?) -> Void) {
        let call = unsafeBitCast(messaging.method(for: tokenSelector), to: TokenCall.self)
        call(messaging, tokenSelector) { token, error in completion(token, error) }
    }

    static func deleteToken(_ messaging: NSObject, completion: @escaping (NSError?) -> Void) {
        let call = unsafeBitCast(messaging.method(for: deleteSelector), to: DeleteCall.self)
        call(messaging, deleteSelector) { error in completion(error) }
    }
}

private extension Dictionary where Key == String, Value == WireValue {
    func text(_ key: String) throws -> String {
        guard case let .text(value)? = self[key] else { throw FirebaseBridgeError.missingValue(key) }
        return value
    }

    func optionalText(_ key: String) -> String? {
        guard case let .text(value)? = self[key], !value.isEmpty else { return nil }
        return value
    }

    func integer(_ key: String) throws -> Int64 {
        guard case let .integer(value)? = self[key] else { throw FirebaseBridgeError.missingValue(key) }
        return value
    }
}

private enum FirebaseBridgeError: Error {
    case appNotConfigured
    case configurationFailed
    case invalidDefaults
    case missingValue(String)
}
