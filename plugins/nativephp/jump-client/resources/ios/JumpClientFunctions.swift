import Foundation
import UIKit

// MARK: - JumpClient Function Namespace

/// Functions for running a Jump session against a `native:jump` dev server.
/// Namespace: "JumpClient.*"
enum JumpClientFunctions {

    // MARK: - JumpClient.CapturePreview

    /// A press in Jump's own UI authorizes one image. The result stays in
    /// memory and leaves the phone only if the user submits it from PHP.
    final class CapturePreview: BridgeFunction {
        private static var lastPress: (callback: Int, node: Int, time: TimeInterval)?

        private static var localPreview: Bool {
            !JumpBridgeRelay.shared.isConnected && !JumpElementRuntime.shared.isActive
                && !JumpWebViewSession.shared.isActive && NativeUIBridge.shared.isActive
        }

        // Called by the shell's press sender, before it wakes embedded PHP.
        static func recordPress(_ callbackId: Int, nodeId: Int) {
            guard Thread.isMainThread else { return }
            lastPress = localPreview ? (callbackId, nodeId, ProcessInfo.processInfo.systemUptime) : nil
        }

        func execute(parameters: [String: Any]) throws -> [String: Any] {
            guard parameters.isEmpty else { return [:] }
            let image = Thread.isMainThread
                ? MainActor.assumeIsolated { Self.capture() }
                : DispatchQueue.main.sync { Self.capture() }
            guard let image else { return [:] }

            // Compress off the UI thread when called from the native PHP loop.
            for quality: CGFloat in [0.82, 0.65, 0.45] {
                if let data = image.jpegData(compressionQuality: quality), data.count <= 1_048_576 {
                    return ["jpeg": data.base64EncodedString()]
                }
            }
            return [:]
        }

        @MainActor
        private static func capture() -> UIImage? {
            let press = lastPress
            lastPress = nil
            guard let press, ProcessInfo.processInfo.systemUptime - press.time <= 3,
                  localPreview, let tree = NativeUIBridge.shared.currentTree,
                  let action = NativeElementBridge.collectRefNodes(tree.root)["supernative-capture-preview"],
                  action.type == "pressable", action.onPress != 0,
                  action.id == press.node, action.onPress == press.callback,
                  let scene = UIApplication.shared.connectedScenes.compactMap({ $0 as? UIWindowScene })
                    .first(where: { $0.activationState == .foregroundActive }),
                  let window = scene.windows.first(where: { $0.isKeyWindow }),
                  let controller = window.rootViewController, controller.presentedViewController == nil,
                  !window.bounds.isEmpty else { return nil }

            let bounds = window.bounds
            let format = UIGraphicsImageRendererFormat()
            format.opaque = true
            format.scale = min(window.traitCollection.displayScale, 1600 / max(bounds.width, bounds.height))
            var complete = false
            let image = UIGraphicsImageRenderer(bounds: bounds, format: format).image { _ in
                complete = window.drawHierarchy(in: bounds, afterScreenUpdates: true)
            }
            return complete ? image : nil
        }
    }

    // MARK: - JumpClient.Connect

    /// Connect to a dev server by host + port. Drives `JumpBridgeRelay`, which
    /// opens the WebSocket to the dev server and streams its native UI into
    /// `NativeUIBridge.shared` (rendered in place by the shell's existing
    /// renderers).
    class Connect: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            guard let host = parameters["host"] as? String,
                  let port = parameters["port"] as? String else {
                print("❌ JumpClient.Connect missing host/port: \(parameters)")
                return [:]
            }
            print("🔌 JumpClient.Connect → \(host):\(port)")
            DispatchQueue.main.async {
                JumpEscapeHatchGesture.install()
                JumpBridgeRelay.shared.connect(host: host, port: port)
            }
            return [:]
        }
    }
}
