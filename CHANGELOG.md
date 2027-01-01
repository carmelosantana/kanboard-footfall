# Changelog

## 1.2.2 — 2027-01-01

- "Open on page", opened while logged out, reaches the site after the login with Kanboard 1.2.61 too. That version's pages
  let a form lead only to Kanboard itself, so a browser stopped there.
- Session replay stops on an excluded page that a site opens without loading it anew, and goes on after it. Before, the
  recording ran on there, with its texts masked as everywhere. Paths in `data-exclude` are no longer recorded either.
- `footfall.replay.stop()` deletes every recording of the visit. Before, one that had ended because it was full or an
  upload failed stayed until it was 30 days old. A deletion that fails is tried again, also on the next page.

## 1.2.1 — 2026-12-30

- App SDKs: a batch no longer grows past the 16 KB Footfall accepts. Before, 25 events with long texts could go over it,
  got a `413`, and the SDK dropped all 25. Now they go out in several requests. An event whose props are too large by
  themselves keeps those that fit.
- App SDKs for Swift, Kotlin and Dart: after a `429`, a `5xx` or a network error they wait for the timer and back off,
  like the JavaScript one, instead of trying again on every event. Starting again begins with an empty queue. Props
  that cannot be sent no longer use up the 30 kept.
- Swift: a prop that is not a finite number no longer drops its whole batch, `flush()` sends everything queued, and
  events are no longer lost when the queue is full while a batch is on its way.
- Kotlin: Java no longer resends a batch by itself when the connection drops, which could count it twice. Dart:
  requests time out, and the language is read correctly on Linux.
- On PostgreSQL, a site's settings no longer say a share link is active when nobody has made one.
- Filtered dashboard pages are faster on PostgreSQL and MariaDB: a page copies its matching hits once and reads the
  copy. Outcomes with funnels takes its visit count from the daily totals.
- Web vitals on a filtered page come from the daily totals, like on an unfiltered one, and the page says that filters
  do not apply to them. Before, a filter changed the figure slightly without narrowing it.

## 1.2.0 — 2026-12-23

- Footfall now requires Harbor 2.10.0 or later. The trend chart, badges, sparklines, share bars and page layout come
  from Harbor's dash kit, which began as Footfall's own, so the two no longer carry separate copies. Counting visits is
  unchanged.
- The CSV link under the trend chart no longer touches the edge of its card.
- On a phone, the list of session replays scrolls inside its card instead of widening the page.

## 1.1.0 — 2026-12-22

- Umami compatibility: Footfall answers Umami's `/api/send` and `/api/batch`, so Umami's own tracker works against
  it, and the Footfall tag reads `data-website-id`, `data-umami-event` and `umami.track()`. What arrives is cut down
  to what Footfall keeps; `identify` and client-sent IP addresses, user agents and timestamps are discarded.
- An Umami-compatible read API (`/api/websites`, `/stats`, `/pageviews`, `/metrics`, `/active`, `/realtime` and
  more) with per-user API keys, stored hashed, or a site's share token.
- Visits: a 30-minute visit within the day, with bounces, time per visit, entry and exit pages and views per visit.
- New dimensions: operating system, screen band, language, hostname, channel (with an AI bucket), the five `utm_*`
  values, tags and, if turned on, page titles. Event properties, revenue and web vitals.
- A rebuilt Analytics page: a Brief that leads with what changed, then chapters; custom ranges; comparison with the
  previous period or last year; click-to-filter kept in the address; goals, funnels, notes, a day-by-hour grid, a
  live view and CSV downloads.
- **Analytics** on the Kanboard dashboard shows every site you can open, across projects, with a site picker.
- Read-only share links per site, and a weekly email to project managers, both off by default.
- Heatmaps per site, off by default: clicks per element and scroll depth, kept as counters only, shown from five
  different people, and drawn over the live page from a signed 30-minute link.
- Session replay per site, off by default: records only after the site calls `footfall.replay.start()` on consent,
  masks all text and inputs, strips query strings from addresses, and plays back to project managers in a sandboxed player with a view log. Vendors
  rrweb 2.4.1 (MIT). Recordings are deleted after 30 days; an administrator switch turns it off everywhere.
- App analytics: app sites with a public key, a batch endpoint and MIT SDKs for JavaScript (React Native, Electron,
  Tauri), Swift, Kotlin and Dart that keep nothing on the device.
- Ignore chosen paths or countries per site.
- The MCP tool `footfall_stats` can compare periods and filter.
- Faster ingest and heatmap writes: one transaction and far fewer queries per batch.
- Faster reads: rolled days are never re-read from raw hits, a filtered window is read once per page, the
  all-sites page reads every site together, and top lists over JSON-RPC and MCP read all days at once.
- The rail and realtime views work on PostgreSQL.

## 1.0.0 — 2026-12-19

- Per-project website analytics from one script tag: visitors, page views, bounce rate and visit time, with
  pages, sources, devices, browsers, countries and named events over 24 hours, 7, 30 or 90 days.
- No cookies; IP addresses and user agents are never stored; Do Not Track and Global Privacy Control are honoured.
- The page says whether hits are arriving, when the last one came, and how many were not counted and why.
- Country lookup from a database an administrator installs from Settings, with visible progress, resume,
  verification, roll back and a daily update check (DB-IP Country Lite or sapics user-country), or from a CDN
  header.
- MCP tools with McpServer 0.7: agents can add, change, pause and remove sites, get the script tag, see why nothing
  arrives and read the figures. Administrators can set up the country lookup.
- Read the figures through JSON-RPC with a personal token.
