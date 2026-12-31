import Foundation
import UIKit
import Speech
import AVFoundation

// MARK: - JumpClient Function Namespace

/// Functions for running a Jump session against a `native:jump` dev server.
/// Namespace: "JumpClient.*"
enum JumpClientFunctions {

    final class Dictate: BridgeFunction {
        private static var session = ""
        private static var text = ""
        private static var listening = false
        private static var engine: AVAudioEngine?
        private static var task: SFSpeechRecognitionTask?
        private static var request: SFSpeechAudioBufferRecognitionRequest?
        private static var recognizer: SFSpeechRecognizer?

        func execute(parameters: [String: Any]) throws -> [String: Any] {
            guard let id = parameters["id"] as? String, id.count == 20,
                  let action = parameters["action"] as? String else { return [:] }
            if Thread.isMainThread { return Self.perform(id, action) }
            return DispatchQueue.main.sync { Self.perform(id, action) }
        }

        private static var local: Bool {
            !JumpBridgeRelay.shared.isConnected && !JumpElementRuntime.shared.isActive &&
                !JumpWebViewSession.shared.isActive && NativeUIBridge.shared.isActive
        }

        private static func perform(_ id: String, _ action: String) -> [String: Any] {
            guard local else { end(); text = ""; return [:] }
            if action == "start" {
                end()
                session = id
                text = ""
                listening = true
                SFSpeechRecognizer.requestAuthorization { auth in
                    DispatchQueue.main.async {
                        guard session == id && listening else { return }
                        guard auth == .authorized && local else { end(); return }
                        AVAudioApplication.requestRecordPermission { granted in
                            DispatchQueue.main.async {
                                guard session == id && listening else { return }
                                guard granted && local else { end(); return }
                                begin(id)
                            }
                        }
                    }
                }
                DispatchQueue.main.asyncAfter(deadline: .now() + 55) {
                    if session == id { end() }
                }
            }
            guard session == id else { return [:] }
            if action == "stop" || action == "cancel" { end() }
            if listening { return ["state": "listening"] }
            let result = action == "cancel" ? "" : text
            session = ""
            text = ""
            return ["state": "done", "text": result]
        }

        private static func begin(_ id: String) {
            guard let speech = SFSpeechRecognizer(), speech.isAvailable else { end(); return }
            do {
                let audio = AVAudioSession.sharedInstance()
                try audio.setCategory(.record, mode: .measurement, options: .duckOthers)
                try audio.setActive(true)
                let recorder = AVAudioEngine()
                let input = recorder.inputNode
                let format = input.outputFormat(forBus: 0)
                guard format.sampleRate > 0 && format.channelCount > 0 else { end(); return }
                let buffer = SFSpeechAudioBufferRecognitionRequest()
                buffer.shouldReportPartialResults = true
                buffer.requiresOnDeviceRecognition = speech.supportsOnDeviceRecognition
                input.installTap(onBus: 0, bufferSize: 1024, format: format) { data, _ in buffer.append(data) }
                request = buffer
                engine = recorder
                recognizer = speech
                task = speech.recognitionTask(with: buffer) { result, error in
                    DispatchQueue.main.async {
                        guard session == id && listening else { return }
                        if let result { text = String(result.bestTranscription.formattedString.prefix(2000)) }
                        if error != nil || result?.isFinal == true || !local { end() }
                    }
                }
                recorder.prepare()
                try recorder.start()
            } catch { end() }
        }

        private static func end() {
            listening = false
            engine?.stop()
            engine?.inputNode.removeTap(onBus: 0)
            request?.endAudio()
            task?.cancel()
            if engine != nil { try? AVAudioSession.sharedInstance().setActive(false, options: .notifyOthersOnDeactivation) }
            engine = nil
            task = nil
            request = nil
            recognizer = nil
        }
    }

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

    // MARK: - JumpClient.DeviceModel

    /// The hardware model, such as "iPhone18,1". `UIDevice.model` only says
    /// "iPhone". The simulator reports the model it's simulating. This names a
    /// kind of phone, never one particular phone.
    final class DeviceModel: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            if let simulated = ProcessInfo.processInfo.environment["SIMULATOR_MODEL_IDENTIFIER"] {
                return ["model": simulated]
            }
            var system = utsname()
            guard uname(&system) == 0 else { return [:] }
            let model = withUnsafeBytes(of: &system.machine) { bytes in
                String(decoding: bytes.prefix(while: { $0 != 0 }), as: UTF8.self)
            }
            return model.isEmpty ? [:] : ["model": model]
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
