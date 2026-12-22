<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Controller\FootfallController;
use Kanboard\Plugin\Footfall\Controller\FootfallReplayController;

final class ReplayPlayerTest extends FootfallTestCase
{
    private int $projectId;
    private int $siteId;
    private int $recordingId;
    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectId = $this->project();
        $this->siteId = $this->sites->create($this->projectId, 'Shop', 'shop.example', time());
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['replay' => true]));
        $this->pageView($this->siteId, time() - 60);
        $db = $this->container['db'];
        $this->assertTrue($db->table('footfall_recordings')->insert([
            'site_id' => $this->siteId, 'token' => str_repeat('e', 32), 'day' => (int) gmdate('Ymd'), 'started_at' => time() - 300, 'last_at' => time() - 180,
            'entry' => '/pricing', 'pages' => 2, 'device' => 'mobile', 'browser' => 'Safari', 'country' => 'NL', 'bytes' => 40, 'chunks' => 1, 'clicks' => 4, 'rage' => 1,
        ]));
        $this->recordingId = (int) $db->getLastId();
        $this->assertTrue($db->table('footfall_chunks')->insert([
            'recording_id' => $this->recordingId, 'seq' => 0, 'ts' => time(), 'data' => '.[{"type":4,"timestamp":1,"data":{"href":"</script><script>alert(1)</script>"}},{"type":2,"timestamp":2}]',
        ]));
        $this->manager = $this->login('boss');
        $this->member($this->projectId, $this->manager, Role::PROJECT_MANAGER);
    }

    public function testOnlyProjectManagersReachTheReplayPages(): void
    {
        $map = $this->container['projectAccessMap'];
        foreach (['watch', 'player'] as $action) {
            $this->assertSame($map->getRoleHierarchy(Role::PROJECT_MANAGER), $map->getRoles('FootfallReplayController', $action), $action);
        }
    }

    public function testTurningReplayOffAlsoStopsPlayback(): void
    {
        $this->sites->updateOptions($this->projectId, $this->siteId, ['replay' => false]);
        foreach (['watch', 'player'] as $action) {
            try {
                $this->call($action);
                $this->fail($action.' opened with the site switch off');
            } catch (AccessForbiddenException) {
            }
        }
        $this->sites->updateOptions($this->projectId, $this->siteId, ['replay' => true]);
        $this->assertTrue($this->container['configModel']->save(['footfall_replay_off' => '1']));
        $this->container['memoryCache']->flush();
        $page = $this->container['footfallDashboard']->build($this->sites->byId($this->siteId), ['view' => 'experience'], time());
        $this->assertArrayNotHasKey('replays', $page);
        $this->expectException(AccessForbiddenException::class);
        $this->call('player');
    }

    public function testThePlayerIsASandboxedDocumentThatLogsTheView(): void
    {
        [$html, $headers] = $this->call('player');
        $csp = $headers['Content-Security-Policy'];
        // rrweb rebuilds the page in a nested frame that must share the player's origin, so the player cannot be
        // opaque; the nested frame runs no script, and the CSP lets nothing load or leave.
        $this->assertStringContainsString('sandbox allow-scripts allow-same-origin;', $csp);
        $this->assertStringContainsString("font-src 'none';", $csp);
        $this->assertStringContainsString("default-src 'none';", $csp);
        $this->assertStringContainsString("frame-ancestors 'self';", $csp);
        $this->assertStringContainsString("connect-src 'none';", $csp);
        $this->assertStringContainsString('img-src data:;', $csp);
        $this->assertMatchesRegularExpression("~script-src 'nonce-([A-Za-z0-9+/=]{24})';~", $csp);
        preg_match("~'nonce-([^']+)'~", $csp, $nonce);
        $this->assertSame(2, substr_count($html, '<script nonce="'.$nonce[1].'" src='), 'The rrweb player and Footfall\'s controls, nothing else runs.');
        $this->assertStringContainsString('plugins/Footfall/Assets/vendor/rrweb/replay.min.js', $html);
        $this->assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        $this->assertSame('no-referrer', $headers['Referrer-Policy']);
        $this->assertSame('no-store', $headers['Cache-Control']);
        $this->assertStringNotContainsString('</script><script>alert', $html, 'Recorded text cannot close the data block.');
        $this->assertStringContainsString('\u003C/script\u003E', $html);

        $views = $this->container['footfallReplay']->views($this->siteId);
        $this->assertCount(1, $views);
        $this->assertSame([$this->recordingId, 'boss'], [(int) $views[0]['recording_id'], $views[0]['username']]);
    }

    public function testTheWatchPageFramesThePlayerAndRefusesOtherSitesRecordings(): void
    {
        [$html] = $this->call('watch');
        $this->assertMatchesRegularExpression('~<iframe[^>]+sandbox="allow-scripts allow-same-origin"[^>]+src="[^"]*controller=FootfallReplayController&amp;action=player[^"]*id='.$this->recordingId.'~', $html);
        $this->assertStringContainsString('/pricing', $html);

        $other = $this->sites->create($this->projectId, 'Blog', 'blog.example', time());
        foreach ([['site_id' => $other], ['id' => 999], ['id' => 'x']] as $bad) {
            try {
                $this->call('watch', $bad);
                $this->fail('Expected refusal for '.json_encode($bad));
            } catch (AccessForbiddenException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testExperienceListsRecordingsForManagersAndOnlyACountForViewers(): void
    {
        $this->container['footfallReplay']->logView($this->siteId, $this->recordingId, $this->manager, time() - 30);
        $html = $this->experience();
        $this->assertMatchesRegularExpression('~href="[^"]*controller=FootfallReplayController&amp;action=watch[^"]*id='.$this->recordingId.'~', $html);
        $this->assertStringContainsString('/pricing', $html);
        $this->assertStringContainsString('boss', $html, 'Managers see who watched.');

        $viewer = $this->login('viewer');
        $this->member($this->projectId, $viewer, Role::PROJECT_VIEWER);
        $this->container['memoryCache']->flush();
        $html = $this->experience();
        $this->assertStringNotContainsString('FootfallReplayController', $html);
        $this->assertStringContainsString('1 recording', $html);
        $this->assertStringContainsString('Only project managers can watch', $html);
    }

    private function experience(): string
    {
        $html = '';
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function (string $out) use (&$html): void {
            $html = $out;
        });
        $this->container['response'] = $response;
        $this->pageRequest(['project_id' => $this->projectId, 'site_id' => $this->siteId, 'view' => 'experience'], 'GET', [], false);
        (new FootfallController($this->container))->show();
        return $html;
    }

    /** @return array{string, array<string, string>} */
    private function call(string $action, array $query = []): array
    {
        $html = '';
        $headers = [];
        $response = $this->createMock(Response::class);
        $response->method('withHeader')->willReturnCallback(function (string $name, string $value) use (&$headers, $response): Response {
            $headers[$name] = $value;
            return $response;
        });
        $response->method('html')->willReturnCallback(function (string $out) use (&$html): void {
            $html = $out;
        });
        $this->container['response'] = $response;
        $this->pageRequest($query + ['project_id' => $this->projectId, 'site_id' => $this->siteId, 'id' => $this->recordingId], 'GET', [], false);
        (new FootfallReplayController($this->container))->$action();
        return [$html, $headers];
    }
}
