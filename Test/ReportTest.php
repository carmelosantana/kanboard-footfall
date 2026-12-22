<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Query;
use Kanboard\Plugin\Footfall\Model\Report;
use Kanboard\Plugin\Footfall\Model\Stats;
use Kanboard\Plugin\Footfall\Test\Support\QueryLog;

final class ReportTest extends FootfallTestCase
{
    private Report $report;
    private int $site;
    private int $now;
    private int $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->report = $this->container['footfallReport'];
        $this->site = $this->sites->create($this->project(), 'Shop', 'shop.test', 0);
        $this->now = strtotime('2026-12-13 14:30 UTC');
        $this->today = strtotime('2026-12-13 00:00 UTC');
    }

    public function testQueriesComeFromRangesAndCustomDates(): void
    {
        $q = Query::fromRequest($this->site, ['range' => '7d'], $this->now);
        $this->assertSame([strtotime('2026-12-07 00:00 UTC'), $this->now, 'day'], [$q->start, $q->end, $q->unit]);
        $this->assertSame([strtotime('2026-11-30 00:00 UTC'), strtotime('2026-12-06 14:30 UTC')], [$q->previous()->start, $q->previous()->end]);
        $this->assertSame(strtotime('2025-12-07 00:00 UTC'), $q->yearAgo()->start);

        $day = Query::fromRequest($this->site, ['range' => '24h'], $this->now);
        $this->assertSame(['hour', strtotime('2026-12-12 15:00 UTC')], [$day->unit, $day->start]);

        $custom = Query::fromRequest($this->site, ['range' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-02'], $this->now);
        $this->assertSame([strtotime('2026-12-01 00:00 UTC'), strtotime('2026-12-03 00:00 UTC') - 1, 'hour'], [$custom->start, $custom->end, $custom->unit]);
        $this->assertSame('custom', $custom->range);

        foreach ([
            ['range' => 'custom', 'from' => '2026-12-05', 'to' => '2026-12-01'],
            ['range' => 'custom', 'from' => 'yesterday', 'to' => '2026-12-01'],
            ['range' => 'custom', 'from' => '2020-01-01', 'to' => '2026-12-01'],
            ['range' => 'forever'],
        ] as $bad) {
            $this->assertSame('7d', Query::fromRequest($this->site, $bad, $this->now)->range, json_encode($bad));
        }
        $future = Query::fromRequest($this->site, ['range' => 'custom', 'from' => '2026-12-10', 'to' => '2027-01-10'], $this->now);
        $this->assertSame($this->now, $future->end);

        $filtered = Query::fromRequest($this->site, ['range' => '30d', 'f' => ['country' => 'DE', 'source' => '(direct)', 'bogus' => 'x', 'path' => ['no']]], $this->now);
        $this->assertSame(['country' => 'DE', 'source' => ''], $filtered->filters);
        $this->assertSame(['range' => '30d', 'f' => ['country' => 'DE', 'source' => '(direct)']], $filtered->params());
        $this->assertSame(['range' => '30d', 'f' => ['source' => '(direct)']], $filtered->without('country')->params());
        $this->assertSame('prev', Query::fromRequest($this->site, ['compare' => 'prev'], $this->now)->compare);
        $this->assertSame('', Query::fromRequest($this->site, ['compare' => 'nope'], $this->now)->compare);
    }

    public function testVisitsBouncesAndComparisonMatchBeforeAndAfterRollup(): void
    {
        $yesterday = $this->today - 86400;
        // Visitor 1: two visits yesterday (the second a bounce), one visit with an event today.
        $this->hit($yesterday + 100, 1, 'v1a', '/');
        $this->hit($yesterday + 400, 1, 'v1a', '/pricing');
        $this->hit($yesterday + 9000, 1, 'v1b', '/blog');
        $this->hit($this->today + 100, 1, 'v1c', '/');
        $this->hit($this->today + 160, 1, 'v1c', '/', 'signup');
        // Visitor 2: one bounce today. A hit in the previous week for the comparison.
        $this->hit($this->today + 200, 2, 'v2a', '/pricing', '', ['country' => 'DE', 'channel' => 'Organic search']);
        $this->hit($this->today - 8 * 86400, 3, 'v3a', '/');

        $q = Query::fromRequest($this->site, ['range' => '7d', 'compare' => 'prev'], $this->now);
        $expected = ['views' => 5, 'visitors' => 3, 'visits' => 4, 'bounces' => 2, 'seconds' => 360, 'events' => 1,
            'bounce_rate' => 50, 'visit_seconds' => 180, 'views_per_visit' => 1.25];
        $this->assertSame($expected, $this->report->summary($q));
        $this->assertSame(1, $this->report->summary($q->previous())['visitors']);

        $series = $this->report->series($q);
        $this->assertCount(7, $series);
        $this->assertSame(['label' => '2026-12-12', 'ts' => $yesterday, 'views' => 3, 'visitors' => 1, 'visits' => 2], $series[5]);
        $this->assertSame(['label' => '2026-12-13', 'ts' => $this->today, 'views' => 2, 'visitors' => 2, 'visits' => 2], $series[6]);

        $entry = $this->report->top($q, 'entry');
        $this->assertSame(['/', '/blog', '/pricing'], array_column($entry, 'label'));
        $this->assertSame([2, 1, 1], array_column($entry, 'visits'));
        $this->assertSame(['/pricing', '/', '/blog'], array_column($this->report->top($q, 'exit'), 'label'));

        $this->assertSame('done', $this->container['footfallStats']->maintain($this->now + 86400 * 2, PHP_INT_MAX)['status']);
        $later = Query::fromRequest($this->site, ['range' => 'custom', 'from' => '2026-12-07', 'to' => '2026-12-13'], $this->now + 86400 * 2);
        $this->assertSame($expected, $this->report->summary($later));
        $this->assertSame($entry, $this->report->top($later, 'entry'));
        $this->assertSame([['label' => 'Direct', 'views' => 4, 'visitors' => 2, 'visits' => 3], ['label' => 'Organic search', 'views' => 1, 'visitors' => 1, 'visits' => 1]],
            $this->report->top($later, 'channel'));
    }

    public function testRolledDaysAreReadFromRollupsOnlyAndRawHitsOnlyForTheOtherDays(): void
    {
        $goals = $this->container['footfallGoals'];
        $goals->create($this->site, 'Saw pricing', 'path', '/pri*');
        // Hits five, three and one day ago and today; the days between stay empty, so they are never rolled.
        foreach ([5, 3, 1, 0] as $ago) {
            $start = $this->today - $ago * 86400;
            $this->hit($start + 100, 1, "a$ago", '/');
            $this->hit($start + 160, 1, "a$ago", '/pricing');
            $this->hit($start + 170, 1, "a$ago", '/pricing', 'checkout', [], ['revenue' => 10 + $ago, 'currency' => 'USD', 'plan' => 'pro']);
            $this->hit($start + 7300, 2 + $ago, "b$ago", '/blog', '', ['country' => 'DE']);
        }
        $q = Query::fromRequest($this->site, ['range' => '7d'], $this->now);
        $read = fn (Query $q): array => [
            $this->report->summary($q), $this->report->series($q), $this->report->top($q, 'path'), $this->report->top($q, 'exit'),
            $this->report->top($q, 'country'), $this->report->presentDims($q, ['country', 'lang', 'event']), $this->report->dayHour($q),
            $this->report->goals($q), $this->report->events($q), $this->report->revenue($q),
        ];
        $raw = $read($q);
        $this->assertSame([12, 8, 4], [$raw[0]['views'], $raw[0]['visitors'], $raw[0]['events']]);

        $stats = $this->container['footfallStats'];
        $rolled = [];
        foreach ([5, 3, 1] as $ago) {
            $rolled[] = $this->today - $ago * 86400;
            $this->assertTrue($stats->rollupDay($this->site, (int) gmdate('Ymd', $this->today - $ago * 86400)));
        }
        $pdo = $this->container['db']->getConnection();
        $mixed = null;
        $queries = QueryLog::on(QueryLog::record($pdo, function () use (&$mixed, $read, $q): void {
            $mixed = $read($q);
        }), 'footfall_events');
        $this->assertSame($raw, $mixed, 'Rolled and raw days add up to the same numbers.');
        $this->assertNotSame([], $queries);
        foreach ($queries as [$sql, $values]) {
            // Timestamps are bound as [from, to] pairs; no pair may span a rolled day.
            $bounds = array_values(array_filter($values, static fn (mixed $value): bool => is_int($value) && $value > 1000000000));
            $this->assertNotSame([], $bounds, $sql);
            foreach (array_chunk($bounds, 2) as [$from, $to]) {
                foreach ($rolled as $day) {
                    $this->assertFalse($from <= $day + 86399 && $to >= $day, 'A raw read spans a rolled day: '.$sql);
                }
            }
        }

        $yesterday = gmdate('Y-m-d', $this->today - 86400);
        $done = Query::fromRequest($this->site, ['range' => 'custom', 'from' => $yesterday, 'to' => $yesterday], $this->now);
        $numbers = null;
        $queries = QueryLog::record($pdo, function () use (&$numbers, $read, $done): void {
            $numbers = $read($done);
        });
        $this->assertSame([3, 2, 1], [$numbers[0]['views'], $numbers[0]['visitors'], $numbers[0]['events']]);
        $this->assertSame([], array_column(QueryLog::on($queries, 'footfall_events'), 0), 'A rolled window reads no raw hits.');
    }

    public function testManyRunsOfUnrolledDaysStillAddUp(): void
    {
        // Hits every other day for 60 days, all but today rolled: 30 runs of empty days between them.
        for ($ago = 0; $ago < 60; $ago += 2) {
            $this->hit($this->today - $ago * 86400 + 100, 1 + $ago, "v$ago", '/');
        }
        $q = Query::fromRequest($this->site, ['range' => '90d'], $this->now);
        $raw = [$this->report->summary($q), $this->report->series($q), $this->report->top($q, 'path')];
        $this->assertSame(30, $raw[0]['visitors']);
        $this->assertSame('done', $this->container['footfallStats']->maintain($this->now, PHP_INT_MAX)['status']);
        $this->assertSame($raw, [$this->report->summary($q), $this->report->series($q), $this->report->top($q, 'path')]);
    }

    public function testFunnelVisitsComeFromTheDailyTotalsWhereRawHitsStillExist(): void
    {
        foreach ([40, 20, 3, 1, 0] as $ago) {
            $start = $this->today - $ago * 86400;
            $this->hit($start + 100, 1, "a$ago", '/');
            $this->hit($start + 300, 2, "b$ago", '/pricing');
            $this->hit($start + 400, 3, "c$ago", '', 'ping');
        }
        $q = Query::fromRequest($this->site, ['range' => '90d'], $this->now);
        $short = Query::fromRequest($this->site, ['range' => '24h'], $this->now);
        $filtered = Query::fromRequest($this->site, ['range' => '90d', 'f' => ['path' => '/']], $this->now);
        $this->assertSame(10, $this->report->funnelVisits($q));
        $day = $this->report->funnelVisits($short);
        $this->assertSame('done', $this->container['footfallStats']->maintain($this->now, PHP_INT_MAX)['status']);

        $queries = QueryLog::record($this->container['db']->getConnection(), function () use ($q, &$visits): void {
            $visits = $this->report->funnelVisits($q);
        });
        $this->assertSame(8, $visits, 'The day 40 days ago has no raw hits for a funnel to read.');
        $this->assertCount(1, QueryLog::on($queries, "dim = 'total'\n"), 'Days with totals are not counted hit by hit.');
        [$sql, $values] = QueryLog::on($queries, 'GROUP BY day, visit')[0];
        $this->assertNotSame([$this->site, $q->start, $q->end], $values);
        $this->assertSame($day, $this->report->funnelVisits($short));
        $this->assertSame(4, $this->report->funnelVisits($filtered));
    }

    public function testWithinOnePageAFilteredWindowIsReadOnceAndAddsUpTheSame(): void
    {
        $this->container['footfallGoals']->create($this->site, 'Signed up', 'event', 'signup');
        foreach ([3, 1, 0] as $ago) {
            $start = $this->today - $ago * 86400;
            $this->hit($start + 100, 1, "a$ago", '/', '', ['country' => 'DE']);
            $this->hit($start + 160, 1, "a$ago", '/pricing', '', ['country' => 'DE']);
            $this->hit($start + 170, 1, "a$ago", '/pricing', 'signup', ['country' => 'DE'], ['revenue' => 5, 'currency' => 'EUR']);
            $this->hit($start + 300, 2, "b$ago", '/blog', '', ['country' => 'US']);
            $this->hit($start + 400, 3, "c$ago", '/', 'signup', ['country' => 'US']);
        }
        $read = fn (Query $q): array => [
            $this->report->summary($q), $this->report->series($q), $this->report->top($q, 'path'), $this->report->top($q, 'entry'),
            $this->report->top($q, 'exit'), $this->report->top($q, 'event'), $this->report->presentDims($q, ['country', 'lang', 'event']),
            $this->report->dayHour($q), $this->report->goals($q), $this->report->events($q), $this->report->revenue($q),
            $this->report->funnel($q, [['path', '/pricing'], ['event', 'signup']]),
        ];
        $pdo = $this->container['db']->getConnection();
        foreach ([['country' => 'DE'], ['event' => 'signup'], ['country' => 'US', 'event' => 'signup']] as $filters) {
            $q = Query::fromRequest($this->site, ['range' => '7d', 'f' => $filters], $this->now);
            $plain = $read($q);
            $paged = null;
            $queries = QueryLog::record($pdo, function () use (&$paged, $read, $q): void {
                $paged = $this->report->within(fn (): array => $read($q));
            });
            $this->assertSame($plain, $paged, json_encode($filters));
            // The window's own filter SQL: the event subquery, or the column test.
            $scans = array_filter(QueryLog::on($queries, 'footfall_events'),
                static fn (array $query): bool => str_contains($query[0], 'ev.name = ?') || str_contains($query[0], 'AND country = ?'));
            $this->assertCount(1, $scans, 'The filtered window is read once: '.json_encode($filters));
            if (DB_DRIVER === 'sqlite') {
                continue; // SQLite is quicker looking hits up by the stored ids.
            }
            // Later reads use the stored hits. Only the entry and exit lookups and event properties return to the hits table.
            $lookups = array_filter(QueryLog::on($queries, 'FROM footfall_events WHERE'), static fn (array $query): bool => str_contains($query[0], 'footfall_win_'));
            $this->assertCount(1, $lookups, 'Only the copy itself reads both: '.json_encode($filters));
        }
        $this->assertSame($plain, $read($q), 'Outside a page, reads work as before.');
    }

    public function testManySitesAreReadTogetherWithTheSameNumbers(): void
    {
        $other = $this->sites->create($this->sites->byId($this->site)['project_id'], 'Blog', 'blog.test', 0);
        $empty = $this->sites->create($this->sites->byId($this->site)['project_id'], 'Empty', 'empty.test', 0);
        $main = $this->site;
        foreach ([5, 3, 1, 0] as $ago) {
            $start = $this->today - $ago * 86400;
            $this->hit($start + 100, 1, "a$ago", '/');
            $this->hit($start + 3800, 1, "a$ago", '/pricing', 'signup');
            $this->hit($start + 7300, 2 + $ago, "b$ago", '/blog');
        }
        $this->site = $other;
        foreach ([2, 0] as $ago) {
            $this->hit($this->today - $ago * 86400 + 50, 7, "o$ago", '/');
            $this->hit($this->today - $ago * 86400 + 90, 7, "o$ago", '/x');
            $this->hit($this->today - $ago * 86400 + 95, 8, "p$ago", '', 'ping');
        }
        $this->site = $main;
        $stats = $this->container['footfallStats'];
        foreach ([5, 3] as $ago) {
            $this->assertTrue($stats->rollupDay($main, (int) gmdate('Ymd', $this->today - $ago * 86400)));
        }
        $this->assertTrue($stats->rollupDay($other, (int) gmdate('Ymd', $this->today - 2 * 86400)));
        $this->report->forget();

        $pdo = $this->container['db']->getConnection();
        $sites = [$main, $other, $empty];
        $five = gmdate('Y-m-d', $this->today - 5 * 86400);
        foreach ([['range' => '24h'], ['range' => '7d'], ['range' => '30d', 'compare' => 'prev'], ['range' => 'custom', 'from' => $five, 'to' => $five],
            ['range' => 'custom', 'from' => $five, 'to' => gmdate('Y-m-d', $this->today - 4 * 86400)]] as $params) {
            $queries = array_map(fn (int $id): Query => Query::fromRequest($id, $params, $this->now), $sites);
            $windows = array_merge($queries, array_filter(array_map(static fn (Query $q): ?Query => $q->comparison(), $queries)));
            $expected = [];
            foreach ($windows as $i => $q) {
                $expected[$i] = ['totals' => $this->report->summary($q), 'series' => $this->report->series($q)];
            }
            $this->report->forget();
            $got = null;
            $log = QueryLog::record($pdo, function () use (&$got, $queries): void {
                $got = $this->report->many($queries);
            });
            foreach ($queries as $i => $q) {
                $this->assertSame($expected[$i], $got[$q->siteId], json_encode($params).' site '.$q->siteId);
            }
            $this->assertLessThanOrEqual(8, count($log), 'A fixed number of reads, whatever the number of sites: '.json_encode($params));
        }
    }

    public function testFiltersNarrowEveryReportAndEventFiltersSelectWholeVisits(): void
    {
        $this->hit($this->today + 100, 1, 'v1', '/', '', ['country' => 'DE']);
        $this->hit($this->today + 110, 1, 'v1', '/pricing', '', ['country' => 'DE']);
        $this->hit($this->today + 120, 1, 'v1', '/pricing', 'signup', ['country' => 'DE']);
        $this->hit($this->today + 200, 2, 'v2', '/', '', ['country' => 'US']);

        $de = Query::fromRequest($this->site, ['range' => '7d', 'f' => ['country' => 'DE']], $this->now);
        $this->assertSame(2, $this->report->summary($de)['views']);
        $this->assertSame([['label' => '/', 'views' => 1, 'visitors' => 1, 'visits' => 1], ['label' => '/pricing', 'views' => 1, 'visitors' => 1, 'visits' => 1]], $this->report->top($de, 'path'));

        $signup = Query::fromRequest($this->site, ['range' => '7d', 'f' => ['event' => 'signup']], $this->now);
        $this->assertSame(['views' => 2, 'visitors' => 1], array_intersect_key($this->report->summary($signup), ['views' => 0, 'visitors' => 0]));
        $this->assertSame(['DE'], array_column($this->report->top($signup, 'country'), 'label'));
        $this->assertFalse($this->report->partial($signup));
        $old = Query::fromRequest($this->site, ['range' => '90d', 'f' => ['country' => 'DE']], $this->now);
        $this->assertTrue($this->report->partial($old), 'Filters read raw hits, which are kept 30 days.');
    }

    public function testRealtimeDayHourGoalsFunnelEventsRevenueAndVitals(): void
    {
        $this->hit($this->now - 30, 1, 'v1', '/', '', ['device' => 'phone']);
        $this->hit($this->now - 20, 1, 'v1', '/pricing');
        $this->hit($this->now - 10, 1, 'v1', '/pricing', 'checkout', [], ['revenue' => 19.5, 'currency' => 'USD', 'plan' => 'pro']);
        $this->hit($this->now - 400, 2, 'v2', '/blog/a');
        $this->hit($this->now - 3000, 3, 'v3', '/pricing');
        $this->hit($this->now - 2990, 3, 'v3', '/pricing', 'checkout', [], ['revenue' => 5, 'currency' => 'EUR']);

        $live = $this->report->realtime($this->site, $this->now);
        $this->assertSame(1, $live['active']);
        $this->assertCount(30, $live['per_minute']);
        $this->assertSame(3, $live['per_minute'][29]);
        $this->assertSame(['ago' => 10, 'kind' => 'event', 'name' => 'checkout', 'path' => '/pricing', 'country' => '', 'device' => 'desktop'], $live['recent'][0]);

        $q = Query::fromRequest($this->site, ['range' => '7d'], $this->now);
        $grid = $this->report->dayHour($q);
        $this->assertSame(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'], $grid['rows']);
        $this->assertSame(4, array_sum(array_map('array_sum', $grid['cells'])));
        $this->assertSame(3, $grid['cells'][0][14], '2026-12-13 is a Sunday; views at 14:00 UTC.');

        $goals = $this->container['footfallGoals'];
        $pricing = $goals->create($this->site, 'Saw pricing', 'path', '/pri*');
        $checkout = $goals->create($this->site, 'Checked out', 'event', 'checkout');
        $this->assertSame(0, $goals->create($this->site, '', 'event', 'x'));
        $results = array_column($this->report->goals($q), null, 'id');
        $this->assertSame(['conversions' => 2, 'rate' => 66.7], array_intersect_key($results[$pricing], ['conversions' => 0, 'rate' => 0]));
        $this->assertSame(2, $results[$checkout]['conversions']);

        $funnel = $this->report->funnel($q, [['path', '/'], ['path', '/pricing'], ['event', 'checkout']]);
        $this->assertSame([3, 1, 1, 1], array_merge([$funnel['visits']], array_column($funnel['steps'], 'visits')));

        $events = $this->report->events($q);
        $this->assertSame('checkout', $events[0]['name']);
        $this->assertSame(2, $events[0]['count']);
        $this->assertSame([['pro', 1]], $events[0]['props']['plan']);
        $this->assertSame(['EUR' => 5.0, 'USD' => 19.5], $this->report->revenue($q));

        $db = $this->container['db'];
        foreach ([1000, 2000, 3000, 5000] as $lcp) {
            $db->table('footfall_vitals')->insert(['site_id' => $this->site, 'ts' => $this->now, 'day' => 20261213, 'path' => '/', 'metric' => 'lcp', 'value' => $lcp]);
        }
        $vitals = $this->report->vitals($q);
        $this->assertSame(['p75' => 3000.0, 'samples' => 4, 'good' => 50, 'ni' => 25, 'poor' => 25], array_intersect_key($vitals['lcp'], ['p75' => 0, 'samples' => 0, 'good' => 0, 'ni' => 0, 'poor' => 0]));
        $this->assertArrayNotHasKey('inp', $vitals);
    }

    public function testAFilteredPageReadsVitalsFromTheDailyTotalsLikeAnUnfilteredOne(): void
    {
        $db = $this->container['db'];
        foreach ([[20261210, [1000, 2000]], [20261211, [3000, 9000]], [20261213, [4000]]] as [$day, $values]) {
            foreach ($values as $lcp) {
                $db->table('footfall_vitals')->insert(['site_id' => $this->site, 'ts' => strtotime($day.' 12:00 UTC'), 'day' => $day, 'path' => '/', 'metric' => 'lcp', 'value' => $lcp]);
            }
        }
        $stats = new Stats($this->container);
        $stats->rollupDay($this->site, 20261210);
        $stats->rollupDay($this->site, 20261211);

        $plain = Query::fromRequest($this->site, ['range' => '7d'], $this->now);
        $filtered = Query::fromRequest($this->site, ['range' => '7d', 'f' => ['country' => 'AT']], $this->now);
        $this->assertNotSame([], $filtered->filters);
        $expected = $this->report->vitals($plain);
        $this->assertSame(5, $expected['lcp']['samples']);
        // Vitals are kept without a visitor's country or device, so a filter cannot narrow them.
        $this->assertSame($expected, $this->report->vitals($filtered));
    }

    public function testAnEmptySiteReportsZerosNotErrors(): void
    {
        $q = Query::fromRequest($this->site, ['range' => '30d', 'compare' => 'yoy'], $this->now);
        $this->assertSame(0, $this->report->summary($q)['visitors']);
        $this->assertSame(0, $this->report->summary($q)['bounce_rate']);
        $this->assertSame([], $this->report->top($q, 'path'));
        $this->assertSame([], $this->report->events($q));
        $this->assertSame([], $this->report->vitals($q));
        $this->assertSame(0, $this->report->realtime($this->site, $this->now)['active']);
    }

    private function hit(int $ts, int $visitor, string $visit, string $path, string $name = '', array $columns = [], array $props = []): void
    {
        $db = $this->container['db'];
        $this->assertTrue($db->table('footfall_events')->insert($columns + [
            'site_id' => $this->site,
            'ts' => $ts,
            'day' => (int) gmdate('Ymd', $ts),
            'visitor' => sprintf('%032x', $visitor),
            'visit' => substr(hash('sha256', $visit), 0, 16),
            'kind' => (int) ($name !== ''),
            'path' => $path,
            'name' => $name,
            'source' => '',
            'channel' => 'Direct',
            'device' => 'desktop',
            'browser' => 'Firefox',
            'country' => '',
        ]));
        $id = (int) $db->getLastId();
        foreach (\Kanboard\Plugin\Footfall\Model\Normalize::props($props) as [$key, $type, $value, $number]) {
            $db->table('footfall_props')->insert(['event_id' => $id, 'site_id' => $this->site, 'day' => (int) gmdate('Ymd', $ts),
                'pkey' => $key, 'ptype' => $type, 'pvalue' => $value, 'pnum' => $number]);
        }
    }
}
