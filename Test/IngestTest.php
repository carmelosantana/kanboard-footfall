<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Geo\Lookup;
use Kanboard\Plugin\Footfall\Model\Ingest;

final class IngestTest extends FootfallTestCase
{
    private const NOW = 1797116400;
    private const IP = '198.51.100.42';
    private const UA = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/120.0';

    private Ingest $ingest;
    private int $projectId;
    private int $siteId;
    private string $publicId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ingest = new Ingest($this->container);
        $this->projectId = $this->project();
        $this->siteId = $this->sites->create($this->projectId, 'Site', 'example.com', self::NOW);
        $this->publicId = $this->sites->find($this->projectId, $this->siteId)['public_id'];
    }

    public function testStoresOnlyNormalizedViewFields(): void
    {
        $this->assertInstanceOf(Ingest::class, $this->container['footfallIngest']);
        $this->assertInstanceOf(Lookup::class, $this->container['footfallLookup']);
        $this->assertSame('stored', $this->record(['p' => '/pricing?x=1#top', 'r' => 'News.Example']));
        $rows = $this->events();
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('/pricing', $row['path']);
        $this->assertSame('news.example', $row['source']);
        $this->assertSame(0, (int) $row['kind']);
        $this->assertSame('', $row['name']);
        $this->assertSame('desktop', $row['device']);
        $this->assertSame('Firefox', $row['browser']);
        $this->assertSame(20261212, (int) $row['day']);
        $this->assertSame(self::NOW, (int) $row['ts']);
    }

    public function testTheWebsiteIdOfAnUmamiTagNamesTheSiteToo(): void
    {
        $uuid = $this->sites->find($this->projectId, $this->siteId)['uuid'];
        $body = json_encode(['s' => $uuid, 'h' => 'example.com', 'p' => '/', 'k' => 1, 'l' => 'de-AT', 'w' => 1440, 'u' => ['medium' => 'cpc']]);
        $this->assertSame('stored', $this->ingest->record($body, ['HTTP_USER_AGENT' => self::UA], self::IP, self::NOW));
        $row = $this->events()[0];
        $this->assertSame([$this->siteId, 'de', 'cpc'], [(int) $row['site_id'], $row['lang'], $row['utm_medium']]);
        $this->assertSame('Paid other', $row['channel'], 'A click id with a cpc medium counts as paid.');
    }

    public function testSourcesAndPaths(): void
    {
        $path = '/'.str_repeat('界', 100);
        foreach ([
            [['q' => 'news-letter', 'r' => 'news.example'], '/pricing', 'news.example', 'news-letter'],
            [['q' => 'a b', 'r' => 'News.Example'], '/pricing', 'news.example', 'a b'],
            [['q' => "news\n"], '/pricing', '', 'news'],
            [['r' => 'WWW.Example.Com'], '/pricing', ''],
            [['r' => 'https://news.example/path'], '/pricing', 'news.example'],
            [['r' => 'www.news.example'], '/pricing', 'news.example'],
            [['p' => "/a\n\tb\u{0085}c#top?x=1"], '/abc', ''],
            [['p' => '/article   ?q=1'], '/article', ''],
            [['p' => '/'.str_repeat('x', 253).' tail'], '/'.str_repeat('x', 253), ''],
            [['p' => $path], '/'.str_repeat('界', 84), ''],
        ] as $case) {
            [$fields, $expectedPath, $expectedSource] = $case;
            $this->assertSame('stored', $this->record($fields));
            $row = array_slice($this->events(), -1)[0];
            $this->assertSame($expectedPath, $row['path']);
            $this->assertSame($expectedSource, $row['source']);
            $this->assertSame($case[3] ?? '', $row['utm_source']);
            $this->assertLessThanOrEqual(255, strlen($row['path']));
            $this->assertTrue(mb_check_encoding($row['path'], 'UTF-8'));
        }
    }

    public function testRequiresMatchingHostAndOrigin(): void
    {
        $this->assertSame('stored', $this->record(['h' => 'WWW.Example.Com'], ['HTTP_ORIGIN' => 'https://www.example.com:8443']));
        $this->assertSame('domain', $this->record(['h' => 'other.example']));
        $this->assertSame('domain', $this->record([], ['HTTP_ORIGIN' => 'https://other.example']));
        $this->assertSame('domain', $this->record([], ['HTTP_ORIGIN' => 'null']));
        $this->assertSame('domain', $this->record([], ['HTTP_ORIGIN' => 'https://www.example.com']));
        $this->assertSame('domain', $this->record([], ['HTTP_ORIGIN' => '//example.com']));
        $this->assertSame('domain', $this->record(['h' => 'example.com:443']));
        $this->assertSame('domain', $this->record([], ['HTTP_ORIGIN' => '']));
        $this->assertSame(7, $this->drops('domain', $this->siteId));
        $this->assertCount(1, $this->events());
    }

    public function testRejectsInvalidBodiesAndFields(): void
    {
        foreach ([
            str_repeat(' ', 8193),
            '['.$this->body().']',
            '{"s":["x"]}',
            '{"h":"example.com","p":"/"}',
            $this->body(['r' => ['news.example']]),
            $this->body(['q' => null]),
            $this->body(['n' => false]),
            $this->body(['p' => "/bad\0path"]),
            $this->body(['extra' => ['value' => "bad\0"]]),
            $this->body(["bad\0" => 'value']),
            str_replace('/pricing', "/bad\xff", $this->body()),
            str_replace('/pricing', "/bad\0", $this->body()),
        ] as $body) {
            $this->assertSame('body', $this->ingest->record($body, ['HTTP_USER_AGENT' => self::UA], self::IP, self::NOW));
        }
        // No site to name: an anonymous sender must not be able to cause a database write.
        $this->assertSame(0, $this->container['db']->table('footfall_drops')->count());

        $this->assertSame('body', $this->record(['p' => 'javascript:alert(1)']));
        $this->assertSame('body', $this->record(['n' => '']));
        $this->assertSame('body', $this->record(['n' => '!!!']));
        // A malformed body is refused before the site is looked up, so it is not tallied.
        $this->assertSame('body', $this->record(['d' => ['a', 'list']]));
        $this->assertSame(3, $this->drops('body', $this->siteId));
        $this->assertSame([], $this->events());

        // A name outside the charset is cleaned rather than losing the whole hit.
        foreach (['signup' => 'signup', 'sign up!' => 'sign up', 'signup ' => 'signup', str_repeat('a', 65) => str_repeat('a', 64)] as $sent => $stored) {
            $this->assertSame('stored', $this->record(['n' => (string) $sent]));
            $row = array_slice($this->events(), -1)[0];
            $this->assertSame(1, (int) $row['kind']);
            $this->assertSame($stored, $row['name']);
        }
    }

    public function testDropsUnknownAndDisabledSitesBeforeCheckingDomain(): void
    {
        $unknownId = str_repeat($this->publicId[0] === 'x' ? 'y' : 'x', 16);
        $this->assertSame('site', $this->record(['s' => $unknownId, 'h' => 'wrong.example']));
        $this->assertSame(0, $this->container['db']->table('footfall_drops')->count());
        $this->assertTrue($this->sites->setEnabled($this->projectId, $this->siteId, false));
        $this->assertSame('site', $this->record(['h' => 'wrong.example']));
        $this->assertSame(1, $this->drops('site', $this->siteId));
        $this->assertSame([], $this->events());
    }

    public function testPrivacySignalsPrecedeBotsAndFieldValidation(): void
    {
        $bot = ['HTTP_USER_AGENT' => 'Googlebot'];
        $this->assertSame('dnt', $this->record(['p' => 'invalid'], ['HTTP_DNT' => '1'] + $bot));
        $this->assertSame('dnt', $this->record([], ['HTTP_SEC_GPC' => '1']));
        $this->assertSame(2, $this->drops('dnt', $this->siteId));
        $this->assertSame('bot', $this->record(['n' => 'sign up!'], $bot));
        $this->assertSame('bot', $this->record([], ['HTTP_USER_AGENT' => '']));
        $this->assertSame(2, $this->drops('bot', $this->siteId));
        $this->assertSame([], $this->events());
    }

    public function testSiteRateCap(): void
    {
        for ($i = 0; $i < 600; ++$i) {
            $this->assertSame('stored', $this->record([], [], '2001:db8::'.dechex($i)));
        }
        $this->assertSame('rate', $this->record());
        $this->assertSame(1, $this->drops('rate', $this->siteId));
        $this->assertCount(600, $this->events());
    }

    public function testVisitorRateCap(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            $this->assertSame('stored', $this->record());
        }
        $this->assertSame('rate', $this->record());
        $this->assertSame('stored', $this->record([], [], '198.51.100.43'));
        $this->assertCount(61, $this->events());
        $this->assertSame(1, $this->drops('rate', $this->siteId));
        $this->assertSame('stored', $this->record([], [], self::IP, self::NOW + 60));
    }

    public function testVisitorUsesSiteAndDailySaltWithoutStoringIpOrUserAgent(): void
    {
        $visitor = $this->ingest->visitor($this->siteId, self::IP, self::UA, self::NOW);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $visitor);
        $this->assertSame($visitor, $this->ingest->visitor($this->siteId, self::IP, self::UA, self::NOW + 1));
        $other = $this->sites->create($this->projectId, 'Other', 'other.example', self::NOW);
        $this->assertNotSame($visitor, $this->ingest->visitor($other, self::IP, self::UA, self::NOW));

        $db = $this->container['db'];
        $salts = $db->table('footfall_salts')->findAll();
        $this->assertCount(1, $salts);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $salts[0]['salt']);
        $this->assertSame(substr(hash('sha256', $salts[0]['salt'].$this->siteId.self::IP.self::UA), 0, 32), $visitor);

        $this->assertSame('stored', $this->record());
        $this->assertSame($visitor, $this->events()[0]['visitor']);
        foreach (['footfall_sites', 'footfall_events', 'footfall_daily', 'footfall_salts', 'footfall_drops', 'footfall_state'] as $table) {
            foreach ($db->table($table)->findAll() as $row) {
                foreach ($row as $value) {
                    $this->assertStringNotContainsString(self::IP, (string) $value);
                    $this->assertStringNotContainsString(self::UA, (string) $value);
                }
            }
        }
    }

    public function testTheFirstHitOfANewDayDeletesOlderSalts(): void
    {
        $visitor = $this->ingest->visitor($this->siteId, self::IP, self::UA, self::NOW);
        $this->ingest->visitor($this->siteId, self::IP, self::UA, self::NOW - 86400);
        $salts = $this->container['db']->table('footfall_salts');
        $this->assertSame(2, $salts->count());

        $next = $this->ingest->visitor($this->siteId, self::IP, self::UA, self::NOW + 86400);
        $this->assertNotSame($visitor, $next);
        $this->assertSame(['20261213'], array_map('strval', $this->container['db']->table('footfall_salts')->findAllByColumn('day')));
        $this->assertSame($next, $this->ingest->visitor($this->siteId, self::IP, self::UA, self::NOW + 86401));
    }

    public function testHeaderCountrySource(): void
    {
        $this->assertSame('stored', $this->record([], ['HTTP_CF_IPCOUNTRY' => 'de']));
        $this->container['footfallState']->set('geo_active', 'header');
        foreach ([
            ['HTTP_CF_IPCOUNTRY' => 'de'],
            ['HTTP_CF_IPCOUNTRY' => 'XX'],
            ['HTTP_CF_IPCOUNTRY' => 'T1'],
            ['HTTP_CF_IPCOUNTRY' => "de\n"],
            ['HTTP_CF_IPCOUNTRY' => ['de']],
            ['HTTP_CLOUDFRONT_VIEWER_COUNTRY' => 'fr'],
        ] as $headers) {
            $this->assertSame('stored', $this->record([], $headers));
        }
        $this->assertSame(['', 'DE', '', '', '', '', 'FR'], array_column($this->events(), 'country'));
    }

    public function testStoresTheNewDimensionsAndCampaigns(): void
    {
        $ua = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 Version/18.2 Mobile/15E148 Safari/604.1';
        $this->assertSame('stored', $this->record([
            'h' => 'www.example.com',
            'r' => 'chatgpt.com',
            'u' => ['source' => 'newsletter', 'medium' => 'email', 'campaign' => 'w26', 'content' => 'hero', 'term' => 'x', 'junk' => 'y'],
            'k' => 1,
            'l' => 'de-AT',
            'w' => 390,
            't' => 'variant-a',
            'i' => 'Pricing – Shop',
        ], ['HTTP_USER_AGENT' => $ua]));
        $row = $this->events()[0];
        $this->assertSame('chatgpt.com', $row['source']);
        $this->assertSame(['newsletter', 'email', 'w26', 'hero', 'x'], [$row['utm_source'], $row['utm_medium'], $row['utm_campaign'], $row['utm_content'], $row['utm_term']]);
        $this->assertSame('Paid other', $row['channel']);
        $this->assertSame('de', $row['lang']);
        $this->assertSame('<768', $row['screen']);
        $this->assertSame('iOS', $row['os']);
        $this->assertSame('phone', $row['device']);
        $this->assertSame('variant-a', $row['tag']);
        $this->assertSame('www.example.com', $row['hostname']);
        $this->assertSame('', $row['title'], 'Titles are kept only when the site turns them on.');

        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['titles' => 1]));
        $this->assertSame('stored', $this->record(['i' => "Pricing\u{0007} – Shop", 'r' => 'google.com']));
        $row = array_slice($this->events(), -1)[0];
        $this->assertSame('Pricing – Shop', $row['title']);
        $this->assertSame('Organic search', $row['channel']);
    }

    public function testVisitsEndAfterThirtyQuietMinutes(): void
    {
        $this->assertSame('stored', $this->record());
        $this->assertSame('stored', $this->record([], [], self::IP, self::NOW + 1799));
        $this->assertSame('stored', $this->record([], [], self::IP, self::NOW + 1799 + 1801));
        $this->assertSame('stored', $this->record([], [], '198.51.100.43', self::NOW + 10));
        $visits = array_column($this->events(), 'visit');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $visits[0]);
        $this->assertSame($visits[0], $visits[1]);
        $this->assertNotSame($visits[1], $visits[2]);
        $this->assertNotSame($visits[0], $visits[3]);
    }

    public function testEventPropertiesAreStoredWithTheirEvent(): void
    {
        $this->assertSame('stored', $this->record(['n' => 'checkout', 'd' => ['revenue' => 19.99, 'currency' => 'USD', 'plan' => ['tier' => 'pro']]]));
        $event = $this->events()[0];
        $props = $this->container['db']->table('footfall_props')->eq('event_id', $event['id'])->asc('pkey')->findAll();
        $this->assertSame(['currency', 'plan.tier', 'revenue'], array_column($props, 'pkey'));
        $this->assertSame('19.99', $props[2]['pvalue']);
        $this->assertEqualsWithDelta(19.99, (float) $props[2]['pnum'], 0.0001);

        $this->assertSame('stored', $this->record(['d' => ['ignored' => 'on a page view']]));
        $this->assertSame(3, $this->container['db']->table('footfall_props')->count());
    }

    public function testExcludedPathsAreDroppedAndTallied(): void
    {
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['exclude' => "/checkin/*\n/admin"]));
        $this->assertSame('exclude', $this->record(['p' => '/checkin/token-123']));
        $this->assertSame('exclude', $this->record(['p' => '/admin/users']));
        $this->assertSame('stored', $this->record(['p' => '/checkin']));
        $this->assertSame(2, $this->drops('exclude', $this->siteId));
    }

    public function testHitsFromExcludedCountriesAreDroppedAndTallied(): void
    {
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['exclude' => "/admin\nde\nGermany\nNL"]));
        $this->assertSame("/admin\nDE\nNL", $this->sites->find($this->projectId, $this->siteId)['exclude'], 'Codes are kept upper-case; names are dropped.');
        $this->container['footfallState']->set('geo_active', 'header');
        $this->assertSame('exclude', $this->record([], ['HTTP_CF_IPCOUNTRY' => 'DE']));
        $this->assertSame('exclude', $this->record([], ['HTTP_CF_IPCOUNTRY' => 'nl']));
        $this->assertSame('stored', $this->record([], ['HTTP_CF_IPCOUNTRY' => 'FR']));
        $this->assertSame('stored', $this->record([]), 'An unknown country is never excluded.');
        $this->assertSame(2, $this->drops('exclude', $this->siteId));
    }

    public function testHostileEventPropertiesNeitherStopTheRollupNorBreakThePages(): void
    {
        $other = $this->sites->create($this->projectId, 'Other', 'other.example', self::NOW);
        $long = str_repeat('v', 240);
        $hostile = [
            ['revenue' => 1, 'currency' => 'aaaaaaa€'],
            ['revenue' => 9e16, 'currency' => 'AAAAAAAA1'],
            ['revenue' => 9e16, 'currency' => 'AAAAAAAA2'],
            ['revenue' => 1e308, 'currency' => 'USD'],
            ['revenue' => 1e308, 'currency' => 'USD'],
            ['revenue' => 999999999, 'currency' => 'USD'],
            ['revenue' => 1, 'currency' => '123'],
            ['plan' => $long.'  '.str_repeat('x', 20)],
            ['plan' => $long.'      '.str_repeat('y', 20)],
        ];
        foreach ([self::NOW, self::NOW + 86400] as $now) {
            foreach ($hostile as $props) {
                $this->assertSame('stored', $this->record(['n' => 'x', 'd' => $props], [], self::IP, $now));
            }
        }
        $this->assertSame('stored', $this->ingest->record(json_encode(['s' => $this->sites->byId($other)['public_id'], 'h' => 'other.example', 'p' => '/']),
            ['HTTP_USER_AGENT' => self::UA], self::IP, self::NOW));

        $site = $this->sites->byId($this->siteId);
        $build = fn (int $now) => array_map(fn (string $view): array => $this->container['footfallDashboard']->build($site, ['view' => $view, 'range' => '7d'], $now), ['brief', 'outcomes']);
        $this->assertSame(['', 'USD'], array_keys($build(self::NOW + 86400)[0]['revenue']));

        $stats = $this->container['footfallStats'];
        $later = self::NOW + 3 * 86400;
        $this->assertSame('done', $stats->maintain($later, time() + 60)['status']);
        foreach ([[$this->siteId, 20261212], [$this->siteId, 20261213], [$other, 20261212]] as [$id, $day]) {
            $this->assertTrue($stats->isRolled($id, $day), "$id $day");
        }
        $this->assertEqualsWithDelta(1999999998.0, $build($later)[0]['revenue']['USD'], 0.01);
        $stats->maintain(self::NOW + 40 * 86400, time() + 60);
        $this->assertSame([], $this->events(), 'Raw hits still age out.');
    }

    public function testStoredTotalsTooLargeToAddUpStillRead(): void
    {
        foreach ([20261210, 20261211] as $day) {
            foreach ([['total', '', 0], ['revenue', 'USD', PHP_INT_MAX - 5]] as [$dim, $label, $value]) {
                $this->assertTrue($this->container['db']->table('footfall_daily')->insert(['site_id' => $this->siteId, 'day' => $day, 'dim' => $dim, 'label' => $label,
                    'views' => 0, 'visitors' => 0, 'visits' => 0, 'bounces' => 0, 'seconds' => 0, 'value' => $value]));
            }
        }
        $page = $this->container['footfallDashboard']->build($this->sites->byId($this->siteId), ['view' => 'brief', 'range' => '7d'], self::NOW);
        $this->assertGreaterThan(1e17, $page['revenue']['USD']);
    }

    public function testOneFailingDayDoesNotStopHousekeepingForTheOthers(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('The failure is staged with a SQLite trigger.');
        }
        $other = $this->sites->create($this->projectId, 'Other', 'other.example', self::NOW);
        $this->assertSame('stored', $this->record());
        $this->assertSame('stored', $this->ingest->record(json_encode(['s' => $this->sites->byId($other)['public_id'], 'h' => 'other.example', 'p' => '/']),
            ['HTTP_USER_AGENT' => self::UA], self::IP, self::NOW));
        $this->container['db']->getConnection()->exec('CREATE TRIGGER refuse BEFORE INSERT ON footfall_daily WHEN NEW.site_id = '.$this->siteId." BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $result = $this->container['footfallStats']->maintain(self::NOW + 40 * 86400, time() + 60);
        $this->assertSame('done', $result['status']);
        $this->assertStringContainsString('1 day could not be totalled', $result['summary']);
        $this->assertTrue($this->container['footfallStats']->isRolled($other, 20261212));
        $this->assertSame([$this->siteId], array_map('intval', array_column($this->events(), 'site_id')), 'The other site is pruned; the failed day waits for a later run.');
    }

    private function body(array $fields = []): string
    {
        return json_encode($fields + ['s' => $this->publicId, 'h' => 'example.com', 'p' => '/pricing'], JSON_THROW_ON_ERROR);
    }

    private function record(array $fields = [], array $headers = [], string $ip = self::IP, int $now = self::NOW): string
    {
        return $this->ingest->record($this->body($fields), $headers + ['HTTP_USER_AGENT' => self::UA], $ip, $now);
    }

    private function events(): array
    {
        return $this->container['db']->table('footfall_events')->orderBy('id')->findAll();
    }

    private function drops(string $reason, int $siteId): int
    {
        return (int) $this->container['db']->table('footfall_drops')
            ->eq('site_id', $siteId)->eq('day', 20261212)->eq('reason', $reason)->findOneColumn('hits');
    }
}
