// Reads one JSON command per line and calls the SDK, for contract.mjs.
import FootfallApp
import Foundation

struct Command: Decodable {
    let `do`: String
    let endpoint: String?
    let appKey: String?
    let name: String?
    let props: Props?
}

struct Props: Decodable {
    let plan: String?
    let revenue: Double?
    let n: Int?
    let ok: Bool?

    var values: [String: Any] {
        var out: [String: Any] = [:]
        if let plan { out["plan"] = plan }
        if let revenue { out["revenue"] = revenue }
        if let n { out["n"] = n }
        if let ok { out["ok"] = ok }
        return out
    }
}

setvbuf(stdout, nil, _IOLBF, 0)
while let line = readLine() {
    let c = try JSONDecoder().decode(Command.self, from: Data(line.utf8))
    switch c.do {
    case "start": Footfall.start(endpoint: c.endpoint!, appKey: c.appKey!, debug: true)
    case "screen": Footfall.screen(c.name!)
    case "event": Footfall.event(c.name!, props: c.props!.values)
    case "odd":
        var props: [String: Any] = ["nan": Double.nan, "inf": Float.infinity, "list": [1], "map": ["a": 1]]
        for i in 0..<40 { props["p\(i)"] = String(repeating: "x", count: 600) }
        Footfall.event("odd", props: props)
    case "big":
        var props: [String: Any] = ["revenue": 9.5]
        for i in 0..<20 { props["p\(i)"] = String(repeating: "ü", count: 500) }
        Footfall.event("big", props: props)
    case "flush": Footfall.flush()
    case "stop": Footfall.stop()
    default: fatalError(line)
    }
    print("ok")
}
