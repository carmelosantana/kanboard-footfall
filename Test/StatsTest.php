<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Stats;

final class StatsTest extends FootfallTestCase
{
    private Stats $stats;
    private int $site;
    private int $otherSite;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stats = $this->container['footfallStats'];
        $this->site = $this->sites->create($this->project('A'), 'A', 'example.com', 0);
        $this->otherSite = $this->sites->create($this->project('B'), 'B', 'example.org', 0);
    }

    public function testReadsMatchBeforeAndAfterRollingAndAreScopedToTheSite(): void
    {
        $now = strtotime('2026-12-13 02:00 UTC');
        $today = strtotime('2026-12-13 00:00 UTC');
        $yesterday = $today - 86400;
        $this->assertFalse($this->stats->hasData($this->site));

        $this->hit($this->site, $today + 10, 1, '/A');
        $this->hit($this->site, $today + 70, 1, '/a');
        $this->hit($this->site, $yesterday + 10, 1, '/A');
        $this->hit($this->site, $yesterday + 80, 1, '/a');
        $this->hit($this->site, $yesterday + 130, 1, '/a', 'signup');
        $this->hit($this->site, $yesterday - 10, 1, '/A');
        $this->hit($this->otherSite, $today + 10, 4, '/site-b');

        $totals = ['visitors' => 3, 'views' => 5, 'bounce_rate' => 33, 'visit_seconds' => 90];
        $paths = [
            ['label' => '/A', 'views' => 3, 'visitors' => 3],
            ['label' => '/a', 'views' => 2, 'visitors' => 2],
        ];
        $series = [];
        for ($day = 7; $day <= 10; ++$day) {
            $series[] = ['label' => '2026-12-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT), 'views' => 0, 'visitors' => 0];
        }
        $series[] = ['label' => '2026-12-11', 'views' => 1, 'visitors' => 1];
        $series[] = ['label' => '2026-12-12', 'views' => 2, 'visitors' => 1];
        $series[] = ['label' => '2026-12-13', 'views' => 2, 'visitors' => 1];

        $this->assertFalse($this->stats->isRolled($this->site, 20261212));
        $this->assertTrue($this->stats->hasData($this->site));
        $this->assertSame($totals, $this->stats->totals($this->site, '7d', $now));
        $this->assertSame($series, $this->stats->series($this->site, '7d', $now));
        $this->assertSame($paths, $this->stats->top($this->site, '7d', 'path', $now));
        $this->assertSame([$paths[0]], $this->stats->top($this->site, '7d', 'path', $now, 1));
        foreach (['source' => '(direct)', 'country' => '(unknown)', 'device' => 'desktop', 'browser' => 'Firefox'] as $dim => $label) {
            $this->assertSame([['label' => $label, 'views' => 5, 'visitors' => 3]], $this->stats->top($this->site, '7d', $dim, $now));
        }
        $this->assertSame([['label' => 'signup', 'views' => 1, 'visitors' => 1]], $this->stats->top($this->site, '7d', 'event', $now));

        $this->assertSame('done', $this->stats->maintain($now, PHP_INT_MAX)['status']);
        $this->assertTrue($this->stats->isRolled($this->site, 20261212));
        $this->assertSame($totals, $this->stats->totals($this->site, '7d', $now));
        $this->assertSame($series, $this->stats->series($this->site, '7d', $now));
        $this->assertSame($paths, $this->stats->top($this->site, '7d', 'path', $now));

        $rows = $this->daily(20261212);
        $this->assertContains('browser', array_column($rows, 'dim'));
        $browsers = [['label' => 'Firefox', 'views' => 5, 'visitors' => 3]];
        $this->assertSame($browsers, $this->stats->top($this->site, '7d', 'browser', $now));
        $this->container['db']->table('footfall_daily')->eq('site_id', $this->site)->eq('day', 20261212)->eq('dim', 'browser')->remove();
        $this->assertSame($browsers, $this->stats->top($this->site, '7d', 'browser', $now));
        $this->assertTrue($this->stats->rollupDay($this->site, 20261212));
        $this->assertSame($rows, $this->daily(20261212));
    }

    public function testKeepsTheTopTwoHundredLabelsAndCountsDistinctVisitorsInOther(): void
    {
        $day = strtotime('2026-12-12 00:00 UTC');
        for ($label = 0; $label < 201; ++$label) {
            $this->hit($this->site, $day, 1, sprintf('/p%03d', $label));
        }
        $rawPaths = $this->stats->top($this->site, '7d', 'path', $day, 202);
        $this->assertTrue($this->stats->rollupDay($this->site, 20261212));
        $paths = $this->stats->top($this->site, '7d', 'path', $day, 202);
        $this->assertSame($rawPaths, $paths);
        $this->assertCount(201, $paths);
        $this->assertSame(['label' => '(other)', 'views' => 1, 'visitors' => 1], $paths[0]);
        $this->assertSame('/p199', $paths[200]['label']);

        $this->hit($this->site, $day, 1, '/p201');
        $this->hit($this->site, $day, 2, '/p201');
        $this->hit($this->site, $day, 2, '/p000');
        $this->hit($this->site, $day, 1, '/p199');
        $this->assertTrue($this->stats->rollupDay($this->site, 20261212));
        $paths = $this->stats->top($this->site, '7d', 'path', $day, 202);
        $this->assertSame(['label' => '(other)', 'views' => 2, 'visitors' => 1], $paths[0]);
        $this->assertSame('/p000', $paths[1]['label']);
        $this->assertSame('/p199', $paths[2]['label']);
        $this->assertSame('/p201', $paths[3]['label']);
        $this->assertSame('/p197', $paths[200]['label']);
    }

    public function testGracePeriodAndMaintenanceDeadline(): void
    {
        $day = strtotime('2026-12-12 23:59 UTC');
        $this->hit($this->site, $day, 1, '/late');
        $this->assertSame('done', $this->stats->maintain($day + 660, 0)['status']);
        $this->assertFalse($this->stats->isRolled($this->site, 20261212));
        $this->assertSame(1, $this->stats->totals($this->site, '7d', $day + 660)['views']);
        $this->assertSame('more', $this->stats->maintain($day + 7260, 0)['status']);
        $this->assertFalse($this->stats->isRolled($this->site, 20261212));
        $this->assertSame('done', $this->stats->maintain($day + 7260, PHP_INT_MAX)['status']);
        $this->assertTrue($this->stats->isRolled($this->site, 20261212));
    }

    public function testRetentionKeepsAggregatesAndOnlyPrunesRolledOldDays(): void
    {
        $now = strtotime('2026-12-13 02:00 UTC');
        $old = strtotime('2026-11-12 12:00 UTC');
        $this->hit($this->site, $old, 1, '/old');
        $this->hit($this->site, $old + 86400, 2, '/cutoff');
        $this->hit($this->otherSite, $old, 3, '/unrolled');
        $this->assertTrue($this->stats->rollupDay($this->site, 20261112));
        $rows = $this->daily(20261112);
        $db = $this->container['db'];
        $db->table('footfall_daily')->eq('site_id', $this->site)->eq('day', 20261112)->eq('dim', 'browser')->remove();
        $deletedSite = $this->sites->create($this->project('Deleted'), 'Deleted', 'deleted.example.com', 0);
        $this->assertTrue($db->table('footfall_sites')->eq('id', $deletedSite)->remove());
        foreach ([20261212, 20261213] as $day) {
            $this->assertTrue($db->table('footfall_salts')->insert(['day' => $day, 'salt' => str_repeat('a', 64)]));
        }
        foreach ([[0, 20260913], [0, 20261212], [$this->site, 20261212], [$deletedSite, 20261212]] as [$site, $day]) {
            $this->assertTrue($db->table('footfall_drops')->insert(['site_id' => $site, 'day' => $day, 'reason' => 'body', 'hits' => 1]));
        }

        $this->assertSame('more', $this->stats->maintain($now, 0)['status']);
        $this->assertTrue($db->table('footfall_events')->eq('site_id', $this->otherSite)->exists());
        $this->assertTrue($db->table('footfall_events')->eq('site_id', $this->site)->eq('day', 20261112)->exists());
        $this->assertSame('done', $this->stats->maintain($now, PHP_INT_MAX)['status']);
        $this->assertSame(['/cutoff'], array_column($db->table('footfall_events')->findAll(), 'path'));
        $this->assertFalse($this->stats->rollupDay($this->site, 20261112));
        $this->assertSame($rows, $this->daily(20261112));
        $this->assertTrue($this->stats->hasData($this->otherSite));
        $this->assertSame(1, $this->stats->totals($this->otherSite, '90d', $now)['views']);
        $this->assertSame([20261213], array_map('intval', array_column($db->table('footfall_salts')->findAll(), 'day')));
        $this->assertSame([0, $this->site], array_map('intval', array_column($db->table('footfall_drops')->orderBy('site_id')->findAll(), 'site_id')));
    }

    public function testHourlyWindowUsesRawHitsInUtcHours(): void
    {
        $now = strtotime('2026-12-13 02:15 UTC');
        $start = strtotime('2026-12-12 03:00 UTC');
        $this->hit($this->site, $start - 1, 1, '/before');
        $this->hit($this->site, $start, 1, '/first');
        $this->hit($this->site, $start + 3600, 1, '/second');
        $this->hit($this->site, $now, 2, '/last');
        $this->hit($this->site, $now + 1, 3, '/future');
        $this->assertTrue($this->stats->rollupDay($this->site, 20261212));

        $series = $this->stats->series($this->site, '24h', $now);
        $this->assertCount(24, $series);
        $this->assertSame(['label' => '03:00', 'views' => 1, 'visitors' => 1], $series[0]);
        $this->assertSame(['label' => '04:00', 'views' => 1, 'visitors' => 1], $series[1]);
        $this->assertSame(['label' => '00:00', 'views' => 0, 'visitors' => 0], $series[21]);
        $this->assertSame(['label' => '02:00', 'views' => 1, 'visitors' => 1], $series[23]);
        $this->assertSame(['visitors' => 2, 'views' => 3, 'bounce_rate' => 50, 'visit_seconds' => 3600], $this->stats->totals($this->site, '24h', $now));
    }

    public function testUnknownRangeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->stats->totals($this->site, 'yesterday', 0);
    }

    public function testUnknownDimensionThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->stats->top($this->site, '7d', 'unknown', 0);
    }

    private function hit(int $siteId, int $ts, int $visitor, string $path, string $name = ''): void
    {
        $this->assertTrue($this->container['db']->table('footfall_events')->insert([
            'site_id' => $siteId,
            'ts' => $ts,
            'day' => (int) gmdate('Ymd', $ts),
            'visitor' => sprintf('%032x', $visitor),
            'kind' => (int) ($name !== ''),
            'path' => $path,
            'name' => $name,
            'source' => '',
            'device' => 'desktop',
            'browser' => 'Firefox',
            'country' => '',
        ]));
    }

    private function daily(int $day): array
    {
        return $this->container['db']->table('footfall_daily')->eq('site_id', $this->site)->eq('day', $day)->orderBy('dim')->orderBy('label')->findAll();
    }
}
