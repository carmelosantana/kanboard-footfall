<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Limits;

final class AppIngestTest extends FootfallTestCase
{
    private const NOW = 1797116400;
    private const IP = '198.51.100.42';

    private int $projectId;
    private int $appId;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectId = $this->project();
        $this->appId = $this->sites->create($this->projectId, 'Phone app', '', self::NOW, 'app');
        $this->key = $this->sites->find($this->projectId, $this->appId)['app_key'];
    }

    public function testABatchStoresScreensAndEventsWithTheAppsSystemFields(): void
    {
        [$status, $body] = $this->send([
            'system' => ['os' => 'iOS', 'osVersion' => '18.2', 'appVersion' => '2.3.0', 'model' => 'iPhone16,2', 'locale' => 'de-AT', 'debug' => false],
            'events' => [
                ['type' => 'screen', 'name' => '/home', 'ts' => (self::NOW - 30) * 1000],
                ['type' => 'event', 'name' => 'purchase', 'screen' => '/cart', 'props' => ['plan' => 'pro', 'revenue' => 9.5], 'ts' => (self::NOW + 999) * 1000],
                ['type' => 'screen', 'name' => '/old', 'ts' => (self::NOW - 86400) * 1000],
            ],
        ]);
        $this->assertSame([202, ['accepted' => 3, 'rejected' => 0]], [$status, $body]);
        $rows = $this->container['db']->table('footfall_events')->asc('id')->findAll();
        $this->assertSame(
            [['/home', 0, '', self::NOW - 30], ['/cart', 1, 'purchase', self::NOW], ['/old', 0, '', self::NOW - 3600]],
            array_map(static fn (array $r): array => [$r['path'], (int) $r['kind'], $r['name'], (int) $r['ts']], $rows),
            'Timestamps are clamped to the last hour and never the future.'
        );
        $row = $rows[1];
        $this->assertSame(['iOS', '2.3.0', 'iPhone16,2', 'de', 'mobile', 0, ''], [$row['os'], $row['app_version'], $row['model'], $row['lang'], $row['device'], (int) $row['debug'], $row['hostname']]);
        $this->assertSame(1, count(array_unique(array_column($rows, 'visit'))), 'One visit: the same person within 30 minutes.');
        $this->assertSame('pro', $this->container['db']->table('footfall_props')->eq('pkey', 'plan')->findOneColumn('pvalue'));
    }

    public function testDevicesFollowTheModelAndDebugBuildsAreMarked(): void
    {
        foreach ([['iPad13,4', 'iPadOS', 'tablet'], ['Pixel 9', 'Android', 'mobile'], ['MacBookPro18,1', 'macOS', 'desktop'], ['', 'Windows', 'desktop']] as [$model, $os, $device]) {
            $this->send(['system' => ['os' => $os, 'model' => $model, 'appVersion' => '1.0', 'debug' => true], 'events' => [['type' => 'screen', 'name' => '/x']]]);
            $row = $this->container['db']->table('footfall_events')->desc('id')->findOne();
            $this->assertSame([$device, 1], [$row['device'], (int) $row['debug']], $model);
        }
    }

    public function testRefusalsTellTheClientWhetherToDropOrRetry(): void
    {
        $event = ['type' => 'screen', 'name' => '/home'];
        $this->assertSame(401, $this->send(['events' => [$event]], 'FF-A-aaaaaaaaaaaaaaaaaaaa')[0]);
        $this->assertSame(401, $this->send(['events' => [$event]], '')[0]);
        $this->assertSame(400, $this->send(['events' => array_fill(0, 26, $event)])[0]);
        $this->assertSame(400, $this->send(['events' => 'x'])[0]);
        $this->assertSame(400, $this->raw('{nope')[0]);
        $this->assertSame(413, $this->raw(str_repeat(' ', 16385))[0]);
        $this->assertSame([202, ['accepted' => 1, 'rejected' => 2]], $this->send(['events' => [$event, ['type' => 'screen'], ['type' => 'teleport', 'name' => 'x']]]));
        $this->assertSame(405, $this->container['footfallUmami']->handle('GET', '/api/app', [], '', [], self::IP, self::NOW)['status']);

        $this->assertTrue($this->sites->setEnabled($this->projectId, $this->appId, false));
        $this->assertSame([202, ['accepted' => 0, 'rejected' => 1]], $this->send(['events' => [$event]]), 'A paused app drops quietly.');
        $web = $this->sites->create($this->projectId, 'Web', 'example.com', self::NOW);
        $this->assertSame('', $this->sites->find($this->projectId, $web)['app_key']);
    }

    public function testRateLimitsHoldAcrossABatch(): void
    {
        $events = array_fill(0, 25, ['type' => 'screen', 'name' => '/feed']);
        $this->assertSame([202, ['accepted' => 25, 'rejected' => 0]], $this->send(['events' => $events]));
        $this->assertSame([202, ['accepted' => 25, 'rejected' => 0]], $this->send(['events' => $events]));
        $this->assertSame([202, ['accepted' => 10, 'rejected' => 15]], $this->send(['events' => $events]), 'The 60 a minute limit counts within the batch.');
        $this->assertSame(429, $this->send(['events' => $events])[0], 'Nothing stored, all for rate: try later.');
        $this->assertSame(60, $this->container['db']->table('footfall_events')->count());
        $this->assertSame(40, (int) $this->container['db']->table('footfall_drops')->eq('site_id', $this->appId)->eq('reason', 'rate')->findOneColumn('hits'));
    }

    public function testBackdatedEventsAndChangingDevicesDoNotEscapeTheLimits(): void
    {
        $old = array_fill(0, 25, ['type' => 'screen', 'name' => '/feed', 'ts' => (self::NOW - 120) * 1000]);
        foreach (range(1, 4) as $i) {
            $this->send(['events' => $old]);
        }
        $this->assertSame(60, $this->container['db']->table('footfall_events')->count(), 'Counted when received, not when they say they happened.');
        foreach (range(1, 30) as $i) {
            $this->send(['events' => $old, 'system' => ['model' => 'M'.$i]]);
        }
        // 100 arrived from the first device (60 kept), so the address had 200 left.
        $this->assertSame(260, $this->container['db']->table('footfall_events')->count(), 'One address, whatever device it claims.');
    }

    public function testRefusedRequestsLeaveNoLimiterRowsBehind(): void
    {
        $one = [['type' => 'screen', 'name' => '/feed']];
        $db = $this->container['db'];
        foreach (range(1, 400) as $i) {
            $this->send(['events' => $one, 'system' => ['appVersion' => '1.'.$i]]);
        }
        $this->assertSame(Limits::SENDER_PER_MINUTE, $db->table('footfall_events')->count());
        $this->assertLessThanOrEqual(Limits::SENDER_PER_MINUTE + 2, $db->table('footfall_rate')->count(), 'One row per admitted device, one for the address, one for the site.');

        foreach (range(1, 700) as $i) {
            $this->container['footfallUmami']->handle('POST', '/api/app', [], json_encode(['events' => $one]), ['HTTP_APP_KEY' => $this->key, 'HTTP_USER_AGENT' => 'okhttp/4.12'],
                '203.0.'.intdiv($i, 250).'.'.($i % 250 + 1), self::NOW);
        }
        $this->assertSame(Limits::SITE_PER_MINUTE, $db->table('footfall_events')->count());
        $this->assertLessThanOrEqual(2 * Limits::SITE_PER_MINUTE + 2, $db->table('footfall_rate')->count(), 'Once the site is full, new addresses add nothing.');
    }

    public function testAnIpv6NetworkIsOneSender(): void
    {
        $ingest = $this->container['footfallIngest'];
        $sender = fn (string $ip): string => $ingest->sender($this->appId, $ip, self::NOW);
        $this->assertSame($sender('2001:db8:1:2::1'), $sender('2001:db8:1:2:ffff::9'));
        $this->assertNotSame($sender('2001:db8:1:2::1'), $sender('2001:db8:1:3::1'));
        $this->assertNotSame($sender('::ffff:198.51.100.1'), $sender('::ffff:198.51.100.2'));
        $this->assertNotSame($sender('198.51.100.1'), $sender('198.51.100.2'));
    }

    /** @return array{int, mixed} */
    private function send(array $payload, ?string $key = null): array
    {
        return $this->raw(json_encode($payload), $key);
    }

    /** @return array{int, mixed} */
    private function raw(string $body, ?string $key = null): array
    {
        $reply = $this->container['footfallUmami']->handle('POST', '/api/app', [], $body, ['HTTP_APP_KEY' => $key ?? $this->key, 'HTTP_USER_AGENT' => 'okhttp/4.12'], self::IP, self::NOW);
        return [$reply['status'], json_decode($reply['body'], true)];
    }
}
