import Foundation

#if canImport(UIKit)
import SwiftUI
import UIKit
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
        #if canImport(UIKit)
        verifyInset()
        #endif
        print("Jump header check passed")
    }

    #if canImport(UIKit)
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
