<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Controller\FootfallController;
use Kanboard\Plugin\Footfall\Controller\FootfallSiteController;

final class PageControllerTest extends FootfallTestCase
{
    public function testShowRendersOnePageTitleAndTheSitePickerInTheFullProjectLayout(): void
    {
        $project = $this->project('Analytics project');
        $site = $this->sites->create($project, 'Example', 'example.com', time());
        $this->member($project, $this->login('viewer'), Role::PROJECT_VIEWER);
        $this->pageRequest([
            'controller' => 'FootfallController',
            'action' => 'show',
            'plugin' => 'Footfall',
            'project_id' => $project,
            'site_id' => $site,
        ], ajax: false);

        $response = $this->createMock(Response::class);
        $this->container['response'] = $response;
        $response->expects($this->once())->method('html')->willReturnCallback(function (string $html): void {
            $this->assertMatchesRegularExpression('~<title>\s*Analytics project &gt; Analytics\s*</title>~', $html);
            $this->assertStringContainsString('class="sidebar"', $html);
            $this->assertStringContainsString('<header class="kd-head">', $html);
            $this->assertSame(1, preg_match_all('~<h1\b~', $html));
            $this->assertStringContainsString('<h2>Example</h2>', $html);
        });
        (new FootfallController($this->container))->show();
    }

    public function testAQuietAppSaysHowManyPeopleRatherThanAnAverageOfZero(): void
    {
        $project = $this->project();
        $site = $this->sites->create($project, 'Phone', '', time(), 'app');
        $this->pageView($site, time() - 3600);
        $this->member($project, $this->login('viewer'), Role::PROJECT_VIEWER);
        $this->pageRequest(['controller' => 'FootfallController', 'action' => 'show', 'plugin' => 'Footfall',
            'project_id' => $project, 'site_id' => $site, 'range' => '30d'], ajax: false);
        $html = $this->captureHtml();
        (new FootfallController($this->container))->show();

        $this->assertStringNotContainsString('>0 people<', $html->last);
        $this->assertStringContainsString('<strong>1 person</strong> used Phone in this period', $html->last);
        $this->assertStringContainsString('They opened 1 session of', $html->last);
    }

    public function testProjectAccessMapsAndSiteScoping(): void
    {
        $page = new FootfallController($this->container);
        $manager = new FootfallSiteController($this->container);
        $map = $this->container['projectAccessMap'];
        $this->assertSame($map->getRoleHierarchy(Role::PROJECT_VIEWER), $map->getRoles('FootfallController', 'show'));
        $this->assertSame($map->getRoleHierarchy(Role::PROJECT_MANAGER), $map->getRoles('FootfallSiteController', 'save'));

        $project = $this->project('Allowed');
        $other = $this->project('Other');
        $site = $this->sites->create($other, 'Original', 'example.com', 1);
        $this->member($project, $this->login('manager'), Role::PROJECT_MANAGER);
        $original = $this->sites->find($other, $site);

        foreach ([$site, $site + 1] as $id) {
            $query = ['project_id' => $project, 'site_id' => $id];
            $this->pageRequest($query);
            $this->assertForbidden($page->show(...));
            foreach (['edit', 'confirm'] as $action) {
                $this->assertForbidden($manager->$action(...));
            }
            foreach (['update', 'toggle', 'remove'] as $action) {
                $this->pageRequest($query, 'POST', [
                    'csrf_token' => $this->container['token']->getCSRFToken(),
                    'name' => 'Changed',
                    'domain' => 'other.example',
                    'enabled' => '0',
                ]);
                $this->assertForbidden($manager->$action(...));
            }
        }

        $this->assertSame($original, $this->sites->find($other, $site));
        $this->assertSame([], $this->sites->forProject($project));
    }

    public function testPostActionsRequireMethodAndCsrf(): void
    {
        $this->assertInstanceOf(FootfallController::class, new FootfallController($this->container));
        $manager = new FootfallSiteController($this->container);
        $project = $this->project();
        $this->member($project, $this->login('manager'), Role::PROJECT_MANAGER);
        $query = ['project_id' => $project];
        $values = ['name' => 'New', 'domain' => 'example.com'];
        foreach ([[], ['csrf_token' => 'invalid']] as $token) {
            $this->pageRequest($query, 'POST', $values + $token);
            $this->assertForbidden($manager->save(...));
        }

        $site = $this->sites->create($project, 'Existing', 'existing.example', 1);
        $original = $this->sites->find($project, $site);
        foreach (['save', 'update', 'toggle', 'remove'] as $action) {
            $this->pageRequest($query + ['site_id' => $site], 'GET', $values + [
                'csrf_token' => $this->container['token']->getCSRFToken(),
            ]);
            $this->assertForbidden($manager->$action(...));
        }
        $this->assertSame([$original], $this->sites->forProject($project));
    }

    public function testManagerCanSaveEditPauseAndRemove(): void
    {
        $this->assertInstanceOf(FootfallController::class, new FootfallController($this->container));
        $manager = new FootfallSiteController($this->container);
        $project = $this->project();
        $this->member($project, $this->login('manager'), Role::PROJECT_MANAGER);
        $query = ['project_id' => $project];
        $response = $this->createMock(Response::class);
        $this->container['response'] = $response;
        $response->expects($this->once())->method('html')->with($this->callback(
            static fn (string $html): bool => str_contains($html, 'value="Typed &lt;name&gt;"')
                && str_contains($html, 'value="bad domain"') && str_contains($html, 'role="alert"')
        ));
        $response->expects($this->exactly(5))->method('redirect')->with($this->stringContains('action=show'));

        $post = function (string $action, array $query, array $values = []) use ($manager): void {
            $this->pageRequest($query, 'POST', $values + ['csrf_token' => $this->container['token']->getCSRFToken()]);
            $manager->$action();
        };
        $post('save', $query, ['name' => 'Typed <name>', 'domain' => 'bad domain']);
        $this->assertSame([], $this->sites->forProject($project));
        $post('save', $query, ['name' => 'New', 'domain' => 'example.com']);
        $site = $this->sites->forProject($project)[0];
        $query['site_id'] = $site['id'];
        $post('update', $query, ['name' => 'Changed', 'domain' => 'changed.example']);
        $this->assertSame('Changed', $this->sites->find($project, $site['id'])['name']);
        foreach (['0', '1'] as $enabled) {
            $post('toggle', $query, ['enabled' => $enabled]);
            $this->assertSame((int) $enabled, (int) $this->sites->find($project, $site['id'])['enabled']);
        }
        $post('remove', $query);
        $this->assertSame([], $this->sites->forProject($project));
    }

    public function testARefusedSiteFormNamesItsCause(): void
    {
        $manager = new FootfallSiteController($this->container);
        $project = $this->project();
        $this->member($project, $this->login('manager'), Role::PROJECT_MANAGER);
        $site = $this->sites->create($project, 'Existing', 'existing.example', 1);
        $html = $this->captureHtml();
        $post = function (string $action, string $name, string $domain) use ($manager, $project, $site): void {
            $this->pageRequest(['project_id' => $project, 'site_id' => $site], 'POST', [
                'name' => $name, 'domain' => $domain, 'csrf_token' => $this->container['token']->getCSRFToken(),
            ]);
            $manager->$action();
        };
        foreach (['save', 'update'] as $action) {
            $post($action, ' ', 'example.com');
            $this->assertStringContainsString('Enter a name of 1 to 80 characters.', $html->last);
            $post($action, 'Name', 'bad domain');
            $this->assertStringContainsString('Enter one domain such as example.com.', $html->last);
        }
        for ($i = 1; $i < 20; ++$i) {
            $this->sites->create($project, 'Site '.$i, 'example.com', 1);
        }
        $post('save', 'Name', 'example.com');
        $this->assertStringContainsString('This project already has 20 sites.', $html->last);
    }

    public function testPageShowsArrivalStateAndDropCountsToAViewer(): void
    {
        $this->assertTrue($this->container['configModel']->save(['application_url' => 'https://kb.example/']));
        $this->container['memoryCache']->flush();
        $project = $this->project();
        $now = time();
        $site = $this->sites->create($project, 'Example', 'example.com', $now);
        $this->member($project, $this->login('viewer'), Role::PROJECT_VIEWER);
        $this->pageRequest(['project_id' => $project, 'site_id' => $site]);
        $html = $this->captureHtml();
        $show = function () use ($html): string {
            (new FootfallController($this->container))->show();
            return preg_replace('/\s+/', ' ', $html->last);
        };

        $page = $show();
        $this->assertStringContainsString('data-state="waiting">Waiting for the first hit</span>', $page);
        $this->assertStringContainsString('<strong>No visits recorded yet</strong> for example.com.', $page);
        $this->assertStringContainsString('https://kb.example in script-src and connect-src', $page);
        $this->assertStringContainsString('this site&#039;s tag', $page);
        $this->assertStringNotContainsString('Turned away in the last 7 days', $page);

        // The shared row for unknown ids belongs to every project, so it stays off the page.
        foreach ([[$site, 'domain', 1203], [$site, 'bot', 4], [0, 'site', 7777]] as [$id, $reason, $hits]) {
            $this->container['db']->table('footfall_drops')->insert(['site_id' => $id, 'day' => (int) gmdate('Ymd', $now), 'reason' => $reason, 'hits' => $hits]);
        }
        $page = $show();
        $this->assertStringContainsString('Hits arrived from a page that is not on example.com', $page);
        $this->assertStringContainsString('<th scope="row">Another domain</th><td>1,203</td>', $page);
        $this->assertStringContainsString('<th scope="row">Known bots</th><td>4</td>', $page);
        $this->assertStringNotContainsString('7,777', $page);

        $this->pageView($site, $now - 3 * 86400);
        $page = $show();
        $this->assertStringContainsString('data-state="quiet">No recent hits</span>', $page);
        $this->assertStringContainsString('No hits in the last 24 hours', $page);
        $this->assertStringContainsString('class="kd-kpis"', $page);

        $this->pageView($site, $now - 60);
        $page = $show();
        $this->assertStringContainsString('data-state="receiving">Receiving</span>', $page);
        $this->assertStringNotContainsString('data-slot="callout"', $page);
        $this->assertStringContainsString('1 hits in 24 hours', $page);
        $this->assertSame(1, substr_count($page, 'Another domain'), 'Drops stay listed under how numbers are counted.');

        $this->sites->setEnabled($project, $site, false);
        $page = $show();
        $this->assertStringContainsString('data-state="paused">Paused</span>', $page);
        $this->assertStringNotContainsString('Receiving', $page);
        $this->assertStringContainsString('Counting is paused', $page);
    }

    private function captureHtml(): \stdClass
    {
        $html = (object) ['last' => ''];
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(static function (string $body) use ($html): void {
            $html->last = $body;
        });
        $this->container['response'] = $response;
        return $html;
    }

    private function assertForbidden(callable $action): void
    {
        try {
            $action();
            $this->fail('Expected access to be forbidden');
        } catch (AccessForbiddenException $exception) {
            $this->assertInstanceOf(AccessForbiddenException::class, $exception);
        }
    }
}
