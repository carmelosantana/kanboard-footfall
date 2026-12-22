# Footfall 1.1: Umami compatibility, heatmaps, replay and apps

Agreed feature list from a three-vendor swarm ask on 2026-12-21:
- Codex `gpt-6.1-terra` at medium effort.
- Claude Personal `claude-opus-5-5` at medium effort.
- Antigravity `gemini-helium` at medium effort.

Input was the research report `reports/Footfall Umami parity features.md` in the suite workspace, plus this repo at
`fb1bc22`. "3/3" means all three panelists put the row in that bucket. Where they split, the decision and the minority
view are recorded.

Compatibility target: **protocol compatibility, with privacy enforced at the boundary**. Footfall accepts Umami's wire
format, strips it on ingest, and answers Umami's read API with honestly labelled metrics. It declines Umami's identity
features. Visitor totals will differ from Umami's (daily salt against monthly), and the dashboard says so.

## Build now

| ID | Feature | Agreement |
|---|---|---|
| **Ingest** | | |
| I1 | `/api/send` and `/api/batch`: CORS preflight, JSON `{cache, sessionId, visitId}` with fresh random values (never `disabled`), 16 KB cap, batch capped | 3/3 |
| I2 | UUID alias per site, matched by Umami's `website` field | 3/3 |
| I3 | Strip on ingest: path only, 5 UTMs, click IDs reduced to a `paid` channel flag, referrer host only, title dropped, screen bucketed into a band, primary language subtag. Client `ip`, `userAgent`, `timestamp` ignored | 3/3 |
| I4 | Accept and ignore unknown types and fields. `identify`, `salt` and `error` get `200` and are discarded. Bots get `{"beep":"boop"}`, an unknown site gets `400` | 3/3 (`error` is discarded on a 2/3 vote; Codex wanted it stored, off by default) |
| I5 | `performance` type stored as web vitals | 3/3 |
| I6 | Umami `recorder.js` stub: `/recorder` answers `{enabled:false}` and `/api/record` is refused | 3/3 |
| **Tracker** | | |
| T1 | `data-website-id`, `data-umami-event` and `data-umami-event-*`, a `window.umami.track(name, data)` shim, `footfall(name, props)` | 3/3 |
| T2 | `replaceState` with a 300 ms debounce, `data-auto-pageview="false"`, manual page view, `data-exclude` paths, `before-send` hook | 3/3 |
| **Data** | | |
| D1 | 30-minute visit id scoped to the day: visits, bounces (one view and no event), total time, entry and exit pages, views per visit | 3/3 (the critical path) |
| D2 | Event properties: Umami's 5 types, at most 30 pairs, strings truncated to 500 characters, top-200 daily rollup. `tag` dimension. Revenue from `revenue`/`currency` | 3/3 |
| D3 | OS, screen band, language, five `utm_*` split out of `source`, hostname, channel grouping with an AI bucket | 3/3 |
| D4 | Hourly rollup, schema v2 on all three databases (`dim` widened), bounded indexes | 3/3 |
| D5 | Page titles, off by default | 3/3 |
| **Dashboard** | | |
| U1 | Custom ranges, compare with the previous period and the same period last year, range keyboard shortcuts | 3/3 |
| U2 | Click-to-filter pills kept in the URL. Cross-dimension filters work inside the 30-day raw window | 3/3 |
| U3 | Metric cards with deltas and definition tooltips; clicking a card sets the chart metric | 3/3 |
| U4 | Tabbed cards (pages/entry/exit, sources/channels/UTM, environment), bars inside rows, a sortable expanded view | 3/3 |
| U5 | Realtime: current-visitors pill (5 minutes) and a 30-minute live view | 3/3 |
| U6 | Goals and within-visit funnels, a day × hour grid, annotations | 3/3 |
| U7 | Events and property explorer, web-vitals p75 view, CSV export, path and country exclusions | 3/3 |
| U8 | Revocable read-only share links, off by default | 3/3 |
| U9 | Weekly email report, off by default | 2/3 (Claude declined it) |
| **Read API** | | |
| A1 | `umami_` Bearer keys per Kanboard user, hashed at rest, checked against project viewer access | 3/3 |
| A2 | `/api/websites`, `/:id`, `/stats` (comparison always present), `/pageviews`, `/metrics` (`y` = visitors, limit 500), `/active`, `/realtime`, `/metrics/expanded`, and the filter prefixes | 3/3 |
| A3 | MCP `footfall_stats` gains compare and filters | 1/3 (Claude); kept because it is small and keeps `mcp-tools.json` in step |
| **Heatmaps** | | |
| H1 | Element-anchored click capture: short selector, offset 0–1000, rage flag. Scroll band sent on `pagehide` | 3/3 |
| H2 | Pre-binned counter tables, no visitor hash, k ≥ 5 before display, same retention | 3/3 |
| H3 | Top-elements table and scroll-reach chart | 3/3 |
| H4 | Token-launched overlay on the customer's own page (HMAC token, canvas, no iframe) | 3/3 |
| **Replay** | | |
| R1 | `footfall.replay.start()`/`stop()` behind the site's consent manager. `stop()` deletes the recording | 3/3, off by default |
| R2 | Vendored rrweb record (MIT), lazy-loaded. M0 mask-all; media, canvas, SVG and iframes blocked; sampling | 3/3, off by default |
| R3 | Signed recording token, chunks of 48 KiB or less, caps per recording, site and day, free-disk guard, kill switch | 3/3, off by default |
| R4 | Sandboxed player with a strict CSP, project managers only, a view audit log, retention of 90 days or less | 3/3, off by default |
| **Apps** | | |
| P1 | Site `kind` (`web`/`app`), a public app key, pause and rotate | 3/3 |
| P2 | Batch endpoint: 25 events, timestamps clamped, field caps, per-IP limit, 4xx means drop and 429/5xx means retry | 3/3 |
| P3 | Synthetic User-Agent from system props, `Footfall-` UA prefix, the web bot regex skipped | 3/3 |
| P4 | App dashboard: screens, versions, OS, models, debug split, a "no MAU" label | 3/3 |
| P5 | MIT SDKs with memory-only queues: JS (React Native, Electron, Tauri), Swift (privacy manifest), Kotlin, Dart | 2/3 for Dart (Claude: the community Umami Flutter SDK works through I1) |

## Decisions where the panel split

- **Heatmap default.** Codex wanted heatmaps off by default; Claude and Gemini wanted them on. Decision: a per-site
  toggle, **off** for sites that already exist and on the owner's choice for new ones. Sites already running 1.0.0
  should not start sending clicks without someone acting.
- **Region and city.** Codex and Gemini: build, off by default. Claude: decline. Decision: **deferred**. Footfall's
  installer supports only country databases, and a city database is a separate 100 MB-class download with
  singling-out risk. Recorded here so it can come back.

## Declined (3/3)

- `identify`, distinct ids and session stitching. Session profiles, retention, cohorts, cross-day journeys and
  attribution, MAU.
- Stored click-ID values and raw IP or User-Agent. Arbitrary query strings. Link and pixel tracking, email-open pixels.
- `POST /api/auth/login` and the legacy `/api/reports/*` calls. Claims of identical visitor totals.
- Movement maps, dead clicks, raw coordinate maps and heat drawn over replay snapshots.
- A world map (asset weight; a flagged country list stays).

## Fix first (raised by the panel)

1. `footfall_daily.dim` is `VARCHAR(8)` on every database: widen it in schema v2.
2. `source` mixes `utm:` campaigns and referrer hosts: split it.
3. A bad event name drops the whole hit (`Model/Ingest.php`): clean the name instead.
4. A visit is assumed to be one (day, visitor) pair in `Model/Stats.php`: add the visit id.
5. The 24-hour series runs one correlated query per hour: replace it with one grouped query.
6. Two `COUNT(*)` rate checks run for every hit: batch and heat ingest must not multiply them.
7. `footfall_drops` has no cascade: orphaned rows stay until maintenance runs.
8. Visits split at UTC midnight, because the salt rotates then: document it.
