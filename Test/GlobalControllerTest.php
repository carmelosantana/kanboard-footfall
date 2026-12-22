<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Controller\FootfallGlobalController;

final class GlobalControllerTest extends FootfallTestCase
{
    private int $shop;
    private int $blog;
    private int $hidden;

    protected function setUp(): void
    {
        parent::setUp();
        $mine = $this->project('Mine');
        $other = $this->project('Other team');
        $secret = $this->project('Secret');
        $this->shop = $this->sites->create($mine, 'Shop', 'shop.test', time());
        $this->blog = $this->sites->create($other, 'Blog', 'blog.test', time());
        $this->hidden = $this->sites->create($secret, 'Hidden', 'hidden.test', time());
        $user = $this->login('viewer');
        $this->member($mine, $user, Role::PROJECT_VIEWER);
        $this->member($other, $user, Role::PROJECT_MEMBER);
        $this->pageView($this->shop, time() - 60);
        $this->pageView($this->shop, time() - 120);
        $this->pageView($this->blog, time() - 60);
    }

    public function testAllSitesListsEverySiteTheUserCanSeeAcrossProjects(): void
    {
        $this->assertSame($this->container['applicationAccessMap']->getRoleHierarchy(Role::APP_USER),
            $this->container['applicationAccessMap']->getRoles('FootfallGlobalController', 'index'));
        $html = $this->render([]);
        $this->assertMatchesRegularExpression('~<optgroup label="Mine">\s*<option value="'.$this->shop.'">Shop</option>~', $html);
        $this->assertMatchesRegularExpression('~<optgroup label="Other team">\s*<option value="'.$this->blog.'">Blog</option>~', $html);
        $this->assertStringNotContainsString('Hidden', $html);
        $this->assertStringContainsString('<option value="all" selected>', $html);
        $this->assertMatchesRegularExpression('~<strong>2 visitors</strong>~', $html, 'Combined over both visible sites, one visitor each.');
        $this->assertMatchesRegularExpression('~<a href="[^"]*site=' .$this->shop.'[^"]*">Shop</a>~', $html);
    }

    public function testASiteOpensTheFullDashboardInTheGlobalPage(): void
    {
        $html = $this->render(['site' => (string) $this->blog]);
        $this->assertStringContainsString('<h2>Blog</h2>', $html);
        $this->assertStringContainsString('<option value="'.$this->blog.'" selected>', $html);
        $this->assertMatchesRegularExpression('~controller=FootfallGlobalController&amp;action=index&amp;plugin=Footfall&amp;site='.$this->blog.'[^"]*view=acquisition~', $html);
    }

    public function testSitesOutsideTheUsersProjectsAreForbidden(): void
    {
        foreach ([(string) $this->hidden, '999', 'x'] as $site) {
            $this->pageRequest(['site' => $site], ajax: false);
            try {
                (new FootfallGlobalController($this->container))->index();
                $this->fail('Expected access to be forbidden for '.$site);
            } catch (AccessForbiddenException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function render(array $query): string
    {
        $html = '';
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(static function (string $body) use (&$html): void {
            $html = $body;
        });
        $this->container['response'] = $response;
        $this->pageRequest(['controller' => 'FootfallGlobalController', 'action' => 'index', 'plugin' => 'Footfall'] + $query, ajax: false);
        (new FootfallGlobalController($this->container))->index();
        return $html;
    }
}
