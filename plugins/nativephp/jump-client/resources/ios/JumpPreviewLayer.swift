import Foundation

/// Lift just Jump's own edit notice out of the screen column. Its native
/// tab or navigation container can have a different center than the window.
/// Keep the original node (and its dismiss callback) intact.
struct JumpPreviewLayers {
    let content: NativeUITree
    let progress: NativeUINode?

    init(_ tree: NativeUITree) {
        let root = tree.root
        let shell: NativeUINode?
        switch root.type {
        case "column": shell = root
        case "native_root_stack", "native_root_tabs": shell = root.children.first { $0.type == "column" }
        default: shell = nil
        }
        guard let shell, let notice = shell.children.first(where: {
            $0.type == "pressable" && $0.props.getString("ref") == "supernative-edit-progress"
        }) else {
            content = tree
            progress = nil
            return
        }

        progress = notice
        let page = shell.copy(children: shell.children.filter { $0 !== notice })
        let base = root === shell ? page : root.copy(children: root.children.map { $0 === shell ? page : $0 })
        content = NativeUITree(version: tree.version, callbackCount: tree.callbackCount, root: base)
    }
}

#if canImport(UIKit)
import SwiftUI

struct JumpPreviewLayer: View {
    let tree: NativeUITree
    @Environment(\.colorScheme) private var deviceScheme

    var body: some View {
        let layers = JumpPreviewLayers(tree)
        let scheme = JumpHeaderPaint.fixedDark(tree.root).map { $0 ? ColorScheme.dark : .light }
        NativeTreeRenderer(tree: layers.content)
            .accessibilityHidden(layers.progress != nil)
            .overlay {
                if let notice = layers.progress {
                    GeometryReader { bounds in
                        NodeView(node: notice)
                            .frame(width: bounds.size.width, height: bounds.size.height)
                            .accessibilityAddTraits(.isModal)
                    }
                    .ignoresSafeArea()
                }
            }
            .environment(\.colorScheme, scheme ?? deviceScheme)
    }
}
#endif
