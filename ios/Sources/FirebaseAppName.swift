import Foundation

/// The Firebase app a call from PHP names, resolved before it reaches FirebaseCore.
///
/// PHP and Android call the default app `[DEFAULT]` (`FirebaseApp.DEFAULT_APP_NAME` on Android).
/// FirebaseCore on iOS gives the default app an internal name, and
/// `FirebaseApp.configure(name:options:)` raises an Objective-C exception, which Swift cannot
/// catch, for a name that is empty or has characters other than letters, digits, `-` and `_`:
/// `[DEFAULT]` closed the app. The module resolves the name here first, so `[DEFAULT]` reaches the
/// default app and any other invalid name fails the call instead of the app.
///
/// Foundation only, so `tests/app-name.php` runs it with the Swift toolchain of the CI's Linux image.
enum FirebaseAppName: Equatable {
    case defaultApp
    case named(String)

    /// The default app's name on the wire, the same as Android's `FirebaseApp.DEFAULT_APP_NAME`.
    static let defaultName = "[DEFAULT]"

    init(_ name: String) throws {
        if name == Self.defaultName {
            self = .defaultApp
            return
        }
        guard !name.isEmpty, name.utf8.allSatisfy(Self.isAllowed) else {
            throw InvalidFirebaseAppName(name: name)
        }
        self = .named(name)
    }

    /// The name the module reports back to PHP.
    var wireName: String {
        switch self {
        case .defaultApp: return Self.defaultName
        case let .named(name): return name
        }
    }

    /// ASCII letters, digits, `-` and `_`: the names FirebaseCore accepts that also mean the
    /// same app on Android.
    private static func isAllowed(_ byte: UInt8) -> Bool {
        switch byte {
        case UInt8(ascii: "a")...UInt8(ascii: "z"),
             UInt8(ascii: "A")...UInt8(ascii: "Z"),
             UInt8(ascii: "0")...UInt8(ascii: "9"),
             UInt8(ascii: "-"),
             UInt8(ascii: "_"):
            return true
        default:
            return false
        }
    }
}

struct InvalidFirebaseAppName: Error, CustomStringConvertible {
    let name: String

    var description: String {
        "Invalid Firebase app name \"\(name)\": use [DEFAULT] or letters, digits, - and _"
    }
}
