// Footfall app SDK for Apple platforms. MIT licence.
// Events wait in memory only and go out in batches of up to 25 events and 16 KB. Nothing identifies the person across launches:
// no device ID, no advertising ID, no stored identifier.

import Foundation
#if canImport(FoundationNetworking)
import FoundationNetworking
#endif
#if canImport(UIKit)
import UIKit
#endif

public enum Footfall {
    private static let client = Client()

    /// Starts sending with an empty queue. Call once at launch: `Footfall.start(endpoint: "https://kb.example/footfall/api/app", appKey: "FF-A-...")`.
    public static func start(endpoint: String, appKey: String, debug: Bool = isDebugBuild) {
        guard let url = URL(string: endpoint) else { return }
        client.configure(url: url, appKey: appKey, system: System.current(debug: debug))
    }

    /// A screen view, such as `/home` or `settings`.
    public static func screen(_ name: String) { client.screen(name) }

    /// A named event on the current screen. Values are strings, numbers or booleans: up to 30, and 15 KB
    /// together. What does not fit is left out.
    public static func event(_ name: String, props: [String: Any] = [:]) { client.event(name, props: props) }

    /// Sends what is queued now, for example when the app moves to the background.
    public static func flush() { client.flush() }

    /// Stops sending and empties the queue.
    public static func stop() { client.stop() }

    public static var isDebugBuild: Bool {
        #if DEBUG
        return true
        #else
        return false
        #endif
    }
}

struct System: Encodable {
    let appVersion: String
    let os: String
    let osVersion: String
    let model: String
    let locale: String
    let debug: Bool

    static func current(debug: Bool) -> System {
        let info = Bundle.main.infoDictionary
        #if canImport(Darwin)
        var size = 0
        sysctlbyname("hw.machine", nil, &size, nil, 0)
        var machine = [CChar](repeating: 0, count: max(size, 1))
        sysctlbyname("hw.machine", &machine, &size, nil, 0)
        let model = String(cString: machine)
        #else
        let model = ""
        #endif
        #if os(iOS)
        let os = UIDevice.current.userInterfaceIdiom == .pad ? "iPadOS" : "iOS"
        #elseif os(macOS)
        let os = "macOS"
        #elseif os(tvOS)
        let os = "tvOS"
        #elseif os(Linux)
        let os = "Linux"
        #else
        let os = "watchOS"
        #endif
        let v = ProcessInfo.processInfo.operatingSystemVersion
        return System(
            appVersion: info?["CFBundleShortVersionString"] as? String ?? "",
            os: os,
            osVersion: "\(v.majorVersion).\(v.minorVersion)",
            model: model,
            locale: Locale.preferredLanguages.first ?? "",
            debug: debug
        )
    }
}

private struct Event: Encodable {
    let type: String
    let name: String
    let screen: String?
    let props: [String: Value]?
    let ts: Int64
}

/// An event as it is sent. The id tells the events of one batch apart from the rest of the queue.
private struct Queued {
    let id: Int
    let json: Data
}

private enum Value: Encodable {
    case string(String), number(Double), bool(Bool)

    init?(_ any: Any) {
        switch any {
        case let b as Bool: self = .bool(b)
        case let s as String: self = .string(String(s.prefix(500)))
        case let i as Int: self = .number(Double(i))
        case let d as Double where d.isFinite: self = .number(d)
        case let f as Float where f.isFinite: self = .number(Double(f))
        case let n as NSNumber where n.doubleValue.isFinite: self = .number(n.doubleValue)
        default: return nil
        }
    }

    func encode(to encoder: Encoder) throws {
        var c = encoder.singleValueContainer()
        switch self {
        case .string(let s): try c.encode(s)
        case .number(let n): try c.encode(n)
        case .bool(let b): try c.encode(b)
        }
    }
}

private final class Client {
    // Footfall reads at most 16,384 bytes and refuses the rest, which would lose the whole batch.
    private static let bodyMax = 16000
    private static let propsMax = 15360

    private let queue = DispatchQueue(label: "footfall")
    private var url: URL?
    private var appKey = ""
    private var head = Data()
    private var events: [Queued] = []
    private var current = "/"
    private var sending = false
    private var timer: DispatchSourceTimer?
    private var failures = 0
    private var retryAt = DispatchTime.now()
    private var lastID = 0
    private var run = 0

    init() {
        #if canImport(UIKit) && !os(watchOS)
        NotificationCenter.default.addObserver(forName: UIApplication.didEnterBackgroundNotification, object: nil, queue: nil) { _ in
            Footfall.flush()
        }
        #endif
    }

    func configure(url: URL, appKey: String, system: System) {
        guard let json = try? JSONEncoder().encode(system) else { return }
        queue.async {
            self.reset()
            self.url = url
            self.appKey = appKey
            self.head = Data("{\"system\":".utf8) + json + Data(",\"events\":[".utf8)
            let timer = DispatchSource.makeTimerSource(queue: self.queue)
            timer.schedule(deadline: .now() + 10, repeating: 10)
            timer.setEventHandler {
                if self.failures == 0 || DispatchTime.now() >= self.retryAt { self.send() }
            }
            timer.resume()
            self.timer = timer
        }
    }

    func screen(_ name: String) {
        guard !name.isEmpty else { return }
        queue.async {
            self.current = "/" + name.drop(while: { $0 == "/" })
            self.push(Event(type: "screen", name: self.current, screen: nil, props: nil, ts: Self.now()))
        }
    }

    func event(_ name: String, props: [String: Any]) {
        guard !name.isEmpty else { return }
        var clean: [String: Value] = [:]
        var room = Self.propsMax
        for (key, any) in props {
            guard let value = Value(any), let size = try? JSONEncoder().encode([key: value]).count, size <= room else { continue }
            room -= size
            clean[key] = value
            if clean.count >= 30 { break }
        }
        let kept = clean
        queue.async {
            self.push(Event(type: "event", name: name, screen: self.current, props: kept, ts: Self.now()))
        }
    }

    func flush() { queue.async { self.send() } }

    func stop() { queue.async { self.reset() } }

    private func reset() {
        timer?.cancel()
        timer = nil
        url = nil
        events.removeAll()
        current = "/"
        failures = 0
        sending = false
        run += 1
    }

    private static func now() -> Int64 { Int64(Date().timeIntervalSince1970 * 1000) }

    private func push(_ event: Event) {
        guard url != nil, let json = try? JSONEncoder().encode(event) else { return }
        lastID += 1
        events.append(Queued(id: lastID, json: json))
        if events.count > 500 { events.removeFirst(events.count - 500) }
        if events.count >= 25 && failures == 0 { send() }
    }

    /// The oldest events that fit in one request, and always at least one.
    private func nextBatch() -> ArraySlice<Queued> {
        var size = head.count + 2
        return events.prefix(25).prefix {
            size += $0.json.count + 1
            return $0.id == events[0].id || size <= Self.bodyMax
        }
    }

    /// Sends the queue batch by batch. 429, 5xx and network errors keep the batch and wait 10 seconds, then twice as
    /// long after each further failure, up to 5 minutes; any other reply removes it.
    private func send() {
        guard !sending, let url = url, !events.isEmpty else { return }
        let batch = nextBatch()
        let body = head + Data(batch.map(\.json).joined(separator: Data(",".utf8))) + Data("]}".utf8)
        var request = URLRequest(url: url)
        request.httpMethod = "POST"
        request.httpShouldHandleCookies = false
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.setValue(appKey, forHTTPHeaderField: "App-Key")
        request.httpBody = body
        request.timeoutInterval = 10
        sending = true
        let run = self.run
        URLSession.shared.dataTask(with: request) { _, response, error in
            let status = (response as? HTTPURLResponse)?.statusCode ?? 0
            self.queue.async {
                // Stopped or started again while this batch was out: the queue is another run's now.
                guard run == self.run else { return }
                self.sending = false
                if error != nil || status == 0 || status == 429 || status >= 500 {
                    // A second early, so the timer's own drift does not cost another ten.
                    let wait = self.failures < 5 ? 10 << self.failures : 300
                    self.failures += 1
                    self.retryAt = .now() + .seconds(wait - 1)
                    return
                }
                self.failures = 0
                // The cap may have trimmed the queue while this batch was out: remove exactly what was sent.
                let last = batch.last!.id
                self.events.removeAll { $0.id <= last }
                self.send()
            }
        }.resume()
    }
}
