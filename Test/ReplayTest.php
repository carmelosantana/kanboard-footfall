<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Replay;

final class ReplayTest extends FootfallTestCase
{
    private const NOW = 1797116400;
    private const IP = '198.51.100.42';
    private const UA = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/120.0';
    private const ORIGIN = 'https://example.com';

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

    public function testAConsentingVisitorRecordsChunksInOrderAndContinuesOnTheNextPage(): void
    {
        $this->assertSame(403, $this->start()['status'], 'Replay is off until the owner turns it on.');
        $this->replay(true);
        $this->assertSame(403, $this->start()['status'], 'A recording needs a counted page view first.');
        $this->view('/pricing');

        $started = $this->start(['p' => '/pricing']);
        $this->assertSame(201, $started['status']);
        $token = json_decode($started['body'], true)['t'];
        $this->assertMatchesRegularExpression('~\A[0-9a-f]{32}\z~', $token);
        $row = $this->recording($token);
        $this->assertSame(['/pricing', 1, 'desktop', 'Firefox', 0, 0], [$row['entry'], (int) $row['pages'], $row['device'], $row['browser'], (int) $row['chunks'], (int) $row['bytes']]);
        $this->assertArrayNotHasKey('Set-Cookie', $started['headers']);

        $this->assertSame(204, $this->chunk(['t' => $token, 'q' => 0, 'd' => '[{"type":4,"timestamp":1}', 'm' => 1])['status']);
        $this->assertSame(204, $this->chunk(['t' => $token, 'q' => 1, 'd' => ',{"type":2,"timestamp":2}]', 'c' => 3, 'r' => 1])['status']);
        $this->assertSame(204, $this->chunk(['t' => $token, 'q' => 1, 'd' => 'retry'])['status'], 'A resent chunk is ignored.');
        $this->assertSame(409, $this->chunk(['t' => $token, 'q' => 5, 'd' => '[]'])['status'], 'A gap is refused.');
        $row = $this->recording($token);
        $this->assertSame([2, 51, 3, 1], [(int) $row['chunks'], (int) $row['bytes'], (int) $row['clicks'], (int) $row['rage']]);

        $events = $this->container['footfallReplay']->events((int) $row['id']);
        $this->assertSame([['type' => 4, 'timestamp' => 1, 'data' => []], ['type' => 2, 'timestamp' => 2, 'data' => []]], $events);

        $next = $this->start(['p' => '/checkout', 't' => $token]);
        $this->assertSame(0, json_decode($started['body'], true)['q']);
        $this->assertSame([200, ['t' => $token, 'q' => 2]], [$next['status'], json_decode($next['body'], true)], 'The same tab keeps its recording and numbering.');
        $this->assertSame(2, (int) $this->recording($token)['pages']);
    }

    public function testTheRecorderRefusesStrangersOversizedChunksAndStaleRecordings(): void
    {
        $this->replay(true);
        $this->view('/');
        $this->assertSame(403, $this->start([], ['HTTP_ORIGIN' => 'https://evil.test'])['status']);
        $this->assertSame(403, $this->start([], ['HTTP_DNT' => '1'])['status']);
        $this->assertSame(403, $this->start([], ['HTTP_USER_AGENT' => 'Googlebot/2.1'])['status']);
        $token = json_decode($this->start()['body'], true)['t'];

        $this->assertSame(403, $this->chunk(['t' => $token, 'q' => 0, 'd' => '[]'], ['HTTP_ORIGIN' => 'https://evil.test'])['status']);
        $this->assertSame(413, $this->chunk(['t' => $token, 'q' => 0, 'd' => str_repeat('a', Replay::CHUNK_MAX + 1)])['status']);
        $this->assertSame(404, $this->chunk(['t' => str_repeat('0', 32), 'q' => 0, 'd' => '[]'])['status']);
        $this->assertSame(400, $this->chunk(['t' => $token, 'q' => -1, 'd' => '[]'])['status']);
        $this->assertSame(413, $this->container['footfallUmami']->handle('POST', '/api/replay', [], str_repeat(' ', Replay::BODY_MAX + 1), $this->server(), self::IP, self::NOW)['status']);

        $this->container['db']->table('footfall_recordings')->eq('token', $token)->update(['bytes' => Replay::RECORDING_BYTES_MAX - 1]);
        $this->assertSame(413, $this->chunk(['t' => $token, 'q' => 0, 'd' => '[]'])['status'], 'The recording is full.');
        $this->container['db']->table('footfall_recordings')->eq('token', $token)->update(['bytes' => 0, 'last_at' => self::NOW - Replay::IDLE_SECONDS - 1]);
        $this->assertSame(410, $this->chunk(['t' => $token, 'q' => 0, 'd' => '[]'])['status'], 'An idle recording is over.');
        $this->assertSame(201, $this->start(['t' => $token])['status'], 'A stale token starts a new recording.');

        $this->container['configModel']->save(['footfall_replay_off' => '1']);
        $this->container['memoryCache']->flush();
        $this->assertSame(403, $this->start()['status'], 'The server kill switch stops every recording.');
    }

    public function testEveryChunkChecksTheDiskAndThePrivacySignals(): void
    {
        $this->replay(true);
        $this->view('/');
        $free = 300 * 1048576;
        $this->container['footfallFreeBytes'] = $this->container->protect(static function () use (&$free): int {
            return $free;
        });
        $token = json_decode($this->start()['body'], true)['t'];
        $this->assertSame(204, $this->chunk(['t' => $token, 'q' => 0, 'd' => '[]'])['status']);
        $free = Replay::FREE_MIN;
        $this->assertSame(507, $this->chunk(['t' => $token, 'q' => 1, 'd' => '[]'])['status'], 'The chunk itself would pass the floor.');
        $free = 300 * 1048576;
        $this->assertSame(403, $this->chunk(['t' => $token, 'q' => 1, 'd' => '[]'], ['HTTP_SEC_GPC' => '1'])['status']);
    }

    public function testExcludedPathsAreNotRecorded(): void
    {
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['replay' => true, 'exclude' => '/account/*']));
        $this->view('/');
        $token = json_decode($this->start()['body'], true)['t'];
        $this->assertSame(403, $this->start(['p' => '/account/billing', 't' => $token])['status']);
    }

    public function testPlaybackDropsUrlsTextAndAttributesARecorderShouldNeverHaveSent(): void
    {
        $this->replay(true);
        $this->view('/');
        $token = json_decode($this->start()['body'], true)['t'];
        $events = [
            ['type' => 4, 'timestamp' => 1, 'data' => ['href' => 'https://example.com/a?email=alice%40example.com#SECRET', 'width' => 800, 'height' => 600]],
            ['type' => 2, 'timestamp' => 2, 'data' => ['node' => ['type' => 0, 'id' => 1, 'childNodes' => [
                ['type' => 2, 'id' => 2, 'tagName' => 'a', 'attributes' => ['class' => 'btn', 'href' => '/u?t=SECRET', 'title' => 'SECRET', 'aria-label' => 'SECRET', 'data-user' => 'SECRET', 'onclick' => 'SECRET'],
                    'childNodes' => [['type' => 3, 'id' => 3, 'textContent' => 'SECRET x'], ['type' => 5, 'id' => 4, 'textContent' => 'SECRET']]],
                ['type' => 2, 'id' => 5, 'tagName' => 'style', 'attributes' => ['_cssText' => 'a{color:#123456;background:url(/i?t=SECRET)}'], 'childNodes' => []],
            ]], 'initialOffset' => ['top' => 0, 'left' => 0]]],
            ['type' => 3, 'timestamp' => 3, 'data' => ['source' => 0, 'texts' => [['id' => 3, 'value' => 'SECRET']], 'removes' => [], 'adds' => [],
                'attributes' => [['id' => 2, 'attributes' => ['class' => 'on', 'href' => '/?SECRET', 'style' => ['background' => 'url(/SECRET)', 'top' => false]]]]]],
            ['type' => 3, 'timestamp' => 4, 'data' => ['source' => 5, 'id' => 2, 'text' => 'SECRET', 'isChecked' => false]],
            ['type' => 5, 'timestamp' => 5, 'data' => ['tag' => 'SECRET']],
            ['type' => 3, 'timestamp' => 6, 'data' => ['source' => 11, 'payload' => ['SECRET']]],
            ['type' => 3, 'timestamp' => 7, 'data' => ['source' => 2, 'type' => 2, 'id' => 2, 'x' => 1, 'y' => 2]],
        ];
        $this->assertSame(204, $this->chunk(['t' => $token, 'q' => 0, 'd' => json_encode($events)])['status']);
        $out = $this->container['footfallReplay']->events((int) $this->recording($token)['id']);
        $json = json_encode($out, JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('SECRET', $json);
        $this->assertStringNotContainsString('alice', $json);
        $this->assertSame([4, 2, 3, 3, 3], array_column($out, 'type'));
        $this->assertSame('https://example.com/a', $out[0]['data']['href']);
        $this->assertStringContainsString('****** *', $json);
        $this->assertStringContainsString('a{color:#123456;background:none}', $json);
        $this->assertSame(['source' => 2, 'type' => 2, 'id' => 2, 'x' => 1, 'y' => 2], $out[4]['data']);
    }

    public function testEachSiteRecordsAtMostItsDailyCap(): void
    {
        $this->replay(true);
        $this->view('/');
        $db = $this->container['db'];
        for ($i = 0; $i < Replay::SITE_DAY_MAX; $i++) {
            $this->assertTrue($db->table('footfall_recordings')->insert($this->row(bin2hex(random_bytes(16)), self::NOW - 60)));
        }
        $this->assertSame(429, $this->start()['status']);
    }

    public function testSamplingIsStableForOneVisitor(): void
    {
        $this->replay(true);
        $this->view('/');
        $visitor = $this->container['footfallIngest']->visitor($this->siteId, self::IP, self::UA, self::NOW);
        $bucket = Replay::bucket($visitor);
        if ($bucket === 0) {
            $this->markTestSkipped('This visitor falls in the first bucket, so every sample includes it.');
        }
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['replay_sample' => $bucket]));
        $this->assertSame(204, $this->start()['status'], 'Outside the sample: nothing is recorded.');
        $this->assertSame(0, $this->container['db']->table('footfall_recordings')->count());
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['replay_sample' => $bucket + 1]));
        $this->assertSame(201, $this->start()['status']);
    }

    public function testStopDeletesTheRecordingAndItsChunks(): void
    {
        $this->replay(true);
        $this->view('/');
        $token = json_decode($this->start()['body'], true)['t'];
        $this->assertSame(204, $this->chunk(['t' => $token, 'q' => 0, 'd' => '[]'])['status']);
        $this->assertSame(204, $this->container['footfallUmami']->handle('POST', '/api/replay/stop', [], json_encode(['t' => $token]), $this->server(), self::IP, self::NOW)['status']);
        $this->assertSame(0, $this->container['db']->table('footfall_recordings')->count());
        $this->assertSame(0, $this->container['db']->table('footfall_chunks')->count());
    }

    public function testBrokenGroupsAreSkippedAndOldRecordingsArePruned(): void
    {
        $db = $this->container['db'];
        $this->assertTrue($db->table('footfall_recordings')->insert($this->row('a'.str_repeat('0', 31), self::NOW - 60) + ['chunks' => 3]));
        $id = (int) $db->table('footfall_recordings')->eq('token', 'a'.str_repeat('0', 31))->findOneColumn('id');
        foreach (['+[{"type":4', '.,"timestamp":1}]', '.[{"type":3,"timestamp":2,"data":"</script>"},{"type":1,"timestamp":3}]'] as $seq => $data) {
            $this->assertTrue($db->table('footfall_chunks')->insert(['recording_id' => $id, 'seq' => $seq, 'ts' => self::NOW, 'data' => $data]));
        }
        $this->assertTrue($db->table('footfall_chunks')->insert(['recording_id' => $id, 'seq' => 3, 'ts' => self::NOW, 'data' => '.[oops']));
        $this->assertSame([['type' => 4, 'timestamp' => 1, 'data' => []], ['type' => 1, 'timestamp' => 3, 'data' => []]], $this->container['footfallReplay']->events($id));

        $this->assertTrue($db->table('footfall_recordings')->insert($this->row('b'.str_repeat('0', 31), self::NOW - Replay::DAYS * 86400 - 1) + ['chunks' => 1]));
        $old = (int) $db->table('footfall_recordings')->eq('token', 'b'.str_repeat('0', 31))->findOneColumn('id');
        $this->assertTrue($db->table('footfall_chunks')->insert(['recording_id' => $old, 'seq' => 0, 'ts' => self::NOW, 'data' => '.[]']));
        $this->assertTrue($db->table('footfall_recordings')->insert($this->row('c'.str_repeat('0', 31), self::NOW - 2 * 86400)));
        $this->container['footfallReplay']->prune(self::NOW);
        $this->assertSame([$id], array_map('intval', $db->table('footfall_recordings')->findAllByColumn('id')), 'Old and empty recordings go.');
        $this->assertSame(0, $db->table('footfall_chunks')->eq('recording_id', $old)->count());
    }

    public function testTheTagAsksForTheRecorderOnlyWhenReplayIsOn(): void
    {
        $this->container['configModel']->save(['application_url' => 'https://kb.example/']);
        $this->container['memoryCache']->flush();
        $tag = fn (): string => $this->container['helper']->footfall->tag($this->sites->find($this->projectId, $this->siteId));
        $this->assertStringNotContainsString('data-replay', $tag());
        $this->replay(true);
        $this->assertStringContainsString(' data-replay ', $tag());
        $setup = $this->container['template']->render('Footfall:analytics/setup', ['site' => $this->sites->find($this->projectId, $this->siteId)]);
        $this->assertStringContainsString('footfall.replay.start()', $setup, 'The setup says how to start replay after consent.');
        $this->assertStringContainsString('footfall.replay.stop()', $setup);
        $this->container['configModel']->save(['footfall_replay_off' => '1']);
        $this->container['memoryCache']->flush();
        $this->assertStringNotContainsString('data-replay', $tag());
    }

    public function testPlaybackCleansStylesheetsAsTheRecorderDoes(): void
    {
        $scrub = new \Kanboard\Plugin\Footfall\Model\ReplayScrub();
        foreach (json_decode((string) file_get_contents(__DIR__.'/Support/replay-css.json'), true, 8, JSON_THROW_ON_ERROR) as [$css, $clean]) {
            $style = ['type' => 2, 'id' => 2, 'tagName' => 'style', 'attributes' => ['_cssText' => $css], 'childNodes' => [['type' => 3, 'id' => 3, 'textContent' => $css]]];
            $node = $scrub->event(['type' => 2, 'timestamp' => 1, 'data' => ['node' => $style]])['data']['node'];
            $rule = $scrub->event(['type' => 3, 'timestamp' => 1, 'data' => ['source' => 8, 'id' => 2, 'adds' => [['rule' => $css, 'index' => 0]]]])['data'];
            $adopted = $scrub->event(['type' => 3, 'timestamp' => 1, 'data' => ['source' => 15, 'id' => 1, 'styles' => [['styleId' => 1, 'rules' => [['rule' => $css]]]]]])['data'];
            $this->assertSame(array_fill(0, 4, $clean), [$node['attributes']['_cssText'], $node['childNodes'][0]['textContent'], $rule['adds'][0]['rule'], $adopted['styles'][0]['rules'][0]['rule']], $css);
        }
        $set = $scrub->event(['type' => 3, 'timestamp' => 1, 'data' => ['source' => 13, 'id' => 2, 'set' => ['property' => '--user', 'value' => 'Alice SECRET']]])['data']['set'];
        $this->assertSame(['property' => '--user', 'value' => ''], $set);
        $inline = $scrub->event(['type' => 3, 'timestamp' => 1, 'data' => ['source' => 0, 'attributes' => [['id' => 2, 'attributes' => ['style' => ['--user' => ['Alice SECRET', ''], '--c' => 'red', 'content' => '"SECRET"', 'top' => false]]]]]])['data'];
        $this->assertSame(['--user' => ['', ''], '--c' => 'red', 'content' => '""', 'top' => false], $inline['attributes'][0]['attributes']['style']);
    }

    private function replay(bool $on): void
    {
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['replay' => $on]));
    }

    private function view(string $path): void
    {
        $this->assertSame('stored', $this->container['footfallIngest']->record(json_encode(['s' => $this->publicId, 'h' => 'example.com', 'p' => $path]), ['HTTP_USER_AGENT' => self::UA], self::IP, self::NOW - 5));
    }

    private function server(array $extra = []): array
    {
        return $extra + ['HTTP_USER_AGENT' => self::UA, 'HTTP_ORIGIN' => self::ORIGIN];
    }

    private function start(array $fields = [], array $server = []): array
    {
        return $this->container['footfallUmami']->handle('POST', '/api/replay/start', [], json_encode($fields + ['s' => $this->publicId, 'h' => 'example.com', 'p' => '/']), $this->server($server), self::IP, self::NOW);
    }

    private function chunk(array $fields, array $server = []): array
    {
        return $this->container['footfallUmami']->handle('POST', '/api/replay', [], json_encode($fields), $this->server($server), self::IP, self::NOW);
    }

    private function recording(string $token): array
    {
        return $this->container['db']->table('footfall_recordings')->eq('token', $token)->findOne();
    }

    private function row(string $token, int $startedAt): array
    {
        return [
            'site_id' => $this->siteId, 'token' => $token, 'day' => (int) gmdate('Ymd', $startedAt), 'started_at' => $startedAt, 'last_at' => $startedAt,
            'entry' => '/', 'pages' => 1, 'device' => 'desktop', 'browser' => 'Firefox', 'country' => '', 'bytes' => 0, 'chunks' => 0, 'clicks' => 0, 'rage' => 0,
        ];
    }
}
