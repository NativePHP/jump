import Combine
import CoreGraphics
import CoreText
import Foundation

/// Only SuperNative's versioned family/weight tokens may trigger a download.
/// The resolver stays synchronous. Missing faces use its normal system fallback
/// until CoreText is ready, then SwiftUI re-evaluates the existing text views.
final class JumpPreviewFonts: NSObject, URLSessionDataDelegate, @unchecked Sendable {
    static let shared = JumpPreviewFonts(
        directory: URL.applicationSupportDirectory.appending(path: "JumpPreviewFonts", directoryHint: .isDirectory)
    )

    private static let faceLimit = 5 * 1024 * 1024
    private static let cacheLimit = 32 * 1024 * 1024
    private enum State {
        case pending(TimeInterval), ready(String), retryAfter(TimeInterval, TimeInterval)
    }

    private let lock = NSLock()
    private var states: [String: State] = [:]

    // All file operations, registration and network callbacks share a serial
    // background queue. Only the fast lookup table above needs locking.
    private let directory: URL
    private let io = OperationQueue()
    private var session: URLSession!
    private var downloads: [Int: Download] = [:]
    private var registered: Set<URL> = []

    private final class Download {
        let token: String
        var bytes = Data()

        init(_ token: String) { self.token = token }
    }

    init(directory: URL, configuration: URLSessionConfiguration = .ephemeral) {
        self.directory = directory
        super.init()
        io.maxConcurrentOperationCount = 1
        io.qualityOfService = .utility
        configuration.timeoutIntervalForRequest = 12
        configuration.timeoutIntervalForResource = 25
        configuration.httpMaximumConnectionsPerHost = 3
        configuration.httpShouldSetCookies = false
        configuration.httpCookieStorage = nil
        configuration.urlCredentialStorage = nil
        configuration.urlCache = nil
        session = URLSession(configuration: configuration, delegate: self, delegateQueue: io)
    }

    func name(for token: String, bundled: (String, Int) -> String?) -> String? {
        guard token.utf8.count <= 80 else { return nil }
        lock.lock()
        defer { lock.unlock() }
        let now = ProcessInfo.processInfo.systemUptime
        let retryDelay: TimeInterval
        switch states[token] {
        case .ready(let name): return name
        case .pending: return nil
        case .retryAfter(let deadline, let delay):
            guard now >= deadline else { return nil }
            retryDelay = min(300, delay * 2)
        case nil: retryDelay = 15
        }

        guard token.range(of: #"\Asnf1_[A-Za-z0-9]+(?:_[A-Za-z0-9]+)*_[1-9]00\z"#, options: .regularExpression) != nil,
              let weight = Int(token.suffix(3)) else { return nil }
        let family = token.dropFirst(5).dropLast(4).replacingOccurrences(of: "_", with: "")
        if let name = bundled(family, weight) {
            states[token] = .ready(name)
            return name
        }

        states[token] = .pending(retryDelay)
        io.addOperation { self.load(token) }
        return nil
    }

    private func complete(_ token: String, name: String?) {
        let wait: TimeInterval = lock.withLock {
            if let name {
                states[token] = .ready(name)
                return 0
            }
            guard case .pending(let delay) = states[token] else { return 0 }
            states[token] = .retryAfter(ProcessInfo.processInfo.systemUptime + delay, delay)
            return delay
        }
        // A failure only triggers another request if a visible view still
        // resolves this token after the backoff. No off-screen retry loop.
        DispatchQueue.main.asyncAfter(deadline: .now() + wait) {
            // NativeUITextRenderer and NUIScaledFontModifier already observe
            // this store. Preserve navigation, focus and scroll positions.
            NativeUITheme.shared.objectWillChange.send()
        }
    }

    private func load(_ token: String) {
        let file = directory.appendingPathComponent(token + ".ttf")
        if let info = try? file.resourceValues(forKeys: [.isRegularFileKey, .isSymbolicLinkKey, .fileSizeKey]),
           info.isRegularFile == true, info.isSymbolicLink != true, let size = info.fileSize, size <= Self.faceLimit,
           let bytes = try? Data(contentsOf: file), let name = Self.validate(bytes), register(file, as: name) {
            try? FileManager.default.setAttributes([.modificationDate: Date()], ofItemAtPath: file.path)
            complete(token, name: name)
            return
        }

        guard let url = URL(string: "https://app.supernative.app/jump/fonts/\(token).ttf") else {
            complete(token, name: nil)
            return
        }
        let task = session.dataTask(with: url)
        downloads[task.taskIdentifier] = Download(token)
        task.resume()
    }

    func urlSession(_ session: URLSession, task: URLSessionTask, willPerformHTTPRedirection response: HTTPURLResponse,
                    newRequest request: URLRequest, completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }

    func urlSession(_ session: URLSession, dataTask: URLSessionDataTask, didReceive response: URLResponse,
                    completionHandler: @escaping (URLSession.ResponseDisposition) -> Void) {
        guard let http = response as? HTTPURLResponse, http.statusCode == 200,
              http.url == dataTask.originalRequest?.url, http.expectedContentLength <= Self.faceLimit else {
            completionHandler(.cancel)
            return
        }
        completionHandler(.allow)
    }

    func urlSession(_ session: URLSession, dataTask: URLSessionDataTask, didReceive data: Data) {
        // Also cap chunked responses and the decompressed length.
        guard let download = downloads[dataTask.taskIdentifier] else { return }
        guard data.count <= Self.faceLimit - download.bytes.count else {
            downloads.removeValue(forKey: dataTask.taskIdentifier)
            dataTask.cancel()
            complete(download.token, name: nil)
            return
        }
        download.bytes.append(data)
    }

    func urlSession(_ session: URLSession, task: URLSessionTask, didCompleteWithError error: Error?) {
        guard let download = downloads.removeValue(forKey: task.taskIdentifier) else { return }
        let name = error == nil ? save(download.bytes, token: download.token) : nil
        complete(download.token, name: name)
    }

    private static func validate(_ bytes: Data) -> String? {
        guard (12...faceLimit).contains(bytes.count),
              bytes.starts(with: [0, 1, 0, 0]) || bytes.starts(with: "true".utf8) || bytes.starts(with: "OTTO".utf8) else { return nil }

        // Reject truncated sfnt tables before the OS tries to parse them.
        let count = Int(bytes[4]) << 8 | Int(bytes[5])
        let tableEnd = 12 + 16 * count
        guard (1...256).contains(count), tableEnd <= bytes.count else { return nil }
        let valid = bytes.withUnsafeBytes { (raw: UnsafeRawBufferPointer) in
            for entry in stride(from: 12, to: tableEnd, by: 16) {
                let start = Int(raw.loadUnaligned(fromByteOffset: entry + 8, as: UInt32.self).bigEndian)
                let length = Int(raw.loadUnaligned(fromByteOffset: entry + 12, as: UInt32.self).bigEndian)
                if start < tableEnd || start + length > raw.count { return false }
            }
            return true
        }
        guard valid, let provider = CGDataProvider(data: bytes as CFData), let font = CGFont(provider),
              font.numberOfGlyphs > 0, let name = font.postScriptName as String?, !name.isEmpty else { return nil }
        return name
    }

    private func register(_ file: URL, as name: String) -> Bool {
        // An unsupported weight may resolve to the same regular face as
        // another token. Reuse the registered face instead of registering it twice.
        let existing = CTFontCreateWithName(name as CFString, 12, nil)
        if CTFontCopyPostScriptName(existing) as String == name { return true }

        var error: Unmanaged<CFError>?
        if !CTFontManagerRegisterFontsForURL(file as CFURL, .process, &error) {
            guard let cause = error?.takeRetainedValue(),
                  CFErrorGetCode(cause) == CTFontManagerError.alreadyRegistered.rawValue else { return false }
        }
        registered.insert(file)
        return true
    }

    private func save(_ data: Data, token: String) -> String? {
        guard let name = Self.validate(data) else { return nil }
        let manager = FileManager.default
        let file = directory.appendingPathComponent(token + ".ttf")
        do {
            var folder = directory
            try manager.createDirectory(at: folder, withIntermediateDirectories: true)
            var attributes = URLResourceValues()
            attributes.isExcludedFromBackup = true
            try folder.setResourceValues(attributes)
            guard try reserve(data.count, replacing: file) else { return nil }
            try data.write(to: file, options: .atomic)
            guard register(file, as: name) else {
                try? manager.removeItem(at: file)
                return nil
            }
            return name
        } catch {
            return nil
        }
    }

    /// Evict least-recently-used files from prior launches. CoreText requires
    /// registered URLs to stay in place until the process exits.
    private func reserve(_ count: Int, replacing file: URL) throws -> Bool {
        let manager = FileManager.default
        let keys: Set<URLResourceKey> = [.fileSizeKey, .contentModificationDateKey, .isRegularFileKey]
        let files = try manager.contentsOfDirectory(at: directory, includingPropertiesForKeys: Array(keys))
        var used = count
        var candidates: [(url: URL, size: Int, date: Date)] = []
        for url in files where url != file && url.pathExtension == "ttf" {
            let info = try url.resourceValues(forKeys: keys)
            guard info.isRegularFile == true, let size = info.fileSize else { continue }
            used += size
            if !registered.contains(url) {
                candidates.append((url, size, info.contentModificationDate ?? .distantPast))
            }
        }
        for item in candidates.sorted(by: { $0.date < $1.date }) where used > Self.cacheLimit {
            try manager.removeItem(at: item.url)
            used -= item.size
        }
        return used <= Self.cacheLimit
    }
}
