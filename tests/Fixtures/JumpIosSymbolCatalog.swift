// Fake a small device symbol catalog so the generated helper can run off-device.
struct UIImage {
    init?(systemName: String) {
        guard ["envelope", "envelope.open", "envelope.open.fill", "envelope.fill",
               "house.fill", "questionmark.circle", "ellipsis"].contains(systemName) else { return nil }
    }
}

enum NativeIcon { static let customPrefix = "custom:" }
enum NativeLog { static func debug(_ value: String) {} }

@main
enum CheckSymbols {
    static func main() {
        for name in ["envelope.open", "envelope.open.fill", "Envelope.Open.Fill", "mail",
                     "custom:mail", "envelope.open.unreleased", "home", "newer.unknown.shape", "envelope_open", "ellipsis.fill"] {
            print(getIconForName(name))
        }
    }
}
