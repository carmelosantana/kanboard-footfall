#!/usr/bin/env bash
# Checks the Dart, Kotlin and Swift app SDKs against contract.mjs. Needs Docker and Node; takes about a minute.
#   Test/sdk/run.sh                all three
#   Test/sdk/run.sh dart kotlin    some of them
# Toolchains are official images pinned by digest, and the Kotlin compiler is checked against its published SHA-256.
# SDKs are built without network; the built drivers then reach the test server on 127.0.0.1.
set -euo pipefail

DART=dart:3.14.4@sha256:d8305614715c7638d847ad57904cd96e4f407363b5cd11984010ec66ab8e0f47
JAVA=eclipse-temurin:21-jdk@sha256:a23dfdaf46f0fed2a5332565fe504fc02cfe0149ca68f6a58722ab96020cf68d
SWIFT=swift:6.4.4-bookworm@sha256:37ae0d69ba39e61cd452d1ec0f0767bbf79885a3a2049c7bb9cd81ada3831b5a
KOTLIN=2.5.0
KOTLIN_SHA=eed3e0c994d7588d27f74e80c5623a97118006d78ed2c5bb756af97903815a27

here=$(cd "$(dirname "$0")" && pwd)
sdk=$here/../../sdk
cache=${XDG_CACHE_HOME:-$HOME/.cache}/footfall-sdk
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

box() { docker run --rm -i -u "$(id -u):$(id -g)" -e HOME=/tmp -e LANG=en_US.UTF-8 "$@"; }

contract() {
    local name=$1; shift
    SDK_DRIVER=$(node -e 'console.log(JSON.stringify(process.argv.slice(1)))' "$name" \
        docker run --rm -i --network host -u "$(id -u):$(id -g)" -e HOME=/tmp -e LANG=en_US.UTF-8 -v "$work/$name:/w:ro" -w /w "$@") \
        node --test --test-reporter=spec "$here/contract.mjs"
}

run_dart() {
    cp "$sdk/dart/lib/footfall.dart" "$here/driver.dart" "$work/dart/"
    box --network none -v "$work/dart:/w" -w /w "$DART" dart compile exe driver.dart -o driver
    contract dart "$DART" ./driver
}

run_kotlin() {
    local zip=$cache/kotlin-compiler-$KOTLIN.zip
    if [ ! -f "$zip" ]; then
        mkdir -p "$cache"
        curl -fsSL -o "$zip.part" "https://github.com/JetBrains/kotlin/releases/download/v$KOTLIN/kotlin-compiler-$KOTLIN.zip"
        mv "$zip.part" "$zip"
    fi
    echo "$KOTLIN_SHA  $zip" | sha256sum -c --quiet
    unzip -q "$zip" -d "$work/kotlin"
    cp "$sdk/kotlin/src/main/kotlin/app/footfall/Footfall.kt" "$here/Driver.java" "$work/kotlin/"
    box --network none -v "$work/kotlin:/w" -w /w "$JAVA" sh -c \
        'kotlinc/bin/kotlinc -jvm-target 11 Footfall.kt -d out && javac -cp out:kotlinc/lib/kotlin-stdlib.jar -d out Driver.java'
    contract kotlin "$JAVA" java -cp out:kotlinc/lib/kotlin-stdlib.jar Driver
}

run_swift() {
    cp -r "$sdk/swift" "$work/swift/sdk"
    mkdir -p "$work/swift/Sources/driver"
    cp "$here/driver.swift" "$work/swift/Sources/driver/main.swift"
    cat > "$work/swift/Package.swift" <<'P'
// swift-tools-version:5.9
import PackageDescription

let package = Package(name: "driver", dependencies: [.package(name: "FootfallApp", path: "sdk")],
    targets: [.executableTarget(name: "driver", dependencies: ["FootfallApp"])])
P
    box --network none -v "$work/swift:/w" -w /w "$SWIFT" swift build --disable-sandbox
    contract swift "$SWIFT" .build/debug/driver
}

[ $# -gt 0 ] || set -- dart kotlin swift
pids=()
for name in "$@"; do
    mkdir "$work/$name"
    (set -e; "run_$name") > "$work/$name.log" 2>&1 &
    pids+=($!)
done
failed=0
i=0
for name in "$@"; do
    code=0
    wait "${pids[$i]}" || code=$?
    i=$((i + 1))
    echo "== $name: exit $code"
    cat "$work/$name.log"
    [ "$code" = 0 ] || failed=1
done
exit $failed
