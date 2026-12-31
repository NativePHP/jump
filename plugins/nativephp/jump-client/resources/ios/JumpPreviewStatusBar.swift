import Foundation

// NativePHP hoists system bars into a tabs/stack sentinel. Look only at the
// active screen's outer column, never a list item, toolbar action or sheet.
enum JumpHeaderPaint {
    // A matching pair means the preview has one fixed header paint.
    // Adaptive screens and Jump itself must continue following the device.
    static func fixedDark(_ root: NativeUINode?) -> Bool? {
        guard let root, let color = rgb(in: root, dark: false),
              color == rgb(in: root, dark: true) else { return nil }
        func linear(_ byte: UInt32) -> Double {
            let channel = Double(byte & 255) / 255
            return channel <= 0.04045 ? channel / 12.92 : pow((channel + 0.055) / 1.055, 2.4)
        }
        let luminance = 0.2126 * linear(color >> 16) + 0.7152 * linear(color >> 8) + 0.0722 * linear(color)
        return 1.05 / (luminance + 0.05) > (luminance + 0.05) / 0.05
    }

    static func rgb(in root: NativeUINode, dark: Bool) -> UInt32? {
        let shell: NativeUINode?
        switch root.type {
        case "column": shell = root
        case "native_root_stack", "native_root_tabs": shell = root.children.first { $0.type == "column" }
        default: return nil
        }

        let prefix = "jump-supernative-header-"
        guard let ref = shell?.props.getString("ref"), ref.hasPrefix(prefix) else { return nil }
        let pair = ref.dropFirst(prefix.count).split(separator: "-", omittingEmptySubsequences: false)
        guard pair.count == 2, pair.allSatisfy({ $0.count == 6 && $0.allSatisfy(\.isHexDigit) }),
              let lightRGB = UInt32(pair[0], radix: 16), let darkRGB = UInt32(pair[1], radix: 16) else { return nil }
        return dark ? darkRGB : lightRGB
    }
}

#if canImport(UIKit)
import SwiftUI
import UIKit

/// A paint-only strip on the actual hosting window. A screen background
/// inside a NavigationStack or a sheet stops at that container's safe edge.
/// Keep the strip outside layout, in the same scene, below the system icons.
struct JumpPreviewStatusBar: UIViewRepresentable {
    let rgb: UInt32

    func makeUIView(context: Context) -> Anchor {
        Anchor()
    }

    func updateUIView(_ anchor: Anchor, context: Context) {
        anchor.strip.backgroundColor = UIColor(
            red: CGFloat(rgb >> 16 & 255) / 255,
            green: CGFloat(rgb >> 8 & 255) / 255,
            blue: CGFloat(rgb & 255) / 255,
            alpha: 1
        )
    }

    static func dismantleUIView(_ anchor: Anchor, coordinator: ()) {
        anchor.strip.removeFromSuperview()
    }

    final class Anchor: UIView {
        let strip = UIView()

        override func didMoveToWindow() {
            super.didMoveToWindow()
            strip.removeFromSuperview()
            guard let window else { return }

            strip.translatesAutoresizingMaskIntoConstraints = false
            strip.isUserInteractionEnabled = false
            strip.accessibilityElementsHidden = true
            window.addSubview(strip)
            NSLayoutConstraint.activate([
                strip.leadingAnchor.constraint(equalTo: window.leadingAnchor),
                strip.trailingAnchor.constraint(equalTo: window.trailingAnchor),
                strip.topAnchor.constraint(equalTo: window.topAnchor),
                strip.bottomAnchor.constraint(equalTo: window.safeAreaLayoutGuide.topAnchor)
            ])
        }
    }
}
#endif
