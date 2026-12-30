<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Controller\FootfallSiteController;

final class SiteSettingsTest extends FootfallTestCase
{
    private int $projectId;
    private int $siteId;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectId = $this->project();
        $this->siteId = $this->sites->create($this->projectId, 'Shop', 'shop.example', time());
        $this->userId = $this->login('manager');
        $this->member($this->projectId, $this->userId, Role::PROJECT_MANAGER);
    }

    public function testTheSettingsPageListsEverythingAboutTheSiteEscaped(): void
    {
        $goals = $this->container['footfallGoals'];
        $goals->create($this->siteId, 'Signed <up>', 'event', 'signup');
        $goals->createFunnel($this->siteId, 'Buy "now"', [['path', '/pricing'], ['event', 'signup']]);
        $goals->addNote($this->siteId, gmdate('Y-m-d'), 'Launch <b>day</b>', $this->userId);
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['heatmaps' => 1, 'exclude' => "/admin/*"]));
        $site = $this->sites->find($this->projectId, $this->siteId);

        $html = $this->render('settings');
        foreach (['Signed &lt;up&gt;', 'Buy &quot;now&quot;', 'Launch &lt;b&gt;day&lt;/b&gt;', '/admin/*', $site['uuid']] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('<b>day</b>', $html);
        $this->assertMatchesRegularExpression('~name="heatmaps" value="1"[^>]* checked~', $html);
        $this->assertDoesNotMatchRegularExpression('~name="replay" value="1"[^>]* checked~', $html);
        foreach (['options', 'goal', 'funnel', 'note', 'share'] as $action) {
            $this->assertStringContainsString('controller=FootfallSiteController&amp;action='.$action.'&amp;', $html, $action);
        }
        $this->assertStringNotContainsString('appKey', $html, 'Web sites have no app key.');
    }

    public function testOptionsAreSavedOnlyFromACheckedPost(): void
    {
        $post = ['heatmaps' => '1', 'titles' => '1', 'replay_sample' => '150', 'exclude' => "/admin/*\nnot-a-path\n/draft"];
        $controller = new FootfallSiteController($this->container);
        $this->pageRequest($this->route(), 'GET', $post + ['csrf_token' => $this->csrf()], false);
        $this->assertForbidden($controller->options(...));
        $this->pageRequest($this->route(), 'POST', $post + ['csrf_token' => 'wrong'], false);
        $this->assertForbidden($controller->options(...));
        $this->assertSame(0, (int) $this->site()['heatmaps']);

        $this->post('options', $post);
        $site = $this->site();
        $this->assertSame([1, 0, 1, 0, 100], [(int) $site['heatmaps'], (int) $site['replay'], (int) $site['titles'], (int) $site['report_weekly'], (int) $site['replay_sample']]);
        $this->assertSame("/admin/*\n/draft", $site['exclude']);

        $this->post('options', ['report_weekly' => '1', 'exclude' => '']);
        $site = $this->site();
        $this->assertSame([0, 1, ''], [(int) $site['heatmaps'], (int) $site['report_weekly'], $site['exclude']], 'An unticked box turns its switch off.');
    }

    public function testGoalsFunnelsAndNotesAreAddedAndRemoved(): void
    {
        $goals = $this->container['footfallGoals'];
        $this->post('goal', ['name' => 'Pricing', 'kind' => 'path', 'pattern' => '/pricing*']);
        $this->post('goal', ['name' => 'Bad', 'kind' => 'path', 'pattern' => 'no-slash']);
        $this->assertSame([['Pricing', 'path', '/pricing*']], array_map(static fn (array $g): array => [$g['name'], $g['kind'], $g['pattern']], $goals->forSite($this->siteId)));

        $this->post('funnel', ['name' => 'Checkout', 'steps' => "/pricing\r\n  event:signup \n\n/thanks"]);
        $this->post('funnel', ['name' => 'One step', 'steps' => '/only']);
        $funnels = $goals->funnels($this->siteId);
        $this->assertCount(1, $funnels);
        $this->assertSame([['path', '/pricing'], ['event', 'signup'], ['path', '/thanks']], $funnels[0]['steps']);

        $this->post('note', ['day' => '2026-12-01', 'text' => 'Sale starts']);
        $notes = $goals->notes($this->siteId, 20261201, 20261201);
        $this->assertSame('Sale starts', $notes[0]['text']);

        $this->post('goalRemove', ['goal_id' => (string) $goals->forSite($this->siteId)[0]['id']]);
        $this->post('funnelRemove', ['funnel_id' => (string) $funnels[0]['id']]);
        $this->post('noteRemove', ['note_id' => (string) $notes[0]['id']]);
        $this->assertSame([[], [], []], [$goals->forSite($this->siteId), $goals->funnels($this->siteId), $goals->notes($this->siteId, 20261201, 20261201)]);
    }

    public function testASiteInAnotherProjectIsOutOfReach(): void
    {
        $other = $this->project('Other');
        $foreign = $this->sites->create($other, 'Theirs', 'theirs.example', time());
        $goal = $this->container['footfallGoals']->create($foreign, 'Theirs', 'event', 'buy');
        $controller = new FootfallSiteController($this->container);
        $this->pageRequest(['project_id' => $this->projectId, 'site_id' => $foreign], 'POST', ['goal_id' => (string) $goal, 'csrf_token' => $this->csrf()], false);
        $this->assertForbidden($controller->goalRemove(...));
        $this->assertCount(1, $this->container['footfallGoals']->forSite($foreign));
        $this->assertSame(
            $this->container['projectAccessMap']->getRoleHierarchy(Role::PROJECT_MANAGER),
            $this->container['projectAccessMap']->getRoles('FootfallSiteController', 'settings')
        );
    }

    public function testShareLinksAndAppKeysAreShownOnceAndOnlyStoredAsHashes(): void
    {
        $html = $this->render('share', ['on' => '1'], 'POST');
        $this->assertSame(1, preg_match('~id="footfall-share-token"[^>]*>([0-9a-f]{32})<~', $html, $m));
        $this->assertSame($this->siteId, (int) $this->sites->byShareToken($m[1])['id']);
        $this->assertMatchesRegularExpression('~id="footfall-share-link" href="[^"]*controller=FootfallShareController&amp;action=show&amp;plugin=Footfall&amp;token='.$m[1].'"~', $html);
        $this->assertStringNotContainsString($m[1], $this->render('settings'), 'The token is shown once.');
        $this->render('share', ['on' => '0'], 'POST');
        $this->assertNull($this->sites->byShareToken($m[1]));

        $app = $this->sites->create($this->projectId, 'Phone app', '', time(), 'app');
        $html = $this->render('appKey', [], 'POST', $app);
        $this->assertSame(1, preg_match('~id="footfall-app-key"[^>]*>(FF-A-[a-z0-9]{20})<~', $html, $k));
        $this->assertSame($app, (int) $this->sites->byAppKey($k[1])['id']);
        $this->assertForbidden(fn () => $this->render('appKey', [], 'POST'));
    }

    // Catches: PostgreSQL pads an empty CHAR(64) with spaces, which read as a link that nobody made.
    public function testSharingIsOffUntilALinkIsMade(): void
    {
        foreach (['', str_repeat(' ', 64)] as $empty) {
            $this->container['db']->table('footfall_sites')->eq('id', $this->siteId)->update(['share_hash' => $empty]);
            $html = $this->render('settings');
            $this->assertStringContainsString('No share link.', $html);
            $this->assertStringNotContainsString('A share link is active.', $html);
            $this->assertStringNotContainsString('Turn sharing off', $html);
        }
        $this->sites->setShare($this->projectId, $this->siteId, true);
        $html = $this->render('settings');
        $this->assertStringContainsString('A share link is active.', $html);
        $this->assertStringContainsString('Turn sharing off', $html);
    }

    public function testAnAppIsAddedWithoutADomain(): void
    {
        $this->assertMatchesRegularExpression('~name="kind" value="app"~', $this->render('create'));
        $this->container['response'] = $this->createMock(Response::class);
        $this->pageRequest(['project_id' => $this->projectId], 'POST', ['name' => 'Phone app', 'kind' => 'app', 'domain' => '', 'csrf_token' => $this->csrf()], false);
        (new FootfallSiteController($this->container))->save();
        $app = array_values(array_filter($this->sites->forProject($this->projectId), static fn (array $s): bool => $s['kind'] === 'app'));
        $this->assertCount(1, $app);
        $this->assertMatchesRegularExpression('~\AFF-A-[a-z0-9]{20}\z~', $app[0]['app_key']);
        $this->assertStringContainsString('id="footfall-app-key"', $this->render('settings', [], 'GET', (int) $app[0]['id']));

        $html = '';
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function (string $out) use (&$html): void {
            $html = $out;
        });
        $this->container['response'] = $response;
        $this->pageRequest(['project_id' => $this->projectId], 'POST', ['name' => 'No domain', 'kind' => 'web', 'domain' => '', 'csrf_token' => $this->csrf()], false);
        (new FootfallSiteController($this->container))->save();
        $this->assertStringContainsString('Enter one domain', $html, 'A website still needs its domain.');
    }

    private function route(?int $siteId = null): array
    {
        return ['project_id' => $this->projectId, 'site_id' => $siteId ?? $this->siteId];
    }

    private function csrf(): string
    {
        return $this->container['token']->getCSRFToken();
    }

    private function site(): array
    {
        return $this->sites->find($this->projectId, $this->siteId);
    }

    private function post(string $action, array $values): void
    {
        $this->container['response'] = $this->createMock(Response::class);
        $this->pageRequest($this->route(), 'POST', $values + ['csrf_token' => $this->csrf()], false);
        (new FootfallSiteController($this->container))->$action();
    }

    private function render(string $action, array $values = [], string $method = 'GET', ?int $siteId = null): string
    {
        $html = '';
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function (string $out) use (&$html): void {
            $html = $out;
        });
        $this->container['response'] = $response;
        $this->pageRequest($this->route($siteId), $method, $values + ($method === 'POST' ? ['csrf_token' => $this->csrf()] : []), false);
        (new FootfallSiteController($this->container))->$action();
        return $html;
    }

    private function assertForbidden(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected AccessForbiddenException');
        } catch (AccessForbiddenException) {
            $this->addToAssertionCount(1);
        }
    }
}
