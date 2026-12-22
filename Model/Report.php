<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use PDO;
use PDOStatement;

/**
 * Reads for the dashboard and the Umami API. Without filters, each UTC day is read from its rollup once rolled
 * and from raw hits before that. With filters every day is read raw, which covers the 30-day raw window only
 * (partial() says so). Visitors are distinct per UTC day and added up over the range.
 */
final class Report extends Base
{
    public const DIMS = ['path', 'entry', 'exit', 'source', 'channel', 'utm_source', 'utm_medium', 'utm_campaign',
        'utm_content', 'utm_term', 'hostname', 'device', 'browser', 'os', 'screen', 'lang', 'country', 'tag', 'event',
        'title', 'app_version', 'model'];
    public const VITALS = ['lcp' => [2500, 4000], 'inp' => [200, 500], 'cls' => [0.1, 0.25], 'fcp' => [1800, 3000], 'ttfb' => [800, 1800]];
    public const PROP_SEP = "\x1f";
    private const DAY = 86400;
    /** Most runs of unrolled days a raw read lists as separate timestamp ranges. */
    private const RAW_RUNS = 16;
    private const VIEWS = 'SUM(CASE WHEN kind = 0 THEN 1 ELSE 0 END)';
    private const BLANK = ['source' => '(direct)', 'country' => '(unknown)'];
    private const KEEP_BLANK = ['source', 'country'];

    /** @var array<string, array<int, true>> */
    private array $rolledCache = [];
    /** Open within() calls; filtered windows are kept only while one is open. */
    private int $depth = 0;
    /** @var array<string, string> filtered window key => temporary table of its hits (SQLite: their ids) */
    private array $windows = [];
    private static int $tables = 0;

    /**
     * Runs one page's reads with each filtered window read once. A filter can match only by scanning every hit in
     * the window, and a page asks for the same window a dozen times or more; inside $read the first ask stores the
     * matching hits in a temporary table and every later read uses that instead. SQLite stores only the ids, which
     * it looks up faster. The tables are dropped when the outermost call returns, so nothing outlives the page and
     * no later write is missed.
     *
     * @template T
     * @param callable(): T $read
     * @return T
     */
    public function within(callable $read): mixed
    {
        $this->depth++;
        try {
            return $read();
        } finally {
            if (--$this->depth === 0) {
                $tables = $this->windows;
                $this->windows = [];
                foreach ($tables as $table) {
                    $this->db->getConnection()->exec((DB_DRIVER === 'mysql' ? 'DROP TEMPORARY TABLE ' : 'DROP TABLE ').$table);
                }
            }
        }
    }

    public function summary(Query $q): array
    {
        $total = ['views' => 0, 'visitors' => 0, 'visits' => 0, 'bounces' => 0, 'seconds' => 0, 'events' => 0];
        [$rolled, $raw] = $this->split($q);
        if ($rolled !== []) {
            $in = $this->in($rolled);
            $row = $this->query("SELECT SUM(views) AS views, SUM(visitors) AS visitors, SUM(visits) AS visits,
                SUM(bounces) AS bounces, SUM(seconds) AS seconds FROM footfall_daily
                WHERE site_id = ? AND dim = 'total' AND day IN ($in)", [$q->siteId, ...$rolled])->fetch(PDO::FETCH_ASSOC);
            $events = $this->query("SELECT SUM(views) FROM footfall_daily WHERE site_id = ? AND dim = 'event' AND day IN ($in)",
                [$q->siteId, ...$rolled])->fetchColumn();
            foreach ($row as $key => $value) {
                $total[$key] += (int) $value;
            }
            $total['events'] += (int) $events;
        }
        if ($raw !== null) {
            foreach ($this->rawTotals($q->siteId, ...$raw) as $key => $value) {
                $total[$key] += $value;
            }
        }
        return $total + self::derived($total);
    }

    /**
     * summary() and series() for many sites over one window, in a fixed number of reads whatever the number of
     * sites: the rollups of every site at once, then raw hits for each group of sites whose unrolled days match.
     * Without filters only; with them, or for windows that differ, each site is read on its own.
     *
     * @param list<Query> $queries one per site, all over the same window
     * @return array<int, array{totals: array, series: array}> by site id
     */
    public function many(array $queries): array
    {
        if ($queries === []) {
            return [];
        }
        $first = $queries[0];
        foreach ($queries as $q) {
            if ($q->filters !== [] || $q->start !== $first->start || $q->end !== $first->end || $q->unit !== $first->unit || $q->range !== $first->range) {
                return array_combine(array_map(static fn (Query $q): int => $q->siteId, $queries),
                    array_map(fn (Query $q): array => ['totals' => $this->summary($q), 'series' => $this->series($q)], $queries));
            }
        }
        $hourly = $first->unit === 'hour';
        $ids = array_map(static fn (Query $q): int => $q->siteId, $queries);
        $zero = ['views' => 0, 'visitors' => 0, 'visits' => 0, 'bounces' => 0, 'seconds' => 0, 'events' => 0];
        $empty = [];
        foreach ($hourly ? $first->hourStarts() : $first->dayStarts() as $ts) {
            $empty[$ts] = ['label' => gmdate($hourly ? 'H:00' : 'Y-m-d', $ts), 'ts' => $ts, 'views' => 0, 'visitors' => 0, 'visits' => 0];
        }
        if ($hourly && count($empty) > 24) {
            foreach ($empty as $ts => $bucket) {
                $empty[$ts]['label'] = gmdate('m-d H:00', $ts);
            }
        }
        $totals = array_fill_keys($ids, $zero);
        $buckets = array_fill_keys($ids, $empty);
        $add = static function (int $site, int $ts, array $row) use (&$buckets): void {
            if (isset($buckets[$site][$ts])) {
                foreach (['views', 'visitors', 'visits'] as $key) {
                    $buckets[$site][$ts][$key] += (int) ($row[$key] ?? 0);
                }
            }
        };

        // Rolled days: the 24-hour view reads raw hits only, as split() does.
        $rolled = array_fill_keys($ids, []);
        if ($first->range !== '24h') {
            $days = array_map(static fn (int $ts): int => (int) gmdate('Ymd', $ts), $first->dayStarts());
            $rows = $this->query("SELECT site_id, day, dim, views, visitors, visits, bounces, seconds FROM footfall_daily
                WHERE site_id IN (".$this->in($ids).") AND dim IN ('total', 'event') AND day IN (".$this->in($days).')', [...$ids, ...$days]);
            $events = [];
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $site = (int) $row['site_id'];
                if ($row['dim'] === 'event') {
                    $events[] = [$site, (int) $row['day'], (int) $row['views']];
                    continue;
                }
                $rolled[$site][(int) $row['day']] = true;
                foreach (['views', 'visitors', 'visits', 'bounces', 'seconds'] as $key) {
                    $totals[$site][$key] += (int) $row[$key];
                }
                if (!$hourly) {
                    $add($site, self::dayStart((int) $row['day']), $row);
                }
            }
            foreach ($events as [$site, $day, $views]) {
                if (isset($rolled[$site][$day])) {
                    $totals[$site]['events'] += $views;
                }
            }
            $withRolled = array_keys(array_filter($rolled));
            if ($hourly && $withRolled !== []) {
                $rows = $this->query('SELECT site_id, hour * 3600 AS ts, views, visitors, visits FROM footfall_hourly
                    WHERE site_id IN ('.$this->in($withRolled).') AND hour >= ? AND hour <= ?',
                    [...$withRolled, intdiv($first->start, 3600), intdiv($first->end, 3600)]);
                foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (isset($rolled[(int) $row['site_id']][(int) gmdate('Ymd', (int) $row['ts'])])) {
                        $add((int) $row['site_id'], (int) $row['ts'], $row);
                    }
                }
            }
        }

        // Raw hits: each site's unrolled window, all sites in one set of reads.
        $groups = [];
        foreach ($queries as $q) {
            $raw = $first->range === '24h' ? $this->rawWindow($q) : $this->unrolledWindow($q, $rolled[$q->siteId]);
            if ($raw !== null) {
                $key = $raw[0]."\0".json_encode($raw[1]);
                $groups[$key] ??= [$raw, []];
                $groups[$key][1][] = $q->siteId;
            }
        }
        $bucket = $hourly ? 'FLOOR(ts / 3600) * 3600' : 'day';
        if ($groups !== []) {
            $scopes = [];
            $args = [];
            foreach ($groups as [[$where, $params], $sites]) {
                $scopes[] = '(site_id IN ('.$this->in($sites).') AND '.$where.')';
                array_push($args, ...$sites, ...$params);
            }
            $scope = count($scopes) === 1 ? $scopes[0] : '('.implode(' OR ', $scopes).')';
            foreach ($this->query('SELECT site_id, COUNT(*) AS visits, SUM(views) AS views, SUM(CASE WHEN views = 1 AND events = 0 THEN 1 ELSE 0 END) AS bounces,
                    SUM(CASE WHEN views = 1 AND events = 0 THEN 0 ELSE span END) AS seconds
                FROM (SELECT site_id, '.self::VIEWS.' AS views, SUM(kind) AS events, MAX(ts) - MIN(ts) AS span
                    FROM footfall_events WHERE '.$scope.' GROUP BY site_id, day, visit HAVING '.self::VIEWS.' > 0) AS v
                GROUP BY site_id', $args)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                foreach (['visits', 'views', 'bounces', 'seconds'] as $key) {
                    $totals[(int) $row['site_id']][$key] += (int) $row[$key];
                }
            }
            foreach ($this->query('SELECT site_id, COUNT(*) AS n FROM footfall_events WHERE kind = 1 AND '.$scope.' GROUP BY site_id', $args)
                ->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $totals[(int) $row['site_id']]['events'] += (int) $row['n'];
            }
            foreach ($this->query("SELECT site_id, b, SUM(n) AS views, COUNT(*) AS visitors FROM (SELECT site_id, $bucket AS b, visitor, COUNT(*) AS n
                    FROM footfall_events WHERE kind = 0 AND $scope GROUP BY site_id, $bucket, visitor) AS t GROUP BY site_id, b", $args)
                ->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $add((int) $row['site_id'], $hourly ? (int) $row['b'] : self::dayStart((int) $row['b']), ['views' => $row['views'], 'visitors' => $row['visitors']]);
            }
            foreach ($this->query("SELECT site_id, COUNT(*) AS visitors FROM (SELECT site_id FROM footfall_events WHERE kind = 0 AND $scope
                    GROUP BY site_id, day, visitor) AS p GROUP BY site_id", $args)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $totals[(int) $row['site_id']]['visitors'] += (int) $row['visitors'];
            }
            foreach ($this->query("SELECT site_id, b, COUNT(*) AS visits FROM (SELECT site_id, $bucket AS b, visit FROM footfall_events
                    WHERE kind = 0 AND $scope GROUP BY site_id, $bucket, visit) AS t GROUP BY site_id, b", $args)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $add((int) $row['site_id'], $hourly ? (int) $row['b'] : self::dayStart((int) $row['b']), ['visits' => $row['visits']]);
            }
        }

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['totals' => $totals[$id] + self::derived($totals[$id]), 'series' => array_values($buckets[$id])];
        }
        return $out;
    }

    public static function derived(array $total): array
    {
        $engaged = $total['visits'] - $total['bounces'];
        return [
            'bounce_rate' => $total['visits'] === 0 ? 0 : (int) round(100 * $total['bounces'] / $total['visits']),
            'visit_seconds' => $engaged <= 0 ? 0 : (int) round($total['seconds'] / $engaged),
            'views_per_visit' => $total['visits'] === 0 ? 0 : round($total['views'] / $total['visits'], 2),
        ];
    }

    /** Raw totals for one window: views, visitors (per day), visits, bounces (one view, no event), engaged seconds, events. */
    public function rawTotals(int $siteId, string $where, array $params): array
    {
        $visits = $this->query('SELECT COUNT(*) AS visits, SUM(views) AS views, SUM(events) AS events,
                SUM(CASE WHEN views = 1 AND events = 0 THEN 1 ELSE 0 END) AS bounces,
                SUM(CASE WHEN views = 1 AND events = 0 THEN 0 ELSE span END) AS seconds
            FROM (SELECT '.self::VIEWS.' AS views, SUM(kind) AS events, MAX(ts) - MIN(ts) AS span
                FROM footfall_events WHERE site_id = ? AND '.$where.'
                GROUP BY day, visit HAVING '.self::VIEWS.' > 0) AS v', [$siteId, ...$params])->fetch(PDO::FETCH_ASSOC);
        $visitors = $this->query('SELECT COUNT(*) FROM (SELECT 1 AS one FROM footfall_events
            WHERE site_id = ? AND kind = 0 AND '.$where.' GROUP BY day, visitor) AS p', [$siteId, ...$params])->fetchColumn();
        $orphanEvents = $this->query('SELECT COUNT(*) FROM footfall_events WHERE site_id = ? AND kind = 1 AND '.$where,
            [$siteId, ...$params])->fetchColumn();
        return [
            'views' => (int) $visits['views'],
            'visitors' => (int) $visitors,
            'visits' => (int) $visits['visits'],
            'bounces' => (int) $visits['bounces'],
            'seconds' => (int) $visits['seconds'],
            // Events count whether or not their visit had a page view (apps, manual tracking).
            'events' => (int) $orphanEvents,
        ];
    }

    /** One row per day or hour: label, ts, views, visitors, visits. */
    public function series(Query $q): array
    {
        $hourly = $q->unit === 'hour';
        $buckets = [];
        foreach ($hourly ? $q->hourStarts() : $q->dayStarts() as $ts) {
            $buckets[$ts] = ['label' => gmdate($hourly ? 'H:00' : 'Y-m-d', $ts), 'ts' => $ts, 'views' => 0, 'visitors' => 0, 'visits' => 0];
        }
        if ($hourly && count($buckets) > 24) {
            foreach ($buckets as $ts => &$bucket) {
                $bucket['label'] = gmdate('m-d H:00', $ts);
            }
            unset($bucket);
        }
        $add = static function (int $ts, array $row) use (&$buckets): void {
            if (isset($buckets[$ts])) {
                foreach (['views', 'visitors', 'visits'] as $key) {
                    $buckets[$ts][$key] += (int) $row[$key];
                }
            }
        };

        [$rolled, $raw] = $this->split($q);
        if ($rolled !== []) {
            $in = $this->in($rolled);
            if ($hourly) {
                $rows = $this->query("SELECT hour * 3600 AS ts, views, visitors, visits FROM footfall_hourly
                    WHERE site_id = ? AND hour >= ? AND hour <= ?", [$q->siteId, intdiv($q->start, 3600), intdiv($q->end, 3600)]);
                $rolledDays = array_fill_keys($rolled, true);
                foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (isset($rolledDays[(int) gmdate('Ymd', (int) $row['ts'])])) {
                        $add((int) $row['ts'], $row);
                    }
                }
            } else {
                $rows = $this->query("SELECT day, views, visitors, visits FROM footfall_daily
                    WHERE site_id = ? AND dim = 'total' AND day IN ($in)", [$q->siteId, ...$rolled]);
                foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $add(self::dayStart((int) $row['day']), $row);
                }
            }
        }
        if ($raw !== null) {
            [$where, $params] = $raw;
            $bucket = $hourly ? 'FLOOR(ts / 3600) * 3600' : 'day';
            $views = $this->query("SELECT b, SUM(n) AS views, COUNT(*) AS visitors FROM (SELECT $bucket AS b, visitor, COUNT(*) AS n
                FROM footfall_events WHERE site_id = ? AND kind = 0 AND $where GROUP BY $bucket, visitor) AS t GROUP BY b",
                [$q->siteId, ...$params]);
            $visits = $this->query("SELECT b, COUNT(*) AS visits FROM (SELECT $bucket AS b, visit FROM footfall_events
                WHERE site_id = ? AND kind = 0 AND $where GROUP BY $bucket, visit) AS t GROUP BY b", [$q->siteId, ...$params]);
            $key = static fn (array $row): int => $hourly ? (int) $row['b'] : self::dayStart((int) $row['b']);
            foreach ($views->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $add($key($row), $row + ['visits' => 0]);
            }
            foreach ($visits->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $add($key($row), $row + ['views' => 0, 'visitors' => 0]);
            }
        }
        return array_values($buckets);
    }

    /** Ranked rows of label, views, visitors and visits, by visitors then views. Events rank by count. */
    public function top(Query $q, string $dim, int $limit = Limits::TOP_SHOWN): array
    {
        if (!in_array($dim, self::DIMS, true) || $limit <= 0) {
            return [];
        }
        $labels = [];
        $merge = static function (iterable $rows) use (&$labels): void {
            foreach ($rows as $row) {
                $label = (string) $row['label'];
                $labels[$label] ??= ['label' => $label, 'views' => 0, 'visitors' => 0, 'visits' => 0];
                foreach (['views', 'visitors', 'visits'] as $key) {
                    $labels[$label][$key] += (int) $row[$key];
                }
            }
        };

        [$rolled, $raw] = $this->split($q);
        if ($rolled !== []) {
            $merge($this->query('SELECT label, SUM(views) AS views, SUM(visitors) AS visitors, SUM(visits) AS visits
                FROM footfall_daily WHERE site_id = ? AND dim = ? AND label <> ? AND day IN ('.$this->in($rolled).')
                GROUP BY label', [$q->siteId, $dim, '(other)', ...$rolled])->fetchAll(PDO::FETCH_ASSOC));
        }
        if ($raw !== null) {
            $merge($this->rawBreakdown($q->siteId, $dim, $raw[0], $raw[1], max($limit, Limits::TOP_LABELS)));
        }

        $rows = array_values(array_filter($labels, static fn (array $row): bool => $row['label'] !== ''));
        usort($rows, static fn (array $a, array $b): int => ($b['visitors'] <=> $a['visitors'])
            ?: ($b['views'] <=> $a['views']) ?: strcmp($a['label'], $b['label']));
        if ($dim === 'event') {
            usort($rows, static fn (array $a, array $b): int => ($b['views'] <=> $a['views']) ?: strcmp($a['label'], $b['label']));
        }
        if ($dim === 'entry' || $dim === 'exit') {
            usort($rows, static fn (array $a, array $b): int => ($b['visits'] <=> $a['visits']) ?: strcmp($a['label'], $b['label']));
        }
        return array_slice($rows, 0, $limit);
    }

    /**
     * Raw rows for one dimension in one window, with blank labels mapped the way rollups store them.
     * Used by top() and by the daily rollup, so both count the same way.
     */
    public function rawBreakdown(int $siteId, string $dim, string $where, array $params, int $limit): array
    {
        if ($dim === 'entry' || $dim === 'exit') {
            return $this->entryExit($siteId, $dim, $where, $params, $limit);
        }
        $column = Query::FILTERS[$dim] ?? null;
        if ($column === null) {
            return [];
        }
        $kind = (int) ($dim === 'event');
        $rows = $this->query("SELECT label, SUM(n) AS views, COUNT(*) AS visitors, SUM(vi) AS visits
            FROM (SELECT $column AS label, day, visitor, COUNT(*) AS n, COUNT(DISTINCT visit) AS vi
                FROM footfall_events WHERE site_id = ? AND kind = ? AND $where GROUP BY $column, day, visitor) AS t
            GROUP BY label ORDER BY SUM(n) DESC, label ASC LIMIT ?", [$siteId, $kind, ...$params], $limit)->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            if ($row['label'] === '' && !in_array($dim, self::KEEP_BLANK, true)) {
                continue;
            }
            $row['label'] = $row['label'] === '' ? self::BLANK[$dim] : $row['label'];
            $out[] = $row;
        }
        return $out;
    }

    /**
     * First or last page view of each visit, counted in SQL so only the top labels leave the database.
     * Ties on the same second go to the earliest (entry) or latest (exit) row id. Each visit's hit is looked up from
     * the window's visits (a LEFT JOIN keeps that order: every visit has its own hit, so no row is ever missing);
     * joined the other way round, SQLite reads every hit the site has.
     */
    private function entryExit(int $siteId, string $dim, string $where, array $params, int $limit): array
    {
        $pick = $dim === 'entry' ? 'MIN' : 'MAX';
        $rows = $this->query("SELECT label, SUM(vi) AS views, COUNT(*) AS visitors, SUM(vi) AS visits FROM (
                SELECT p.path AS label, p.day, p.visitor, COUNT(*) AS vi FROM footfall_events p JOIN (
                    SELECT $pick(e.id) AS id FROM (
                        SELECT day, visit, $pick(ts) AS t FROM footfall_events
                        WHERE site_id = ? AND kind = 0 AND $where GROUP BY day, visit
                    ) f LEFT JOIN footfall_events e ON e.site_id = ? AND e.kind = 0 AND e.day = f.day AND e.visit = f.visit AND e.ts = f.t
                    GROUP BY f.day, f.visit
                ) g ON p.id = g.id
                GROUP BY p.path, p.day, p.visitor) t
            GROUP BY label ORDER BY SUM(vi) DESC, label ASC LIMIT ?", [$siteId, ...$params, $siteId], $limit)->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $row): array => [
            'label' => $row['label'], 'views' => (int) $row['views'], 'visitors' => (int) $row['visitors'], 'visits' => (int) $row['visits'],
        ], $rows);
    }

    /**
     * Which of $dims hold any labelled rows in the window, in the order given. One query per storage tier, so a
     * card can offer only the tabs that have something to show.
     */
    public function presentDims(Query $q, array $dims): array
    {
        $dims = array_values(array_filter($dims, static fn (string $dim): bool => in_array($dim, self::DIMS, true)));
        $have = [];
        [$rolled, $raw] = $this->split($q);
        if ($rolled !== [] && $dims !== []) {
            $rows = $this->query("SELECT DISTINCT dim FROM footfall_daily WHERE site_id = ? AND label <> '' AND label <> '(other)'
                AND dim IN (".$this->in($dims).') AND day IN ('.$this->in($rolled).')', [$q->siteId, ...$dims, ...$rolled]);
            $have = array_fill_keys($rows->fetchAll(PDO::FETCH_COLUMN), true);
        }
        $missing = array_values(array_filter($dims, static fn (string $dim): bool => !isset($have[$dim])));
        if ($raw !== null && $missing !== []) {
            $checks = [];
            foreach ($missing as $i => $dim) {
                $column = match ($dim) {
                    'entry', 'exit' => 'path',
                    default => Query::FILTERS[$dim],
                };
                $condition = match (true) {
                    $dim === 'event' => 'kind = 1',
                    in_array($dim, self::KEEP_BLANK, true) => 'kind = 0',
                    default => "kind = 0 AND $column <> ''",
                };
                $checks[] = "MAX(CASE WHEN $condition THEN 1 ELSE 0 END) AS d$i";
            }
            $row = $this->query('SELECT '.implode(', ', $checks).' FROM footfall_events WHERE site_id = ? AND '.$raw[0],
                [$q->siteId, ...$raw[1]])->fetch(PDO::FETCH_NUM);
            foreach ($missing as $i => $dim) {
                if ((int) ($row[$i] ?? 0) === 1) {
                    $have[$dim] = true;
                }
            }
        }
        return array_values(array_filter($dims, static fn (string $dim): bool => isset($have[$dim])));
    }

    /**
     * Visitors in the last 24 hours, in the 24 hours before, and per hour, for several sites at once.
     *
     * @return array<int, array{visitors: int, previous: int, spark: list<int>}>
     */
    public function rail(array $siteIds, int $now): array
    {
        $out = [];
        foreach ($siteIds as $id) {
            $out[(int) $id] = ['visitors' => 0, 'previous' => 0, 'spark' => array_fill(0, 24, 0)];
        }
        if ($out === []) {
            return [];
        }
        $ids = array_keys($out);
        $day = $now - self::DAY;
        $rows = $this->query('SELECT site_id, COUNT(DISTINCT CASE WHEN ts > ? THEN visitor END) AS cur,
                COUNT(DISTINCT CASE WHEN ts <= ? THEN visitor END) AS prev
            FROM footfall_events WHERE site_id IN ('.$this->in($ids).') AND kind = 0 AND ts > ? AND ts <= ? GROUP BY site_id',
            [$day, $day, ...$ids, $now - 2 * self::DAY, $now]);
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['site_id']]['visitors'] = (int) $row['cur'];
            $out[(int) $row['site_id']]['previous'] = (int) $row['prev'];
        }
        // Buckets group by their alias: PostgreSQL does not see two bound copies of the expression as the same one.
        $rows = $this->query('SELECT site_id, FLOOR((ts - ? - 1) / 3600) AS b, COUNT(DISTINCT visitor) AS n
            FROM footfall_events WHERE site_id IN ('.$this->in($ids).') AND kind = 0 AND ts > ? AND ts <= ?
            GROUP BY site_id, b', [$day, ...$ids, $day, $now]);
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $bucket = (int) $row['b'];
            if ($bucket >= 0 && $bucket < 24) {
                $out[(int) $row['site_id']]['spark'][$bucket] = (int) $row['n'];
            }
        }
        return $out;
    }

    /** Distinct visitors seen in the last five minutes. */
    public function active(int $siteId, int $now): int
    {
        return (int) $this->query('SELECT COUNT(DISTINCT visitor) FROM footfall_events WHERE site_id = ? AND ts > ? AND ts <= ?',
            [$siteId, $now - 300, $now])->fetchColumn();
    }

    /**
     * Umami's realtime shape for the last 30 minutes: views by path and referrer, visitors by country, the latest
     * events, a per-minute series and totals. Each map holds at most 20 entries.
     */
    public function live(int $siteId, int $now): array
    {
        $since = $now - 1800;
        $window = [$siteId, $since, $now];
        $map = function (string $sql, array $params): array {
            $out = [];
            foreach ($this->query($sql, $params)->fetchAll(PDO::FETCH_NUM) as [$label, $n]) {
                $out[(string) $label] = (int) $n;
            }
            return $out;
        };
        $urls = $map('SELECT path, COUNT(*) AS n FROM footfall_events WHERE site_id = ? AND ts > ? AND ts <= ? AND kind = 0
            GROUP BY path ORDER BY COUNT(*) DESC, path ASC LIMIT 20', $window);
        $referrers = $map("SELECT source, COUNT(*) AS n FROM footfall_events WHERE site_id = ? AND ts > ? AND ts <= ? AND kind = 0
            AND source <> '' GROUP BY source ORDER BY COUNT(*) DESC, source ASC LIMIT 20", $window);
        $countries = $map("SELECT country, COUNT(DISTINCT visitor) AS n FROM footfall_events WHERE site_id = ? AND ts > ? AND ts <= ?
            AND country <> '' GROUP BY country ORDER BY COUNT(DISTINCT visitor) DESC, country ASC LIMIT 20", $window);
        $totals = $this->query("SELECT SUM(CASE WHEN kind = 0 THEN 1 ELSE 0 END) AS views,
                COUNT(DISTINCT CASE WHEN kind = 0 THEN visitor END) AS visitors, SUM(kind) AS events,
                COUNT(DISTINCT CASE WHEN country <> '' THEN country END) AS countries
            FROM footfall_events WHERE site_id = ? AND ts > ? AND ts <= ?", $window)->fetch(PDO::FETCH_ASSOC);

        $series = ['views' => [], 'visitors' => []];
        $minutes = [];
        $rows = $this->query('SELECT FLOOR((ts - ? - 1) / 60) AS b, SUM(CASE WHEN kind = 0 THEN 1 ELSE 0 END) AS views,
                COUNT(DISTINCT CASE WHEN kind = 0 THEN visitor END) AS visitors
            FROM footfall_events WHERE site_id = ? AND ts > ? AND ts <= ? GROUP BY b',
            [$since, $siteId, $since, $now]);
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $minutes[(int) $row['b']] = $row;
        }
        for ($i = 0; $i < 30; ++$i) {
            $x = gmdate('Y-m-d H:i:00', $since + $i * 60);
            $series['views'][] = ['x' => $x, 'y' => (int) ($minutes[$i]['views'] ?? 0)];
            $series['visitors'][] = ['x' => $x, 'y' => (int) ($minutes[$i]['visitors'] ?? 0)];
        }

        $events = [];
        foreach ($this->realtime($siteId, $now)['recent'] as $row) {
            $events[] = ['createdAt' => gmdate('Y-m-d\TH:i:s\Z', $now - $row['ago']), 'eventType' => $row['kind'] === 'event' ? 2 : 1,
                'eventName' => $row['name'], 'urlPath' => $row['path'], 'country' => $row['country'], 'device' => $row['device']];
        }
        return [
            'countries' => $countries, 'urls' => $urls, 'referrers' => $referrers, 'events' => $events, 'series' => $series,
            'totals' => ['views' => (int) $totals['views'], 'visitors' => (int) $totals['visitors'],
                'events' => (int) $totals['events'], 'countries' => (int) $totals['countries']],
        ];
    }

    public function realtime(int $siteId, int $now): array
    {
        $active = $this->active($siteId, $now);
        $perMinute = array_fill(0, 30, 0);
        $buckets = $this->query('SELECT FLOOR((ts - ? - 1) / 60) AS b, COUNT(*) AS n FROM footfall_events
            WHERE site_id = ? AND ts > ? AND ts <= ? GROUP BY b',
            [$now - 1800, $siteId, $now - 1800, $now]);
        foreach ($buckets->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $index = (int) $row['b'];
            if ($index >= 0 && $index < 30) {
                $perMinute[$index] = (int) $row['n'];
            }
        }
        $recent = [];
        $rows = $this->query('SELECT ts, kind, name, path, country, device FROM footfall_events WHERE site_id = ? AND ts > ? AND ts <= ?
            ORDER BY ts DESC, id DESC LIMIT 20', [$siteId, $now - 1800, $now]);
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $recent[] = ['ago' => $now - (int) $row['ts'], 'kind' => (int) $row['kind'] === 1 ? 'event' : 'view', 'name' => $row['name'],
                'path' => $row['path'], 'country' => $row['country'], 'device' => $row['device']];
        }
        return ['active' => $active, 'per_minute' => $perMinute, 'recent' => $recent];
    }

    /** Page views by weekday (Sunday first) and UTC hour. */
    public function dayHour(Query $q): array
    {
        $cells = array_fill(0, 7, array_fill(0, 24, 0));
        $add = static function (int $ts, int $views) use (&$cells): void {
            $cells[(int) gmdate('w', $ts)][(int) gmdate('G', $ts)] += $views;
        };
        [$rolled, $raw] = $this->split($q);
        if ($rolled !== []) {
            $rolledDays = array_fill_keys($rolled, true);
            $rows = $this->query('SELECT hour * 3600 AS ts, views FROM footfall_hourly WHERE site_id = ? AND hour >= ? AND hour <= ?',
                [$q->siteId, intdiv($q->start, 3600), intdiv($q->end, 3600)]);
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (isset($rolledDays[(int) gmdate('Ymd', (int) $row['ts'])])) {
                    $add((int) $row['ts'], (int) $row['views']);
                }
            }
        }
        if ($raw !== null) {
            $rows = $this->query('SELECT FLOOR(ts / 3600) * 3600 AS b, COUNT(*) AS n FROM footfall_events
                WHERE site_id = ? AND kind = 0 AND '.$raw[0].' GROUP BY FLOOR(ts / 3600)', [$q->siteId, ...$raw[1]]);
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $add((int) $row['b'], (int) $row['n']);
            }
        }
        return ['rows' => ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'], 'cells' => $cells];
    }

    /**
     * Conversions and rate per goal. A caller that already has them passes summary($q)['visits'] and the site's
     * goals (rows with id, name, kind and pattern), so they are not read again.
     */
    public function goals(Query $q, ?int $visits = null, ?array $goals = null): array
    {
        $goals ??= $this->footfallGoals->forSite($q->siteId);
        if ($goals === []) {
            return [];
        }
        $visits ??= $this->summary($q)['visits'];
        [$rolled, $raw] = $this->split($q);
        $rolledCounts = [];
        if ($rolled !== []) {
            $rows = $this->query("SELECT label, SUM(views) AS n FROM footfall_daily WHERE site_id = ? AND dim = 'goal'
                AND day IN (".$this->in($rolled).') GROUP BY label', [$q->siteId, ...$rolled]);
            $rolledCounts = array_map('intval', $rows->fetchAll(PDO::FETCH_KEY_PAIR));
        }
        $out = [];
        foreach ($goals as $goal) {
            $conversions = $rolledCounts[(string) $goal['id']] ?? 0;
            if ($raw !== null) {
                $conversions += $this->goalConversions($q->siteId, $goal, $raw[0], $raw[1]);
            }
            $out[] = ['id' => (int) $goal['id'], 'name' => $goal['name'], 'kind' => $goal['kind'], 'pattern' => $goal['pattern'],
                'conversions' => $conversions, 'rate' => $visits === 0 ? 0.0 : round(100 * $conversions / $visits, 1)];
        }
        return $out;
    }

    public function goalConversions(int $siteId, array $goal, string $where, array $params): int
    {
        [$match, $value] = $this->footfallGoals->condition($goal);
        return (int) $this->query("SELECT COUNT(*) FROM (SELECT 1 AS one FROM footfall_events WHERE site_id = ? AND $where AND $match
            GROUP BY day, visit) AS g", [$siteId, ...$params, ...$value])->fetchColumn();
    }

    /**
     * Visits that reach each step in order within one visit. Steps are [kind, pattern] with kind path or event.
     * Raw hits only, so the funnel covers the last 30 days at most. $visits is funnelVisits($q) when the caller
     * already has it.
     */
    public function funnel(Query $q, array $steps, ?int $visits = null): array
    {
        $steps = array_slice(array_values($steps), 0, 5);
        [$where, $params] = $this->rawWindow($q);
        $conditions = [];
        $values = [];
        foreach ($steps as [$kind, $pattern]) {
            [$condition, $value] = $this->footfallGoals->condition(['kind' => $kind, 'pattern' => $pattern]);
            $conditions[] = "($condition)";
            array_push($values, ...$value);
        }
        $reached = array_fill(0, count($steps), 0);
        if ($steps !== []) {
            $matchers = array_map(fn (array $step): \Closure => $this->footfallGoals->matcher($step[0], $step[1]), $steps);
            $rows = $this->query('SELECT day, visit, kind, path, name FROM footfall_events WHERE site_id = ? AND '.$where.' AND ('
                .implode(' OR ', $conditions).') ORDER BY day, visit, ts, id', [$q->siteId, ...$params, ...$values]);
            $current = null;
            $step = 0;
            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                $visit = $row['day'].':'.$row['visit'];
                if ($visit !== $current) {
                    $current = $visit;
                    $step = 0;
                }
                if ($step < count($steps) && $matchers[$step]($row)) {
                    $reached[$step]++;
                    $step++;
                }
            }
            $rows->closeCursor();
        }
        $out = [];
        foreach ($steps as $index => [$kind, $pattern]) {
            $out[] = ['kind' => $kind, 'pattern' => $pattern, 'visits' => $reached[$index]];
        }
        return ['visits' => $visits ?? $this->funnelVisits($q), 'steps' => $out];
    }

    /** Visits with a page view in the window every funnel of this query reads. */
    public function funnelVisits(Query $q): int
    {
        [$rolled, $raw] = $this->split($q);
        $visits = 0;
        if ($rolled !== []) {
            // Totals outlive raw hits, and a funnel can only read raw hits: count from the first day that has any.
            $first = (int) $this->query('SELECT MIN(day) FROM footfall_events WHERE site_id = ?', [$q->siteId])->fetchColumn();
            $rolled = array_values(array_filter($rolled, static fn (int $day): bool => $first > 0 && $day >= $first));
            if ($rolled !== []) {
                $visits = (int) $this->query("SELECT SUM(visits) FROM footfall_daily WHERE site_id = ? AND dim = 'total'
                    AND day IN (".$this->in($rolled).')', [$q->siteId, ...$rolled])->fetchColumn();
            }
        }
        if ($raw !== null) {
            $visits += (int) $this->query('SELECT COUNT(*) FROM (SELECT 1 AS one FROM footfall_events WHERE site_id = ? AND kind = 0 AND '.$raw[0].'
                GROUP BY day, visit) AS v', [$q->siteId, ...$raw[1]])->fetchColumn();
        }
        return $visits;
    }

    /** Named events with their counts and, per property, the most common values. */
    public function events(Query $q, int $limit = 20): array
    {
        $events = $this->top($q, 'event', $limit);
        if ($events === []) {
            return [];
        }
        $props = [];
        [$rolled, $raw] = $this->split($q);
        if ($rolled !== []) {
            $rows = $this->query("SELECT label, SUM(views) AS n FROM footfall_daily WHERE site_id = ? AND dim = 'prop'
                AND day IN (".$this->in($rolled).') GROUP BY label', [$q->siteId, ...$rolled]);
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                [$name, $key, $value] = array_pad(explode(self::PROP_SEP, $row['label'], 3), 3, '');
                $props[$name][$key][$value] = ($props[$name][$key][$value] ?? 0) + (int) $row['n'];
            }
        }
        if ($raw !== null) {
            foreach ($this->rawProps($q->siteId, $raw[0], $raw[1]) as $row) {
                $props[$row['name']][$row['pkey']][$row['pvalue']] = ($props[$row['name']][$row['pkey']][$row['pvalue']] ?? 0) + (int) $row['n'];
            }
        }
        $out = [];
        foreach ($events as $event) {
            $breakdown = [];
            foreach ($props[$event['label']] ?? [] as $key => $values) {
                arsort($values);
                $breakdown[$key] = array_map(null, array_map('strval', array_keys(array_slice($values, 0, 5, true))), array_values(array_slice($values, 0, 5, true)));
            }
            ksort($breakdown);
            $out[] = ['name' => $event['label'], 'count' => $event['views'], 'visitors' => $event['visitors'], 'props' => $breakdown];
        }
        return $out;
    }

    /** Property counts in one raw window. Numbers are left out: revenue() sums them instead. */
    public function rawProps(int $siteId, string $where, array $params): array
    {
        $where = $this->qualify($where);
        return $this->query("SELECT e.name AS name, p.pkey AS pkey, p.pvalue AS pvalue, COUNT(*) AS n
            FROM footfall_props p JOIN footfall_events e ON e.id = p.event_id
            WHERE e.site_id = ? AND e.kind = 1 AND p.ptype <> ? AND $where GROUP BY e.name, p.pkey, p.pvalue
            ORDER BY COUNT(*) DESC LIMIT 2000", [$siteId, Normalize::PROP_NUMBER, ...$params])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, float> revenue by currency, for the ten currencies with the largest amounts */
    public function revenue(Query $q): array
    {
        $sums = [];
        [$rolled, $raw] = $this->split($q);
        if ($rolled !== []) {
            $rows = $this->query("SELECT label, SUM(value * 1.0) AS cents FROM footfall_daily WHERE site_id = ? AND dim = 'revenue'
                AND day IN (".$this->in($rolled).') GROUP BY label', [$q->siteId, ...$rolled]);
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $sums[$row['label']] = ($sums[$row['label']] ?? 0.0) + (float) $row['cents'];
            }
        }
        if ($raw !== null) {
            foreach ($this->rawRevenue($q->siteId, $raw[0], $raw[1]) as $currency => $cents) {
                $sums[$currency] = ($sums[$currency] ?? 0.0) + $cents;
            }
        }
        arsort($sums);
        $sums = array_slice($sums, 0, 10, true);
        ksort($sums);
        return array_map(static fn (float $cents): float => $cents / 100, $sums);
    }

    /** @return array<string, float> revenue in whole hundredths by three-letter currency, or '' when none was given */
    public function rawRevenue(int $siteId, string $where, array $params): array
    {
        $where = $this->qualify($where);
        $rows = $this->query("SELECT c.pvalue AS currency, SUM(r.pnum) AS total FROM footfall_props r
            JOIN footfall_events e ON e.id = r.event_id
            LEFT JOIN footfall_props c ON c.event_id = r.event_id AND c.pkey = 'currency'
            WHERE e.site_id = ? AND r.pkey = 'revenue' AND r.ptype = ? AND $where GROUP BY c.pvalue",
            [$siteId, Normalize::PROP_NUMBER, ...$params]);
        $out = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $currency = strtoupper((string) ($row['currency'] ?? ''));
            $currency = preg_match('/\A[A-Z]{3}\z/', $currency) === 1 ? $currency : '';
            $out[$currency] = ($out[$currency] ?? 0.0) + round(100 * (float) $row['total']);
        }
        return $out;
    }

    /** p75 and the good / needs-improvement / poor split per metric, for metrics with samples. */
    public function vitals(Query $q): array
    {
        // Samples are kept without a visitor's country, device or visit, so filters cannot apply to them.
        foreach (array_keys($q->filters) as $dim) {
            $q = $q->without($dim);
        }
        $out = [];
        [$rolled, $raw] = $this->split($q);
        foreach (self::VITALS as $metric => $thresholds) {
            $parts = [];
            if ($raw !== null) {
                $parts[] = $this->rawVital($q->siteId, $metric, $q->firstDay(), $q->lastDay(), $this->unrolledDays($q, $rolled));
            }
            if ($rolled !== []) {
                $row = $this->query("SELECT SUM(views) AS samples, SUM(visitors) AS good, SUM(bounces) AS ni, SUM(seconds) AS poor,
                    SUM(value * views) AS weighted FROM footfall_daily WHERE site_id = ? AND dim = 'vital' AND label = ?
                    AND day IN (".$this->in($rolled).')', [$q->siteId, $metric, ...$rolled])->fetch(PDO::FETCH_ASSOC);
                if ((int) $row['samples'] > 0) {
                    $parts[] = ['samples' => (int) $row['samples'], 'good' => (int) $row['good'], 'ni' => (int) $row['ni'],
                        'poor' => (int) $row['poor'], 'p75' => (float) $row['weighted'] / (int) $row['samples'] / 1000];
                }
            }
            $samples = array_sum(array_column($parts, 'samples'));
            if ($samples === 0) {
                continue;
            }
            $p75 = 0.0;
            foreach ($parts as $part) {
                $p75 += $part['p75'] * $part['samples'] / $samples;
            }
            $pct = static fn (string $key): int => (int) round(100 * array_sum(array_column($parts, $key)) / $samples);
            $out[$metric] = ['p75' => round($p75, $metric === 'cls' ? 3 : 0), 'samples' => $samples,
                'good' => $pct('good'), 'ni' => $pct('ni'), 'poor' => $pct('poor'), 'thresholds' => $thresholds];
        }
        return $out;
    }

    /** Samples, p75 and the threshold split of one metric over raw days (all of them when $days is null). */
    public function rawVital(int $siteId, string $metric, int $firstDay, int $lastDay, ?array $days): array
    {
        [$good, $poor] = self::VITALS[$metric];
        $where = 'site_id = ? AND metric = ? AND day >= ? AND day <= ?';
        $params = [$siteId, $metric, $firstDay, $lastDay];
        if ($days !== null) {
            if ($days === []) {
                return ['samples' => 0, 'good' => 0, 'ni' => 0, 'poor' => 0, 'p75' => 0.0];
            }
            $where .= ' AND day IN ('.$this->in($days).')';
            array_push($params, ...$days);
        }
        $row = $this->query("SELECT COUNT(*) AS samples, SUM(CASE WHEN value <= ? THEN 1 ELSE 0 END) AS good,
            SUM(CASE WHEN value > ? THEN 1 ELSE 0 END) AS poor FROM footfall_vitals WHERE $where", [$good, $poor, ...$params])->fetch(PDO::FETCH_ASSOC);
        $samples = (int) $row['samples'];
        if ($samples === 0) {
            return ['samples' => 0, 'good' => 0, 'ni' => 0, 'poor' => 0, 'p75' => 0.0];
        }
        $p75 = $this->query("SELECT value FROM footfall_vitals WHERE $where ORDER BY value LIMIT 1 OFFSET ".(int) floor(0.75 * ($samples - 1)), $params)->fetchColumn();
        return ['samples' => $samples, 'good' => (int) $row['good'], 'poor' => (int) $row['poor'],
            'ni' => $samples - (int) $row['good'] - (int) $row['poor'], 'p75' => (float) $p75];
    }

    /** Filters read raw hits, which are kept 30 days: an older start means the numbers cover less than the range. */
    public function partial(Query $q): bool
    {
        return $q->filters !== [] && $q->start < intdiv($q->now, self::DAY) * self::DAY - (Limits::RAW_DAYS - 1) * self::DAY;
    }

    public function hasRolled(int $siteId, int $day): bool
    {
        return isset($this->rolledDays($siteId, [$day])[$day]);
    }

    /**
     * [rolled days, raw window]. Without filters, rolled days come from rollups and the raw window covers the
     * other days only (null when there are none); the 24-hour view and every filtered query read raw hits only.
     *
     * @return array{int[], ?array{string, array}}
     */
    private function split(Query $q): array
    {
        if ($q->filters !== [] || $q->range === '24h') {
            return [[], $this->rawWindow($q)];
        }
        $rolled = $this->rolledDays($q->siteId, array_map(static fn (int $ts): int => (int) gmdate('Ymd', $ts), $q->dayStarts()));
        return [array_keys($rolled), $this->unrolledWindow($q, $rolled)];
    }

    /**
     * The window without its rolled days, as one timestamp range per run of unrolled days, so a read never scans
     * the raw hits of a day it takes from a rollup. A hit's day is always the UTC day of its timestamp.
     *
     * @param array<int, true> $rolled
     * @return ?array{string, array}
     */
    private function unrolledWindow(Query $q, array $rolled): ?array
    {
        $runs = [];
        $open = false;
        foreach ($q->dayStarts() as $ts) {
            if (isset($rolled[(int) gmdate('Ymd', $ts)])) {
                $open = false;
                continue;
            }
            $to = min($q->end, $ts + self::DAY - 1);
            if ($open) {
                $runs[count($runs) - 1][1] = $to;
            } else {
                $runs[] = [max($q->start, $ts), $to];
                $open = true;
            }
        }
        if ($runs === []) {
            return null;
        }
        if (count($runs) > self::RAW_RUNS) {
            // Too many gaps to list: one range from the first to the last unrolled day, minus the rolled days in it.
            [$from, $to] = [$runs[0][0], $runs[count($runs) - 1][1]];
            $between = array_values(array_filter(array_keys($rolled),
                static fn (int $day): bool => $day > (int) gmdate('Ymd', $from) && $day < (int) gmdate('Ymd', $to)));
            return ['ts >= ? AND ts <= ? AND day NOT IN ('.$this->in($between).')', [$from, $to, ...$between]];
        }
        $where = implode(' OR ', array_fill(0, count($runs), '(ts >= ? AND ts <= ?)'));
        return [count($runs) === 1 ? substr($where, 1, -1) : "($where)", array_merge(...$runs)];
    }

    /**
     * The whole window in raw hits, filters applied.
     *
     * @return array{string, array}
     */
    private function rawWindow(Query $q): array
    {
        $where = 'ts >= ? AND ts <= ?';
        $params = [$q->start, $q->end];
        foreach ($q->filters as $dim => $value) {
            if ($dim === 'event') {
                // Whole visits that fired the event, so their page views count too.
                $where .= ' AND visit IN (SELECT ev.visit FROM footfall_events ev WHERE ev.site_id = ? AND ev.ts >= ? AND ev.ts <= ? AND ev.kind = 1 AND ev.name = ?)';
                array_push($params, $q->siteId, $q->start, $q->end, $value);
            } else {
                $where .= ' AND '.Query::FILTERS[$dim].' = ?';
                $params[] = $value;
            }
        }
        if ($this->depth === 0 || $q->filters === []) {
            return [$where, $params];
        }
        $key = $q->siteId."\0".$where."\0".json_encode($params);
        if (!isset($this->windows[$key])) {
            $table = 'footfall_win_'.getmypid().'_'.++self::$tables;
            $columns = DB_DRIVER === 'sqlite' ? 'id' : implode(', ', ['id', 'site_id', 'ts', 'day', 'visitor', 'visit', 'kind', ...array_values(Query::FILTERS)]);
            // The empty SELECT gives the table the hits table's own types and collations.
            $this->db->getConnection()->exec('CREATE TEMPORARY TABLE '.$table.(DB_DRIVER === 'sqlite'
                ? ' (id BIGINT NOT NULL PRIMARY KEY)' : ' AS SELECT '.$columns.' FROM footfall_events WHERE 1 = 0'));
            $this->windows[$key] = $table;
            $this->query('INSERT INTO '.$table.' ('.$columns.') SELECT '.$columns.' FROM footfall_events WHERE site_id = ? AND '.$where, [$q->siteId, ...$params]);
        }
        return ['id IN (SELECT id FROM '.$this->windows[$key].')', []];
    }

    private function unrolledDays(Query $q, array $rolled): array
    {
        $rolledSet = array_fill_keys($rolled, true);
        $days = [];
        foreach ($q->dayStarts() as $ts) {
            $day = (int) gmdate('Ymd', $ts);
            if (!isset($rolledSet[$day])) {
                $days[] = $day;
            }
        }
        return $days;
    }

    /**
     * Which of these consecutive UTC days have a rollup. Asked day by day: a range on the primary key would walk
     * every label of every dimension in it.
     *
     * @param int[] $days
     * @return array<int, true>
     */
    private function rolledDays(int $siteId, array $days): array
    {
        $key = $siteId.':'.$days[0].':'.$days[count($days) - 1];
        if (!isset($this->rolledCache[$key])) {
            $found = $this->query("SELECT day FROM footfall_daily WHERE site_id = ? AND dim = 'total' AND day IN (".$this->in($days).')',
                [$siteId, ...$days])->fetchAll(PDO::FETCH_COLUMN);
            $this->rolledCache[$key] = array_fill_keys(array_map('intval', $found), true);
        }
        return $this->rolledCache[$key];
    }

    /** Clears memoised rollup coverage after a rollup or prune. */
    public function forget(): void
    {
        $this->rolledCache = [];
    }

    /** Prefixes the raw window's bare columns for a query joined against footfall_events as e. */
    private function qualify(string $where): string
    {
        return (string) preg_replace('/(?<![\w.])(id|ts|day|visit|kind|name|'.implode('|', array_map('preg_quote', array_values(Query::FILTERS))).')(?=\s*(?:[<>=]|NOT IN|IN))/', 'e.$1', $where);
    }

    private function in(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    private static function dayStart(int $day): int
    {
        return gmmktime(0, 0, 0, intdiv($day, 100) % 100, $day % 100, intdiv($day, 10000));
    }

    private function query(string $sql, array $params, ?int $limit = null): PDOStatement
    {
        if ($this->windows !== [] && DB_DRIVER !== 'sqlite') {
            // A plain read of a stored window reads the stored hits, so the id test goes with the table, both or
            // neither. Joined reads (aliased) keep the id test.
            $sql = (string) preg_replace('/FROM footfall_events(\s+WHERE site_id = \? AND (?:kind = (?:\?|\d+) AND )?)id IN \(SELECT id FROM (footfall_win_\w+)\)/', 'FROM $2$1 1 = 1', $sql);
        } elseif ($this->windows !== []) {
            // SQLite would walk the site's whole (site_id, ...) index and test each hit against the stored ids. A
            // unary plus takes site_id off the index, so the read starts from the ids and looks each hit up.
            $sql = (string) preg_replace('/(?<![\w.+])((?:\w+\.)?site_id = \? AND (?:(?:\w+\.)?kind = (?:\?|\d+) AND )?(?:\w+\.)?id IN \(SELECT id FROM footfall_win_)/', '+$1', $sql);
        }
        $query = $this->db->getConnection()->prepare($sql);
        foreach ($params as $index => $value) {
            $query->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : (is_float($value) ? PDO::PARAM_STR : PDO::PARAM_STR));
        }
        if ($limit !== null) {
            $query->bindValue(count($params) + 1, $limit, PDO::PARAM_INT);
        }
        $query->execute();
        return $query;
    }
}
