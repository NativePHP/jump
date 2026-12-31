import Foundation

#if canImport(UIKit)
import SwiftUI
import UIKit

// Simulate the top and bottom insets of an iOS navigation container.
// The progress node must be hosted outside that container.
struct NativeTreeRenderer: View {
    let tree: NativeUITree
    var body: some View { Color.clear.padding(.top, 112).padding(.bottom, 60) }
}
struct NodeView: View {
    let node: NativeUINode
    var body: some View { Color.clear.overlay { Probe() } }
    struct Probe: UIViewRepresentable {
        func makeUIView(context: Context) -> UIView { UIView() }
        func updateUIView(_ view: UIView, context: Context) { view.tag = 1234
            view.accessibilityIdentifier = context.environment.colorScheme == .dark ? "dark" : "light" }
    }
}
#endif

@main
enum JumpIosHeaderCheck {
    static func node(_ type: String, ref: String = "", children: [NativeUINode] = []) -> NativeUINode {
        NativeUINode(id: 1, type: type, layout: nil, style: nil, props: GenericProps(["ref": ref]),
                     onPress: 0, onLongPress: 0, children: children)
    }

    @MainActor static func main() {
        let marker = "jump-supernative-header-007aFF-AA0033"
        let column = node("column", ref: marker)
        let stack = node("native_root_stack", children: [node("top_bar_action"), column])
        let tabs = node("native_root_tabs", children: [node("bottom_nav_item"), column])
        precondition(JumpHeaderPaint.fixedDark(nil) == nil)
        precondition(JumpHeaderPaint.fixedDark(stack) == nil)
        precondition(JumpHeaderPaint.fixedDark(node("column", ref: "invalid")) == nil)
        for (hex, expected) in [("0b0b0c", true), ("fafbfd", false), ("000000", true), ("ffffff", false)] {
            let fixed = node("column", ref: "jump-supernative-header-\(hex)-\(hex)")
            for shell in [fixed, node("native_root_stack", children: [fixed]), node("native_root_tabs", children: [fixed])] {
                precondition(JumpHeaderPaint.fixedDark(shell) == expected)
            }
        }
        for root in [column, stack, tabs] {
            precondition(JumpHeaderPaint.rgb(in: root, dark: false) == 0x007aff)
            precondition(JumpHeaderPaint.rgb(in: root, dark: true) == 0xaa0033)
        }
        for root in [node("column"), node("column", children: [column]), node("text", ref: marker),
                     node("native_root_stack", children: [node("bottom_sheet", children: [column])])] {
            precondition(JumpHeaderPaint.rgb(in: root, dark: false) == nil)
        }
        for pair in ["", "123456", "123456-", "+23456-000000", "000000-12345z", "000000-123456-"] {
            let malformed = node("column", ref: "jump-supernative-header-" + pair)
            precondition(JumpHeaderPaint.rgb(in: malformed, dark: false) == nil)
        }
        verifyProgress()
        #if canImport(UIKit)
        verifyOppositeAppearances()
        verifyInset()
        #endif
        print("Jump header check passed")
    }

    @MainActor static func verifyProgress() {
        let notice = node("pressable", ref: "supernative-edit-progress")
        let content = node("scroll_view", children: [notice])
        let page = node("column", children: [content, notice])
        let tab = node("bottom_nav_item")
        let tabs = node("native_root_tabs", children: [tab, page])
        let stack = node("native_root_stack", children: [page])
        for root in [page, stack, tabs] {
            let tree = NativeUITree(version: 42, callbackCount: 3, root: root)
            let layers = JumpPreviewLayers(tree)
            precondition(layers.progress === notice)
            precondition(layers.content.version == 42 && layers.content.callbackCount == 3)
            let base = layers.content.root
            let body = base.type == "column" ? base : base.children.last!
            precondition(body.children.count == 1 && body.children.first === content)
            if root === tabs { precondition(base.children.first === tab) }
            let clean = JumpPreviewLayers(layers.content)
            precondition(clean.content.root === base && clean.progress == nil)
            precondition(page.children.count == 2)
        }
        #if canImport(UIKit)
        let host = UIHostingController(rootView: JumpPreviewLayer(tree: NativeUITree(version: 42, callbackCount: 3, root: tabs)))
        let window = UIWindow(frame: CGRect(x: 0, y: 0, width: 430, height: 932))
        window.layer.isHidden = false
        host.view.frame = window.bounds
        window.addSubview(host.view)
        host.view.setNeedsLayout()
        host.view.layoutIfNeeded()
        CATransaction.flush()
        guard let progress = host.view.viewWithTag(1234) else { fatalError("Missing edit overlay") }
        precondition(progress.convert(progress.bounds, to: window) == window.bounds)
        #endif
    }

    #if canImport(UIKit)
    @MainActor static func verifyOppositeAppearances() {
        for (pair, device, expected) in [
            ("0b0b0c-0b0b0c", ColorScheme.light, "dark"),
            ("ffffff-ffffff", ColorScheme.dark, "light"),
            ("ffffff-000000", ColorScheme.dark, "dark"),
            ("ffffff-000000", ColorScheme.light, "light")
        ] {
            let notice = node("pressable", ref: "supernative-edit-progress")
            let page = node("column", ref: "jump-supernative-header-" + pair, children: [notice])
            let tree = NativeUITree(version: 42, callbackCount: 3, root: page)
            let host = UIHostingController(rootView: JumpPreviewLayer(tree: tree).environment(\.colorScheme, device))
            let window = UIWindow(frame: CGRect(x: 0, y: 0, width: 390, height: 844))
            window.layer.isHidden = false
            host.view.frame = window.bounds
            window.addSubview(host.view)
            host.view.setNeedsLayout()
            host.view.layoutIfNeeded()
            CATransaction.flush()
            precondition(host.view.viewWithTag(1234)?.accessibilityIdentifier == expected)
        }
    }

    // Exercise the actual SwiftUI attachment and UIKit safe-area constraints
    // in a simulator process, without installing a test app or using a device.
    @MainActor static func verifyInset() {
        let window = UIWindow(frame: CGRect(x: 0, y: 0, width: 393, height: 852))
        window.layer.isHidden = false
        let sheet = UIView(frame: CGRect(x: 9, y: 160, width: 375, height: 692))
        sheet.clipsToBounds = true
        let host = UIHostingController(rootView: AnyView(JumpPreviewStatusBar(rgb: 0x007aff)))
        host.view.frame = sheet.bounds
        sheet.addSubview(host.view)
        window.addSubview(sheet)
        func draw() {
            host.view.setNeedsLayout()
            host.view.layoutIfNeeded()
            window.layoutIfNeeded()
            CATransaction.flush()
        }
        draw()
        guard let strip = window.subviews.last, strip !== sheet else { fatalError("Missing strip") }
        precondition(window.safeAreaInsets.top > 0)
        precondition(strip.frame == CGRect(x: 0, y: 0, width: window.bounds.width, height: window.safeAreaInsets.top))
        precondition(strip.backgroundColor == UIColor(red: 0, green: 122.0 / 255, blue: 1, alpha: 1))
        precondition(!strip.isUserInteractionEnabled && strip.accessibilityElementsHidden)
        precondition(host.view.frame == sheet.bounds)
        host.rootView = AnyView(Color.white)
        draw()
        precondition(window.subviews == [sheet])
    }
    #endif
}
