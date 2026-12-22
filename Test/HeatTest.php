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
            $this->container['footfallHeat']->add($this->siteId, self::DAY, '/', 'desktop', $clicks, 7, 'someone');
            // Three upserts, the reads before them, and one insert per counter that has not met K people yet.
            $this->assertLessThanOrEqual(10 + 2 * Heat::CLICKS_MAX + 1, $queries->getNbQueries() - $before);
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

    public function testReportsHideElementsClickedByFewerThanFivePeople(): void
    {
        $this->heatmaps(true);
        $this->hit(['p' => '/']);
        for ($i = 0; $i < 6; $i++) {
            $this->from('203.0.113.'.$i, ['c' => [['button#buy', 'Buy', 1, 1, (int) ($i === 0)]], 'y' => $i < 4 ? 10 : 2]);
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
        $this->container['footfallHeat']->add($this->siteId, $recentDay, '/', 'desktop', [['a', 'Go', 0, 0, 0]], 5, 'someone');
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

    public function testOnePersonNeverPassesTheThresholdHoweverOftenTheyClick(): void
    {
        $this->heatmaps(true);
        $this->hit(['p' => '/']);
        for ($i = 0; $i < 8; $i++) {
            $this->assertSame('stored', $this->beacon(['c' => [['#alice', 'Alice', 1, 1, 0]], 'y' => 5 + $i % 3]));
        }
        $heat = $this->container['footfallHeat'];
        $this->assertSame([], $heat->elements($this->siteId, '/', self::DAY, self::DAY));
        $this->assertSame([], $heat->grid($this->siteId, '/', 'desktop', self::DAY, self::DAY));
        $this->assertSame([], $heat->reach($this->siteId, '/', self::DAY, self::DAY));
        $this->assertSame([], $heat->pages($this->siteId, self::DAY, self::DAY));

        foreach (range(1, 4) as $n) {
            $this->from('203.0.113.'.$n, ['c' => [['#alice', 'Alice', 1, 1, 0]], 'y' => 5]);
        }
        $this->assertSame(12, $heat->elements($this->siteId, '/', self::DAY, self::DAY)[0]['clicks']);
        $this->assertSame(12, $heat->grid($this->siteId, '/', 'desktop', self::DAY, self::DAY)[0]['clicks']);
        $this->assertCount(11, $heat->reach($this->siteId, '/', self::DAY, self::DAY));
        $this->assertCount(1, $heat->pages($this->siteId, self::DAY, self::DAY));
    }

    public function testWhoHasBeenCountedIsForgottenTheNextDay(): void
    {
        $this->heatmaps(true);
        $this->hit(['p' => '/']);
        $this->beacon(['c' => [['a', 'Go', 0, 0, 0]], 'y' => 5]);
        $seen = $this->container['db']->table('footfall_heat_seen');
        $this->assertGreaterThan(0, $seen->count());
        $this->container['footfallIngest']->visitor($this->siteId, self::IP, self::UA, self::NOW + 86400);
        $this->assertSame(0, $this->container['db']->table('footfall_heat_seen')->count());
    }

    public function testLabelsAndSelectorsLosePersonalDataOnTheServerToo(): void
    {
        $this->heatmaps(true);
        $this->hit(['p' => '/']);
        $this->beacon(['c' => [['#account-1234567', 'Mail alice@example.com 0049170123456', 1, 1, 0]]]);
        $row = $this->container['db']->table('footfall_heat_el')->findOne();
        $this->assertStringNotContainsString('1234567', $row['selector']);
        $this->assertSame('Mail #', $row['label']);
    }

    public function testBeaconsAreLimitedPerSenderWhateverTheUserAgentAndNewCountersPerDay(): void
    {
        $this->heatmaps(true);
        $results = [];
        foreach (range(1, 100) as $i) {
            $ua = self::UA.' '.($i % 2);
            if ($i <= 2) {
                $this->hit(['p' => '/'], self::IP, $ua);
            }
            $results[] = $this->hit(['p' => '/x'.$i, 'x' => 1, 'v' => ['lcp' => 1], 'y' => 1], self::IP, $ua);
        }
        $this->assertSame(['stored' => 60, 'rate' => 40], array_count_values($results));
        $this->assertSame(60, $this->container['db']->table('footfall_vitals')->count());

        $heat = $this->container['footfallHeat'];
        for ($n = 0; $n < Heat::KEYS_PER_DAY + 60; $n += 30) {
            $heat->add($this->siteId, self::DAY, '/', 'desktop', array_map(static fn (int $i): array => ['#k'.chr(97 + $i % 26).$n, "L$n-$i", 0, 0, 0], range(1, 30)), null, 'v');
        }
        $this->assertSame(Heat::KEYS_PER_DAY, $this->container['db']->table('footfall_heat_el')->count());
    }

    public function testExcludedPathsAndCountriesKeepNoHeatOrVitals(): void
    {
        $this->heatmaps(true);
        $this->hit(['p' => '/']);
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['heatmaps' => true, 'exclude' => "/admin/*"]));
        $this->assertSame('exclude', $this->beacon(['v' => ['lcp' => 1], 'y' => 3], '/admin/users'));
        $this->assertSame(0, $this->container['db']->table('footfall_vitals')->count());
    }

    /** A page view and a beacon from another visitor. */
    private function from(string $ip, array $fields): void
    {
        $this->hit(['p' => '/'], $ip);
        $this->assertSame('stored', $this->hit(['p' => '/', 'x' => 1] + $fields, $ip));
    }

    private function heatmaps(bool $on): void
    {
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['heatmaps' => $on]));
    }

    public function testThePageListIsBoundedInTheDatabase(): void
    {
        $db = $this->container['db'];
        for ($i = 0; $i < 30; $i++) {
            $db->table('footfall_heat_scroll')->insert(['site_id' => $this->siteId, 'day' => self::DAY, 'hkey' => sprintf('%016d', $i), 'path' => '/p'.$i, 'device' => 'desktop', 'band' => 5, 'views' => 10 + $i, 'people' => 5]);
            $db->table('footfall_heat_el')->insert(['site_id' => $this->siteId, 'day' => self::DAY, 'hkey' => sprintf('%016d', $i), 'path' => '/p'.$i, 'device' => 'desktop', 'selector' => 'a', 'label' => 'A', 'clicks' => 3, 'rage' => 0, 'people' => 3]);
        }
        $log = Support\QueryLog::record($db->getConnection(), function () use (&$pages): void {
            $pages = $this->container['footfallHeat']->pages($this->siteId, self::DAY, self::DAY, 20);
        });
        $this->assertCount(20, $pages);
        $this->assertSame(['path' => '/p29', 'clicks' => 3, 'views' => 39], $pages[0]);
        $this->assertStringContainsString('LIMIT 20', $log[0][0]);
        $this->assertStringContainsString('path IN (', $log[1][0]);
    }

    private function hit(array $fields, string $ip = self::IP, string $ua = self::UA): string
    {
        return $this->container['footfallIngest']->record(json_encode($fields + ['s' => $this->publicId, 'h' => 'example.com', 'p' => '/']), ['HTTP_USER_AGENT' => $ua], $ip, self::NOW);
    }

    private function beacon(array $fields, string $path = '/'): string
    {
        return $this->hit(['p' => $path, 'x' => 1] + $fields);
    }
}
