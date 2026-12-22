<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Dashboard;
use Kanboard\Plugin\Footfall\Test\Support\QueryLog;

final class DashboardTest extends FootfallTestCase
{
    // 2026-12-12 20:00 UTC.
    private const NOW = 1797105600;

    private Dashboard $dashboard;
    private int $projectId;
    private int $siteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dashboard = $this->container['footfallDashboard'];
        $this->projectId = $this->project();
        $this->siteId = $this->sites->create($this->projectId, 'Shop', 'shop.test', self::NOW - 86400 * 40);
        // Today: three visitors from Germany, one from France. Yesterday: one visitor from France.
        foreach ([[1, 'DE', '/'], [2, 'DE', '/pricing'], [3, 'DE', '/'], [4, 'FR', '/']] as [$v, $country, $path]) {
            $this->hit(self::NOW - 120 - $v, $v, $path, $country);
        }
        $this->hit(self::NOW - 86400 - 3600, 9, '/', 'FR');
    }

    public function testStateFallsBackToSafeDefaults(): void
    {
        $state = $this->dashboard->state(['view' => 'nope', 'metric' => 'x', 'tab' => ['page' => 'exit', 'geo' => 'bogus'], 'sort' => ['page' => 'views.asc', 'geo' => 'evil']]);
        $this->assertSame('brief', $state['view']);
        $this->assertSame('visitors', $state['metric']);
        $this->assertSame(['page' => 'exit'], $state['tab']);
        $this->assertSame(['page' => ['views', 'asc']], $state['sort']);
    }

    public function testChapterCardsCarryTabsSortingAndThePreviousPeriod(): void
    {
        $site = $this->sites->byId($this->siteId);
        $page = $this->dashboard->build($site, ['view' => 'audience', 'range' => '24h', 'compare' => 'prev'], self::NOW);
        $geo = $page['cards']['geo'];
        $this->assertSame('country', $geo['dim']);
        $this->assertSame(['country'], $geo['tabs'], 'Dimensions with no rows get no tab.');
        $this->assertSame([['DE', 3, 0], ['FR', 1, 1]], array_map(static fn (array $r): array => [$r['label'], $r['visitors'], $r['prev_visitors']], $geo['rows']));

        $sorted = $this->dashboard->build($site, ['view' => 'audience', 'range' => '24h', 'sort' => ['geo' => 'label.desc']], self::NOW);
        $this->assertSame(['FR', 'DE'], array_column($sorted['cards']['geo']['rows'], 'label'));
        $this->assertArrayNotHasKey('prev_visitors', $sorted['cards']['geo']['rows'][0], 'Without compare there is no previous column.');
    }

    public function testExperienceShowsTheHeatOfOnePageWhenHeatmapsAreOn(): void
    {
        $heat = $this->container['footfallHeat'];
        foreach ([20261212, 20261211, 20261101] as $day) {
            for ($i = 0; $i < 3; $i++) {
                $heat->add($this->siteId, $day, '/pricing', 'desktop', [['#buy', 'Buy', 4, 12, 0], ['a.home', 'Home', 0, 0, 0]], 9, 'v'.$i);
            }
            $heat->add($this->siteId, $day, '/', 'mobile', [['#menu', 'Menu', 19, 1, 0]], 2, 'v');
        }
        $params = ['view' => 'experience', 'range' => '7d'];
        $this->assertArrayNotHasKey('heat', $this->dashboard->build($this->sites->byId($this->siteId), $params, self::NOW), 'Heatmaps are off.');

        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['heatmaps' => 1]));
        $site = $this->sites->byId($this->siteId);
        $heatPage = $this->dashboard->build($site, $params, self::NOW)['heat'];
        $this->assertSame(['/pricing', 'desktop'], [$heatPage['path'], $heatPage['device']], 'The most viewed page comes first.');
        $this->assertSame(['/pricing'], array_column($heatPage['pages'], 'path'), 'Two people are too few to list a page.');
        $this->assertSame([['#buy', 6], ['a.home', 6]], array_map(static fn (array $r): array => [$r['selector'], $r['clicks']], $heatPage['elements']), 'Only the last 7 days count.');
        $this->assertSame(100.0, $heatPage['reach'][9]);
        $this->assertSame([['col' => 0, 'line' => 0, 'clicks' => 6], ['col' => 4, 'line' => 12, 'clicks' => 6]], $heatPage['grid']);

        $mobile = $this->dashboard->build($site, $params + ['heat' => '/', 'hdev' => 'mobile'], self::NOW)['heat'];
        $this->assertSame(['/', 'mobile', []], [$mobile['path'], $mobile['device'], $mobile['elements']], 'Two people are below the threshold.');
        $state = $this->dashboard->state(['heat' => 'javascript:x', 'hdev' => 'tv']);
        $this->assertSame([null, 'desktop'], [$state['heat'], $state['hdev']]);
    }

    public function testTheBriefHasAVerdictMoversAndRealtime(): void
    {
        $page = $this->dashboard->build($this->sites->byId($this->siteId), ['range' => '24h', 'compare' => 'prev'], self::NOW);
        $this->assertSame('brief', $page['state']['view']);
        $this->assertSame(4, $page['totals']['visitors']);
        $this->assertSame(1, $page['previous']['visitors']);
        $this->assertSame(24, count($page['series']));
        $this->assertSame(24, count($page['prevSeries']));
        $this->assertSame(['country', 'DE', 3], [$page['movers'][0]['dim'], $page['movers'][0]['label'], $page['movers'][0]['abs']]);
        $this->assertSame(4, $page['live']['active']);
        $this->assertSame(7, count($page['dayHour']['cells']));
    }

    public function testNoChapterRunsTheSameQueryTwice(): void
    {
        $goals = $this->container['footfallGoals'];
        $goals->create($this->siteId, 'Saw pricing', 'path', '/pricing');
        $goals->createFunnel($this->siteId, 'Buy', [['path', '/'], ['path', '/pricing']]);
        $goals->createFunnel($this->siteId, 'Read', [['path', '/pricing'], ['path', '/']]);
        $site = $this->sites->byId($this->siteId);
        $pdo = $this->container['db']->getConnection();
        $plain = $this->dashboard->build($site, ['view' => 'outcomes', 'range' => '7d', 'compare' => 'prev'], self::NOW);
        $this->assertSame([5, 4], [$plain['funnels'][0]['result']['visits'], $plain['funnels'][0]['result']['steps'][0]['visits']]);
        $this->assertSame([5, 1], [$plain['funnels'][1]['result']['visits'], $plain['funnels'][1]['result']['steps'][0]['visits']]);
        $this->assertSame([1, 20.0, 0.0], [$plain['goals'][0]['conversions'], $plain['goals'][0]['rate'], $plain['goals'][0]['prev_rate']]);

        foreach (Dashboard::VIEWS as $view) {
            foreach ([[], ['compare' => 'prev'], ['f' => ['country' => 'DE']]] as $extra) {
                $params = ['view' => $view, 'range' => '7d'] + $extra;
                $this->container['footfallReport']->forget();
                $queries = QueryLog::record($pdo, fn () => $this->dashboard->build($site, $params, self::NOW));
                $this->assertSame([], QueryLog::repeats($queries), json_encode($params));
            }
        }
    }

    public function testTheSitesRailCountsTodayAgainstYesterday(): void
    {
        $other = $this->sites->create($this->projectId, 'Blog', 'blog.test', self::NOW);
        $rail = $this->dashboard->rail($this->sites->forProject($this->projectId), self::NOW);
        $this->assertSame([$other, $this->siteId], array_column($rail, 'id'), 'Sites keep the project order, by name.');
        $byId = array_column($rail, null, 'id');
        $this->assertSame([4, 1], [$byId[$this->siteId]['visitors'], $byId[$this->siteId]['previous']]);
        $this->assertSame([0, 0], [$byId[$other]['visitors'], $byId[$other]['previous']]);
        $this->assertCount(24, $byId[$this->siteId]['spark']);
        $this->assertSame(4, array_sum($byId[$this->siteId]['spark']));
    }

    private function hit(int $ts, int $visitor, string $path, string $country): void
    {
        $this->assertNotFalse($this->container['db']->table('footfall_events')->insert([
            'site_id' => $this->siteId, 'ts' => $ts, 'day' => (int) gmdate('Ymd', $ts),
            'visitor' => sprintf('%032x', $visitor), 'visit' => sprintf('%016x', $visitor), 'kind' => 0,
            'path' => $path, 'name' => '', 'source' => '', 'device' => 'desktop', 'browser' => 'Firefox', 'country' => $country,
        ]));
    }
}
