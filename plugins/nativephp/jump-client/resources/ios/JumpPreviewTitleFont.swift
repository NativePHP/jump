import SwiftUI
import UIKit

/// iOS draws large and automatic titles itself, and SwiftUI has no font API
/// for them. Put a preview's downloaded face on the navigation bar instead.
/// Without this they use Jump's own default font, which has no bold file.
struct JumpPreviewTitleFont: View {
    let token: String
    let preview: Bool

    // JumpPreviewFonts signals this store once a face has downloaded.
    @ObservedObject private var theme = NativeUITheme.shared

    init(_ root: NativeUINode, font: String) {
        token = root.props.getString(font, default: "")
        preview = root.props.getString("current_uri", default: "") == "/supernative"
    }

    var body: some View {
        Probe(face: preview && Self.isPreview(token) ? NativeUIFontResolver.postScriptName(for: token) : nil, preview: preview)
            .allowsHitTesting(false)
            .accessibilityHidden(true)
    }

    /// A preview face already is one weight. Asking for another on top makes
    /// iOS look for a different file.
    static func inline(_ name: String?, token: String) -> Font {
        guard let name else { return .headline }

        return isPreview(token) ? .custom(name, size: 17) : .custom(name, size: 17).weight(.semibold)
    }

    private static func isPreview(_ token: String) -> Bool { token.hasPrefix("snf1_") }

    private struct Probe: UIViewRepresentable {
        let face: String?
        let preview: Bool

        func makeUIView(context: Context) -> Anchor { Anchor() }

        func updateUIView(_ anchor: Anchor, context: Context) {
            anchor.face = face
            anchor.preview = preview
            anchor.apply()
        }
    }

    final class Anchor: UIView {
        var face: String?
        var preview = false

        /// Jump's own screens can reuse a bar that a preview has styled.
        private static let styled = NSHashTable<UINavigationBar>.weakObjects()

        // A covered level leaves the window, and returns when it is uncovered.
        override func didMoveToWindow() {
            super.didMoveToWindow()
            apply()
        }

        func apply() {
            guard window != nil else { return }
            var responder: UIResponder? = self
            var screen: UIViewController?
            while let current = responder, !(current is UINavigationController) {
                screen = current as? UIViewController ?? screen
                responder = current.next
            }
            guard let bar = (responder as? UINavigationController)?.navigationBar else { return }

            if preview {
                bar.titleTextAttributes = [.font: font(17, .semibold)]
                bar.largeTitleTextAttributes = [.font: font(34, .bold)]
                Self.styled.add(bar)
            } else if Self.styled.contains(bar) {
                bar.titleTextAttributes = UINavigationBar.appearance().titleTextAttributes
                bar.largeTitleTextAttributes = UINavigationBar.appearance().largeTitleTextAttributes
                Self.styled.remove(bar)
            } else {
                return
            }
            if let item = screen?.navigationItem { restyle(item, from: bar) }
        }

        /// A bar with its own color gives the screen a separate appearance,
        /// which copied the title font before this one had downloaded.
        private func restyle(_ item: UINavigationItem, from bar: UINavigationBar) {
            func updated(_ appearance: UINavigationBarAppearance?) -> UINavigationBarAppearance? {
                guard let copy = appearance?.copy() as? UINavigationBarAppearance else { return nil }
                copy.titleTextAttributes[.font] = bar.titleTextAttributes?[.font]
                copy.largeTitleTextAttributes[.font] = bar.largeTitleTextAttributes?[.font]
                return copy
            }
            item.standardAppearance = updated(item.standardAppearance)
            item.scrollEdgeAppearance = updated(item.scrollEdgeAppearance)
            item.compactAppearance = updated(item.compactAppearance)
            item.compactScrollEdgeAppearance = updated(item.compactScrollEdgeAppearance)
        }

        private func font(_ size: CGFloat, _ weight: UIFont.Weight) -> UIFont {
            face.flatMap { UIFont(name: $0, size: size) } ?? .systemFont(ofSize: size, weight: weight)
        }
    }
}
