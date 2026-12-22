<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Umami;

final class UmamiReadApiTest extends FootfallTestCase
{
    // 2026-12-12 20:00 UTC.
    private const NOW = 1797105600;

    private Umami $umami;
    private int $siteId;
    private string $uuid;
    private string $otherUuid;
    private string $token;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->umami = $this->container['footfallUmami'];
        $projectId = $this->project('Shop');
        $hidden = $this->project('Hidden');
        $this->siteId = $this->sites->create($projectId, 'Shop', 'shop.test', self::NOW - 86400 * 40);
        $this->uuid = $this->sites->byId($this->siteId)['uuid'];
        $this->otherUuid = $this->sites->byId($this->sites->create($hidden, 'Hidden', 'hidden.test', self::NOW))['uuid'];
        $this->userId = $this->login('viewer');
        $this->member($projectId, $this->userId);
        $this->token = $this->container['footfallKeys']->create($this->userId, 'Grafana', self::NOW);

        // Today: visitor 1 views /pricing then /checkout (one visit), visitor 2 bounces on /pricing from google.
        $this->hit(self::NOW - 600, 1, '/pricing', 'google.com', 'v1');
        $this->hit(self::NOW - 540, 1, '/checkout', '', 'v1');
        $this->hit(self::NOW - 120, 2, '/pricing', 'google.com', 'v2');
        // Yesterday, for the comparison.
        $this->hit(self::NOW - 86400, 3, '/', '', 'v3');
    }

    public function testKeysAreShownOnceAndStoredOnlyAsAHash(): void
    {
        $this->assertMatchesRegularExpression('/\Aumami_[A-Za-z0-9]{40}\z/', $this->token);
        $keys = $this->container['footfallKeys'];
        $row = $keys->forUser($this->userId)[0];
        $this->assertSame('Grafana', $row['name']);
        $this->assertSame(substr($this->token, -4), substr($row['hint'], -4));
        $this->assertArrayNotHasKey('hash', $row);
        $this->assertSame(hash('sha256', $this->token), $this->container['db']->table('footfall_keys')->findOneColumn('hash'));
        $this->assertSame($this->userId, $keys->userFor($this->token, self::NOW));
        $this->assertNull($keys->userFor($this->token.'x', self::NOW));
        $this->assertNull($keys->userFor('', self::NOW));

        $this->assertFalse($keys->remove($this->userId + 1, (int) $row['id']), 'Only the owner revokes a key.');
        $this->assertTrue($keys->remove($this->userId, (int) $row['id']));
        $this->assertNull($keys->userFor($this->token, self::NOW));
        $this->assertSame(401, $this->get('/api/websites')['status']);
    }

    public function testEveryReadNeedsAValidKey(): void
    {
        $this->assertSame(401, $this->get('/api/websites', [], null)['status']);
        $this->assertSame(401, $this->get('/api/websites', [], 'umami_nope')['status']);
        $this->assertSame(['message' => 'Unauthorized'], $this->get('/api/me', [], null)['body']);
    }

    public function testDisabledUsersKeysStopWorking(): void
    {
        $this->container['userModel']->disable($this->userId);
        $this->assertSame(401, $this->get('/api/websites')['status']);
    }

    public function testWebsitesListsOnlyVisibleSitesByUuid(): void
    {
        $reply = $this->get('/api/websites');
        $this->assertSame(200, $reply['status']);
        $this->assertSame(1, $reply['body']['count']);
        $site = $reply['body']['data'][0];
        $this->assertSame($this->uuid, $site['id']);
        $this->assertSame('Shop', $site['name']);
        $this->assertSame('shop.test', $site['domain']);

        $this->assertSame($this->uuid, $this->get('/api/websites/'.$this->uuid)['body']['id']);
        $this->assertSame(404, $this->get('/api/websites/'.$this->otherUuid)['status']);
        $this->assertSame(404, $this->get('/api/websites/'.$this->otherUuid.'/stats')['status']);
        $this->assertSame('viewer', $this->get('/api/me')['body']['user']['username']);
    }

    public function testStatsAlwaysCarriesAComparison(): void
    {
        $body = $this->get('/api/websites/'.$this->uuid.'/stats', $this->today())['body'];
        $five = ['pageviews', 'visitors', 'visits', 'bounces', 'totaltime'];
        $this->assertSame([...$five, 'comparison'], array_keys($body));
        $this->assertSame([3, 2, 2, 1, 60], array_values(array_slice($body, 0, 5)));
        $this->assertSame($five, array_keys($body['comparison']));
        $this->assertSame(1, $body['comparison']['pageviews'], 'prev compares against yesterday');
    }

    public function testFiltersUseUmamiNamesAndTheEqPrefix(): void
    {
        $stats = $this->get('/api/websites/'.$this->uuid.'/stats', $this->today() + ['referrer' => 'eq.google.com'])['body'];
        $this->assertSame(2, $stats['visitors']);
        $stats = $this->get('/api/websites/'.$this->uuid.'/stats', $this->today() + ['path' => '/checkout'])['body'];
        $this->assertSame(1, $stats['pageviews']);

        $refused = $this->get('/api/websites/'.$this->uuid.'/stats', $this->today() + ['path' => 'c.pric']);
        $this->assertSame(400, $refused['status']);
        $this->assertStringContainsString('eq.', $refused['body']['message']);
    }

    public function testPageviewsAreBucketedSeries(): void
    {
        $body = $this->get('/api/websites/'.$this->uuid.'/pageviews', $this->today() + ['unit' => 'hour'])['body'];
        $this->assertSame(['pageviews', 'sessions'], array_keys($body));
        $this->assertSame(['x', 'y'], array_keys($body['pageviews'][0]));
        $this->assertSame(3, array_sum(array_column($body['pageviews'], 'y')));
        $this->assertSame(2, array_sum(array_column($body['sessions'], 'y')));
        $this->assertContains('2026-12-12 19:00:00', array_column($body['pageviews'], 'x'));

        $compared = $this->get('/api/websites/'.$this->uuid.'/pageviews', $this->today() + ['compare' => 'prev'])['body'];
        $this->assertSame(1, array_sum(array_column($compared['compare']['pageviews'], 'y')));
        $this->assertSame('2026-12-11', substr($compared['compare']['startDate'], 0, 10));
    }

    public function testMetricsRankByVisitorsWithUmamiTypeNames(): void
    {
        $paths = $this->get('/api/websites/'.$this->uuid.'/metrics', $this->today() + ['type' => 'path'])['body'];
        $this->assertSame([['x' => '/pricing', 'y' => 2], ['x' => '/checkout', 'y' => 1]], $paths);
        $referrers = $this->get('/api/websites/'.$this->uuid.'/metrics', $this->today() + ['type' => 'referrer'])['body'];
        $this->assertSame(['x' => 'google.com', 'y' => 2], $referrers[0]);
        $this->assertSame([['x' => '/pricing', 'y' => 2]], $this->get('/api/websites/'.$this->uuid.'/metrics', $this->today() + ['type' => 'path', 'limit' => '1'])['body']);
        $this->assertSame([], $this->get('/api/websites/'.$this->uuid.'/metrics', $this->today() + ['type' => 'city'])['body'], 'Footfall never stores cities.');
        $this->assertSame(400, $this->get('/api/websites/'.$this->uuid.'/metrics', $this->today() + ['type' => 'nope'])['status']);

        $expanded = $this->get('/api/websites/'.$this->uuid.'/metrics/expanded', $this->today() + ['type' => 'entry'])['body'];
        $this->assertSame(['name', 'pageviews', 'visitors', 'visits', 'bounces', 'totaltime'], array_keys($expanded[0]));
        $this->assertSame('/pricing', $expanded[0]['name']);
        $this->assertSame(2, $expanded[0]['visits']);
    }

    public function testActiveAndRealtime(): void
    {
        $this->assertSame(['visitors' => 1], $this->get('/api/websites/'.$this->uuid.'/active')['body']);
        $live = $this->get('/api/realtime/'.$this->uuid)['body'];
        $this->assertSame(['/pricing' => 2, '/checkout' => 1], $live['urls']);
        $this->assertSame(['google.com' => 2], $live['referrers']);
        $this->assertSame(['views' => 3, 'visitors' => 2, 'events' => 0, 'countries' => 0], $live['totals']);
        $this->assertSame(['views', 'visitors'], array_keys($live['series']));
    }

    public function testAShareTokenReadsOnlyItsSite(): void
    {
        $share = $this->sites->setShare((int) $this->sites->byId($this->siteId)['project_id'], $this->siteId, true);
        $server = ['HTTP_X_UMAMI_SHARE_TOKEN' => $share];
        $this->assertSame(200, $this->umami->handle('GET', '/api/websites/'.$this->uuid.'/stats', $this->today(), '', $server, '', self::NOW)['status']);
        $this->assertSame(404, $this->umami->handle('GET', '/api/websites/'.$this->otherUuid.'/stats', [], '', $server, '', self::NOW)['status']);
        $this->assertSame(401, $this->umami->handle('GET', '/api/websites', [], '', $server, '', self::NOW)['status']);
    }

    private function today(): array
    {
        $start = strtotime('2026-12-12 00:00 UTC') * 1000;
        return ['startAt' => (string) $start, 'endAt' => (string) (self::NOW * 1000)];
    }

    private function get(string $path, array $query = [], ?string $token = 'default'): array
    {
        $token = $token === 'default' ? $this->token : $token;
        $server = $token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $reply = $this->umami->handle('GET', $path, $query, '', $server, '', self::NOW);
        return ['status' => $reply['status'], 'body' => json_decode($reply['body'], true)];
    }

    private function hit(int $ts, int $visitor, string $path, string $source, string $visit): void
    {
        $this->assertNotFalse($this->container['db']->table('footfall_events')->insert([
            'site_id' => $this->siteId, 'ts' => $ts, 'day' => (int) gmdate('Ymd', $ts),
            'visitor' => sprintf('%032x', $visitor), 'visit' => str_pad($visit, 16, '0'), 'kind' => 0,
            'path' => $path, 'name' => '', 'source' => $source, 'device' => 'desktop', 'browser' => 'Firefox', 'country' => '',
        ]));
    }
}
