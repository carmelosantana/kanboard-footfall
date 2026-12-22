// swift-tools-version:5.9
import PackageDescription

let package = Package(
    name: "FootfallApp",
    platforms: [.iOS(.v15), .macOS(.v12), .tvOS(.v15), .watchOS(.v8)],
    products: [.library(name: "FootfallApp", targets: ["FootfallApp"])],
    targets: [
        .target(name: "FootfallApp", resources: [.copy("PrivacyInfo.xcprivacy")]),
    ]
)
