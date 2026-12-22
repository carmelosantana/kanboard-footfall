<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Heat;

final class HeatTest extends FootfallTestCase
{
    private const NOW = 1797116400;
    private const DAY = 20261212;
    private const IP = '198.51.100.42';
    private const UA = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/120.0';

    private int $projectId;
    private int $siteId;
    private string $publicId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectId = $this->project();
        $this->siteId = $this->sites->create($this->projectId, 'Site', 'example.com', self::NOW);
        $this->publicId = $this->sites->find($this->projectId, $this->siteId)['public_id'];
    }

    public function testABeaconAddsVitalsAndHeatForARecentVisit(): void
    {
        $this->heatmaps(true);
        $this->assertSame('body', $this->beacon(['v' => ['lcp' => 1200]]), 'No view in this visit, nothing kept.');
        $this->assertSame('stored', $this->hit(['p' => '/pricing']));

        $clicks = [['button#buy', 'Buy now', 3, 10, 0], ['a.nav', 'Home', 1, 0, 0], ['button#buy', 'Buy now', 3, 10, 1]];
        $this->assertSame('stored', $this->beacon(['v' => ['lcp' => 1200, 'cls' => 0.05], 'c' => $clicks, 'y' => 7], '/pricing'));
        $this->assertSame('stored', $this->beacon(['c' => [['button#buy', 'Buy now', 3, 11, 0]], 'y' => 3], '/pricing'));

        $db = $this->container['db'];
        $this->assertSame(2, $db->table('footfall_vitals')->eq('site_id', $this->siteId)->count());
        $elements = $db->table('footfall_heat_el')->eq('site_id', $this->siteId)->asc('selector')->findAll();
        $this->assertSame([['a.nav', 'Home', 1, 0], ['button#buy', 'Buy now', 3, 1]], array_map(
            static fn (array $r): array => [$r['selector'], $r['label'], (int) $r['clicks'], (int) $r['rage']], $elements
        ));
        $this->assertSame(['/pricing', 'desktop', self::DAY], [$elements[0]['path'], $elements[0]['device'], (int) $elements[0]['day']]);
        $this->assertSame(3, $db->table('footfall_heat_grid')->eq('site_id', $this->siteId)->count());
        $this->assertSame(2, (int) $db->table('footfall_heat_grid')->eq('col', 3)->eq('line', 10)->findOneColumn('clicks'));
        $scroll = $db->table('footfall_heat_scroll')->eq('site_id', $this->siteId)->asc('band')->findAll();
        $this->assertSame([[3, 1], [7, 1]], array_map(static fn (array $r): array => [(int) $r['band'], (int) $r['views']], $scroll));
        $this->assertSame(1, $db->table('footfall_events')->count(), 'A beacon is not a page view.');
    }

    public function testFullBeaconWritesOncePerHeatTableForNewAndExistingCounters(): void
    {
        $clicks = [];
        for ($i = 0; $i < Heat::CLICKS_MAX; $i++) {
            $clicks[] = ['button#item'.$i, 'Buy', 3, $i, 1];
        }
        $db = $this->container['db'];
        $queries = $db->getStatementHandler();
        for ($i = 0; $i < 2; $i++) {
            $before = $queries->getNbQueries();
            $this->container['footfallHeat']->add($this->siteId, self::DAY, '/', 'desktop', $clicks, 7);
            $this->assertSame(3, $queries->getNbQueries() - $before);
        }
        $this->assertSame(Heat::CLICKS_MAX, $db->table('footfall_heat_el')->eq('clicks', 2)->eq('rage', 2)->count());
        $this->assertSame(Heat::CLICKS_MAX, $db->table('footfall_heat_grid')->eq('clicks', 2)->count());
        $this->assertSame(1, $db->table('footfall_heat_scroll')->eq('views', 2)->count());
    }

    public function testHeatIsKeptOnlyWhenTheSiteTurnedItOn(): void
    {
        $this->assertSame('stored', $this->hit(['p' => '/']));
        $this->assertSame('stored', $this->beacon(['v' => ['inp' => 80], 'c' => [['a', 'Go', 0, 0, 0]], 'y' => 10]));
        $db = $this->container['db'];
        $this->assertSame(1, $db->table('footfall_vitals')->count());
        $this->assertSame(0, $db->table('footfall_heat_el')->count() + $db->table('footfall_heat_scroll')->count());
        $this->assertSame('body', $this->beacon(['c' => [['a', 'Go', 0, 0, 0]]]), 'Heat alone, with heatmaps off, keeps nothing.');
    }

    public function testMalformedBeaconsAreRefusedWhole(): void
    {
        $this->heatmaps(true);
        $this->hit(['p' => '/']);
        foreach ([
            ['c' => 'button'],
            ['c' => [['a', 'Go', 0, 0]]],
            ['c' => [['a', 'Go', '0', 0, 0]]],
            ['c' => [[str_repeat('a', 161), 'Go', 0, 0, 0]]],
            ['c' => [['a', str_repeat('b', 41), 0, 0, 0]]],
            ['c' => [['a', 'Go', 20, 0, 0]]],
            ['c' => [['a', 'Go', 0, 401, 0]]],
            ['c' => [['a', 'Go', 0, 0, 2]]],
            ['c' => array_fill(0, 31, ['a', 'Go', 0, 0, 0])],
            ['y' => 11],
            ['y' => -1],
            ['v' => 'fast'],
            [],
        ] as $i => $fields) {
            $this->assertSame('body', $this->beacon($fields), "case $i");
        }
        $db = $this->container['db'];
        $this->assertSame(0, $db->table('footfall_heat_el')->count() + $db->table('footfall_heat_scroll')->count() + $db->table('footfall_vitals')->count());
    }

    public function testReportsHideElementsClickedFewerThanFiveTimes(): void
    {
        $this->heatmaps(true);
        $this->hit(['p' => '/']);
        for ($i = 0; $i < 6; $i++) {
            $this->beacon(['c' => [['button#buy', 'Buy', 1, 1, (int) ($i === 0)]], 'y' => $i < 4 ? 10 : 2]);
        }
        $this->beacon(['c' => array_fill(0, 4, ['a.rare', 'Rare', 2, 2, 0])]);
        $heat = $this->container['footfallHeat'];
        $this->assertInstanceOf(Heat::class, $heat);

        $elements = $heat->elements($this->siteId, '/', self::DAY, self::DAY);
        $this->assertSame([['button#buy', 'Buy', 6, 1]], array_map(static fn (array $r): array => [$r['selector'], $r['label'], $r['clicks'], $r['rage']], $elements));
        $this->assertSame([['path' => '/', 'clicks' => 10, 'views' => 6]], $heat->pages($this->siteId, self::DAY, self::DAY));

        $reach = $heat->reach($this->siteId, '/', self::DAY, self::DAY);
        $this->assertCount(11, $reach);
        $this->assertSame([100.0, 100.0, 100.0, 66.7, 66.7], array_slice($reach, 0, 5), 'Bands 0 to 2 are reached by all six, band 3 by four.');
        $this->assertSame(66.7, $reach[10]);
        $this->assertSame([], $heat->reach($this->siteId, '/none', self::DAY, self::DAY));
    }

    public function testMaintenancePrunesHeatOlderThanTheRawWindow(): void
    {
        $this->heatmaps(true);
        $this->hit(['p' => '/']);
        $this->beacon(['c' => [['a', 'Go', 0, 0, 0]], 'y' => 5]);
        $recentDay = (int) gmdate('Ymd', self::NOW + 30 * 86400);
        $this->container['footfallHeat']->add($this->siteId, $recentDay, '/', 'desktop', [['a', 'Go', 0, 0, 0]], 5);
        $this->container['footfallStats']->maintain(self::NOW + 31 * 86400, time() + 60);
        $db = $this->container['db'];
        $this->assertSame(0, $db->table('footfall_heat_el')->eq('day', self::DAY)->count());
        $this->assertSame(1, $db->table('footfall_heat_el')->eq('day', $recentDay)->count());
        $this->assertSame(1, $db->table('footfall_heat_grid')->eq('day', $recentDay)->count());
        $this->assertSame(1, $db->table('footfall_heat_scroll')->eq('day', $recentDay)->count());
    }

    public function testBatchUpsertAccumulatesThirtyDistinctClicksAcrossRepeatedBeacons(): void
    {
        $this->heatmaps(true);
        $this->hit(['p' => '/pricing']);
        $clicks = [];
        for ($i = 0; $i < Heat::CLICKS_MAX; $i++) {
            $clicks[] = ["#btn-$i", "Btn $i", $i % Heat::COLS, $i * 2, $i % 2];
        }
        $this->assertSame('stored', $this->beacon(['v' => ['lcp' => 1100, 'inp' => 60], 'c' => $clicks, 'y' => 8], '/pricing'));
        $this->assertSame('stored', $this->beacon(['c' => $clicks, 'y' => 8], '/pricing'));

        $db = $this->container['db'];
        $this->assertSame(Heat::CLICKS_MAX, $db->table('footfall_heat_el')->eq('site_id', $this->siteId)->count());
        $this->assertSame(2 * Heat::CLICKS_MAX, (int) $db->table('footfall_heat_el')->eq('site_id', $this->siteId)->sum('clicks'));
        $this->assertSame(Heat::CLICKS_MAX, (int) $db->table('footfall_heat_el')->eq('site_id', $this->siteId)->sum('rage'));
        $this->assertSame(2, (int) $db->table('footfall_heat_scroll')->eq('site_id', $this->siteId)->eq('band', 8)->findOneColumn('views'));
    }

    private function heatmaps(bool $on): void
    {
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['heatmaps' => $on]));
    }

    private function hit(array $fields): string
    {
        return $this->container['footfallIngest']->record(json_encode($fields + ['s' => $this->publicId, 'h' => 'example.com', 'p' => '/']), ['HTTP_USER_AGENT' => self::UA], self::IP, self::NOW);
    }

    private function beacon(array $fields, string $path = '/'): string
    {
        return $this->hit(['p' => $path, 'x' => 1] + $fields);
    }
}
