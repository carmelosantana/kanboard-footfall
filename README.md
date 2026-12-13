<img src="Assets/img/footfall-logo.svg" alt="" width="64" height="64" align="left">

# Footfall

Website analytics for each Kanboard project, without cookies. Add a site to a project, paste one script tag,
and every project member sees visitors, page views, pages, sources, devices, browsers, countries and named
events on the project's **Analytics** page. The numbers stay on your Kanboard server.

## Install

Extract the Footfall folder into `plugins/Footfall` on Kanboard 1.2.47 or later with PHP 8.4 or later. Open
Kanboard once to create the tables (SQLite, MariaDB or PostgreSQL). Set **Application URL** in Settings →
Application settings: the script tag is built from it. Harbor 2.6 or later is optional and adds the kit styling.
Foreman 1.0 or later is optional and runs the housekeeping on schedule.

## Track a site

1. Open a project, then **Analytics** in the project menu. A project manager adds a site with a name and its
   domain (`example.com`; `www.example.com` counts as the same site).
2. Copy the tag from **Setup** and paste it before `</head>` on that site:

   ```html
   <script defer src="https://kanboard.example/plugins/Footfall/Assets/js/footfall.js" data-site="…" referrerpolicy="strict-origin"></script>
   ```

3. Load any page of the site. The status changes from **No data yet** to **Receiving**.

Named events are counts only: call `footfall('signup')` from your own script, or add
`data-footfall-event="signup"` to a link or button. Names are up to 64 letters, digits, spaces and `. _ : -`.

To leave your own visits out, run `localStorage.footfallIgnore = '1'` in the browser console on your site.

## What the page shows

Pick a site and a range (24 hours, 7, 30 or 90 days). Visitors are counted per day and added up over the
range. A visit with one page view is a bounce. Visit time is the span between the first and last hit of a
visit. Days are UTC. Each table lists the top ten; over longer ranges the lists are added up from each day's
top 200 and are approximate beyond that.

Project members can view. Project managers can add, rename, pause and remove sites. Removing a site deletes
its data. Kanboard administrators can open any project's page, as everywhere in Kanboard.

## Countries

Countries are off until an administrator opens **Settings → Footfall** and picks a source:

| Source | What happens | Licence |
| --- | --- | --- |
| DB-IP Country Lite (default) | Kanboard downloads about 4 MB from `download.db-ip.com`, checks it and installs it; a daily check replaces it when a new monthly build appears | CC BY 4.0; Footfall shows "IP Geolocation by DB-IP" beside country tables |
| sapics user-country | Downloads about 8 MB from the project's GitHub release and checks its published SHA-256 | Public domain (PDDL) |
| CDN country header | Reads `CF-IPCountry` or `CloudFront-Viewer-Country`. Only safe when the server accepts traffic solely through that CDN, since anyone else can send the header | — |
| Off | No country is recorded | — |

The install runs in five visible steps (pre-checks, download, decompress, verify, activate) and resumes where
it stopped. You can leave the page. A new file replaces the old one only after it passes its checks; **Roll
back** returns to the previous file and the daily check then leaves that release alone. The lookup happens on
your server: a visitor's address is never sent to the database provider. These downloads, started by an
administrator or the daily check, are the only outbound requests Footfall makes. The download needs PHP's curl
extension. The database lives under Kanboard's `data/footfall/geo`; Kanboard's data folder must not be served
by the web server, as Kanboard itself requires. One Kanboard host is assumed.

## Privacy

- No cookies and no browser storage are used for tracking. The collect endpoint never sets a cookie and leaves
  Kanboard's own sessions untouched.
- The tracker sends the page's host and path, the referring site's host, a `utm_source` value and, for events,
  the event name. Query strings, fragments and full referrer URLs never leave the browser.
- A visitor is a hash of a random daily salt, the site, the IP address and the user agent. The IP address and
  the user agent are not stored. Salts are deleted when the day ends, so a visitor cannot be followed from one
  day to the next.
- Browsers sending Do Not Track or Global Privacy Control are not counted. Known bots are not counted.
- Country is two letters, looked up in memory.

Whether you need consent or a notice for this depends on your jurisdiction and is your call; Footfall does not
round or hide small counts. Outside Footfall, your web server's access log and your backups follow their own
rules. If Kanboard sits behind a proxy, set Kanboard's `TRUSTED_PROXY_HEADERS` so visitors are told apart by
their own address, and only when every request really comes through that proxy.

## Limits

The public id in the tag is visible in your page source, and nothing proves a hit came from a real browser:
someone can send made-up hits for your site. Footfall bounds the damage, not the truth: 600 stored hits per
site per minute and 60 per visitor per minute (counted without a lock, so a burst can overshoot slightly),
request bodies up to 2 KB, and anything from another domain dropped. PHP and your proxy bound the request
before Footfall sees it (`post_max_size`, a proxy body limit). It suits personal and small-business sites; a
high-traffic property needs a dedicated analytics service.

Raw hits are kept 30 days, then only daily totals remain. Without Foreman the housekeeping runs briefly when
someone opens an Analytics page, or from cron: `php cli footfall:maintain`.

## Data for agents

| JSON-RPC method | Parameters | Returns | Excludes |
| --- | --- | --- | --- |
| `getFootfallSites` | `project_id` | Sites: `id`, `project_id`, `name`, `domain`, `enabled`, `public_id` | Other projects' sites |
| `getFootfallStats` | `site_id`, `range` (`24h`, `7d`, `30d`, `90d`; default `7d`) | `site`, `range`, `totals` (`visitors`, `views`, `bounce_rate`, `visit_seconds`), `series` of `label`, `views`, `visitors` | Visitor hashes, salts, dropped-hit tallies |
| `getFootfallTop` | `site_id`, `range`, `dimension` (`path`, `source`, `device`, `browser`, `country`, `event`; default `path`) | `site`, `range`, `dimension`, `rows` of `label`, `views`, `visitors` (top ten) | The same, and country database state |

Use a personal API token. The caller needs access to the site's project, as Kanboard grants it. The
application token is refused. An unknown id, another project's id and a malformed id all get the same refusal.
There are no write methods.

## Storage

Tables `footfall_sites`, `footfall_events`, `footfall_daily`, `footfall_salts`, `footfall_drops` and
`footfall_state`. Deleting a project deletes its sites and their data. Removing the plugin files leaves the
tables and the `data/footfall` folder in place.
