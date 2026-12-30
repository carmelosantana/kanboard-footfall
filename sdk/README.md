# Footfall app SDKs

Count screens and events in your own apps without an identifier that outlives the day. Every SDK follows the same rules:

- Events wait in memory only and go out in batches, every 10 seconds or when 25 are waiting. The queue keeps the newest 500.
- A batch holds at most 25 events and stays under 16 KB, the most Footfall reads in one request.
- An event keeps up to 30 props, and 15 KB of them together. Text longer than 500 characters is cut.
- Nothing is stored on the device. There is no device ID or advertising ID, so a person counts once per day they use the app. Footfall reports no monthly active users.
- A `202` reply sends the batch. `429`, a `5xx` or a network error keeps it for the next try, after 10 seconds and then
  twice as long each time, up to 5 minutes. Any other `4xx` drops it.
- Starting again begins with an empty queue.

Make an app site in Kanboard (Analytics, Add a site, "An app"). Its Setup panel shows the endpoint and the app key. The key ships inside your app, so treat it as public. If builds you no longer trust keep sending, rotate it in the site settings.

| SDK | Folder | Runtimes | Start |
|---|---|---|---|
| JavaScript | `js/footfall-app.mjs` | React Native, Electron, Tauri, anything with `fetch` | `Footfall.start({ endpoint, appKey, appVersion, os, model })` |
| Swift | `swift/` (Swift package, with a privacy manifest) | iOS, iPadOS, macOS, tvOS, watchOS | `Footfall.start(endpoint:appKey:)` |
| Kotlin | `kotlin/src/main/kotlin/app/footfall/Footfall.kt` | Android, JVM | `Footfall.start(endpoint, appKey, BuildConfig.VERSION_NAME, "Android", Build.VERSION.RELEASE, Build.MODEL, BuildConfig.DEBUG)` |
| Dart | `dart/lib/footfall.dart` | Flutter on iOS, Android and desktop (`dart:io`, not the web) | `Footfall.start(endpoint: ..., appKey: ..., debug: kDebugMode)` |

Then, in every SDK:

```
Footfall.screen('/home')
Footfall.event('purchase', { plan: 'pro', revenue: 9.5 })
```

A `revenue` prop (with an optional `currency`) shows up as revenue in Outcomes. Debug builds are marked, so you can split them out on the dashboard.

## The wire format

`POST <kanboard>/footfall/api/app` with an `App-Key` header and a JSON body:

```json
{
  "system": { "appVersion": "2.3.0", "os": "iOS", "osVersion": "18.2", "model": "iPhone16,2", "locale": "de-AT", "debug": false },
  "events": [
    { "type": "screen", "name": "/home", "ts": 1797116400123 },
    { "type": "event", "name": "purchase", "screen": "/cart", "props": { "plan": "pro" }, "ts": 1797116400456 }
  ]
}
```

`ts` is in milliseconds. Footfall clamps it to the last hour and never to the future. The reply is `202 {"accepted": n, "rejected": m}`.

A request holds 1 to 25 events and at most 16,384 bytes. A larger body gets a `413` and nothing in it is counted.

## Testing

The JavaScript SDK has tests in `Test/js/app-sdk.test.mjs` (`node --test Test/js/*.mjs`). The Dart, Kotlin and Swift SDKs are checked by `Test/sdk/run.sh`, which needs Docker and Node: it builds each one in its own toolchain image and holds it to one shared contract (`Test/sdk/contract.mjs`) against a local server. Name one or more to run only those: `Test/sdk/run.sh swift`.

Swift is built on Linux there, so the few lines only Apple platforms compile (the device model, the send when the app moves to the background) are not covered.

MIT licence.
