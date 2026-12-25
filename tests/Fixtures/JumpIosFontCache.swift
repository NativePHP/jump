import Combine
import Foundation

// The cache only uses the existing theme's invalidation signal.
final class NativeUITheme: ObservableObject {
    static let shared = NativeUITheme()
    @Published var dark = false
}

// No requests leave the process. Exercise the real URLSession and CoreText paths.
final class FontProtocol: URLProtocol {
    static let lock = NSLock()
    static var requests: [String] = []
    static var font = Data()

    override class func canInit(with request: URLRequest) -> Bool { true }
    override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
    override func stopLoading() {}
    override func startLoading() {
        let url = request.url!
        precondition(request.httpMethod == "GET")
        precondition(url.absoluteString == "https://app.supernative.app/jump/fonts/" + url.lastPathComponent)
        Self.lock.withLock { Self.requests.append(url.lastPathComponent) }
        let response = HTTPURLResponse(url: url, statusCode: 200, httpVersion: "HTTP/1.1", headerFields: nil)!
        client?.urlProtocol(self, didReceive: response, cacheStoragePolicy: .notAllowed)
        switch url.lastPathComponent {
        case "snf1_Invalid_400.ttf": client?.urlProtocol(self, didLoad: Self.font.prefix(Self.font.count / 2))
        case "snf1_Large_400.ttf":
            client?.urlProtocol(self, didLoad: Self.font)
            client?.urlProtocol(self, didLoad: Data(count: 5 * 1024 * 1024))
        default: client?.urlProtocol(self, didLoad: Self.font)
        }
        client?.urlProtocolDidFinishLoading(self)
    }
}

@main
enum CacheTest {
    static func eventually(_ check: () -> Bool) {
        let deadline = Date().addingTimeInterval(5)
        while !check() {
            precondition(Date() < deadline, "Timeout waiting for cached font")
            RunLoop.main.run(until: Date().addingTimeInterval(0.01))
        }
    }

    static func main() throws {
        let directory = URL(fileURLWithPath: CommandLine.arguments[1], isDirectory: true)
        FontProtocol.font = try Data(contentsOf: URL(fileURLWithPath: CommandLine.arguments[2]))
        let config = URLSessionConfiguration.ephemeral
        config.protocolClasses = [FontProtocol.self]
        let fonts = JumpPreviewFonts(directory: directory, configuration: config)
        var redraws = 0
        let observer = NativeUITheme.shared.objectWillChange.sink {
            precondition(Thread.isMainThread)
            redraws += 1
        }
        defer { observer.cancel() }

        let exact = fonts.name(for: "snf1_Space_Grotesk_600") { family, weight in
            precondition(family == "SpaceGrotesk" && weight == 600)
            return "Exact"
        }
        precondition(exact == "Exact")
        for invalid in ["snf1_../a_400", "snf1_A_401", "snf1_A_400\n", "snf1_A__B_400", "snf1_" + String(repeating: "A", count: 72) + "_400"] {
            precondition(fonts.name(for: invalid) { _, _ in fatalError() } == nil)
        }

        try FileManager.default.createDirectory(at: directory, withIntermediateDirectories: true)
        let old = directory.appendingPathComponent("snf1_Old_400.ttf")
        try Data().write(to: old)
        let handle = try FileHandle(forWritingTo: old)
        try handle.truncate(atOffset: 32 * 1024 * 1024)
        try handle.close()

        let token = "snf1_Rock_Salt_400"
        let path = directory.appendingPathComponent(token + ".ttf")
        try Data("corrupt".utf8).write(to: path)
        DispatchQueue.concurrentPerform(iterations: 32) { _ in
            _ = fonts.name(for: token) { _, _ in nil }
        }
        eventually { redraws == 1 }
        let ps = fonts.name(for: token) { _, _ in fatalError() }
        precondition(ps != nil && !FileManager.default.fileExists(atPath: old.path))
        let saved = try Data(contentsOf: path)
        precondition(saved == FontProtocol.font)

        let another = JumpPreviewFonts(directory: directory, configuration: config)
        _ = another.name(for: token) { _, _ in nil }
        eventually { redraws == 2 }
        precondition(another.name(for: token) { _, _ in fatalError() } == ps)
        precondition(FontProtocol.lock.withLock { FontProtocol.requests == [token + ".ttf"] })

        // This weight was unavailable and the server sent the same regular file.
        _ = fonts.name(for: "snf1_Rock_Salt_700") { _, _ in nil }
        eventually { redraws == 3 }
        precondition(fonts.name(for: "snf1_Rock_Salt_700") { _, _ in fatalError() } == ps)

        for bad in ["snf1_Invalid_400", "snf1_Large_400"] {
            _ = fonts.name(for: bad) { _, _ in nil }
            eventually { FontProtocol.lock.withLock { FontProtocol.requests.contains(bad + ".ttf") } }
            RunLoop.main.run(until: Date().addingTimeInterval(0.2))
            precondition(fonts.name(for: bad) { _, _ in fatalError() } == nil)
            precondition(!FileManager.default.fileExists(atPath: directory.appendingPathComponent(bad + ".ttf").path))
        }
        precondition(redraws == 3)
        print("Jump iOS font cache passed")
    }
}
