<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Controller\FootfallShareController;

final class ShareTest extends FootfallTestCase
{
    private int $projectId;
    private int $siteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectId = $this->project();
        $this->siteId = $this->sites->create($this->projectId, 'Shop <b>', 'shop.example', time());
        $this->pageView($this->siteId, time() - 60);
    }

    public function testAShareTokenOpensAReadOnlyPageWithoutSigningIn(): void
    {
        $map = $this->container['applicationAccessMap'];
        $this->assertSame($map->getRoleHierarchy(Role::APP_PUBLIC), $map->getRoles('FootfallShareController', 'show'));
        $this->assertSame($map->getRoleHierarchy(Role::APP_PUBLIC), $map->getRoles('FootfallShareController', 'live'));

        $token = $this->sites->setShare($this->projectId, $this->siteId, true);
        [$html, $headers] = $this->show(['token' => $token, 'view' => 'content']);
        $this->assertStringContainsString('Shop &lt;b&gt;', $html);
        $this->assertStringContainsString('token='.$token, $html, 'Links inside the page keep the token.');
        $this->assertStringContainsString('aria-current="page">Content', $html);
        foreach (['FootfallSiteController', 'project_id=', 'footfall.js', 'Setup', 'action=export'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html, $hidden);
        }
        $this->assertSame('noindex, nofollow', $headers['X-Robots-Tag'] ?? null);
        $this->assertSame('no-referrer', $headers['Referrer-Policy'] ?? null);

        // The wrapper must not take a component's class: .kd-share is the 12px share-of-total bar.
        $this->assertStringContainsString('<div class="ff-shared">', $html);
        $this->assertStringNotContainsString('<div class="kd-share">', $html);
    }

    public function testASharedPageWithoutDataShowsNoSetupOrAppKey(): void
    {
        $app = $this->sites->create($this->projectId, 'Phone app', '', time(), 'app');
        $key = $this->sites->find($this->projectId, $app)['app_key'];
        [$html] = $this->show(['token' => $this->sites->setShare($this->projectId, $app, true)]);
        $this->assertStringContainsString('Phone app', $html);
        $this->assertStringNotContainsString($key, $html);
        $this->assertStringNotContainsString('ff-install', $html);
    }

    public function testRevokedMissingAndMalformedTokensAreRefused(): void
    {
        $token = $this->sites->setShare($this->projectId, $this->siteId, true);
        $this->sites->setShare($this->projectId, $this->siteId, false);
        foreach ([$token, '', 'zz', str_repeat('a', 32), ['x']] as $bad) {
            try {
                $this->show(['token' => $bad]);
                $this->fail('Expected refusal');
            } catch (AccessForbiddenException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheLivePollAnswersWithTheToken(): void
    {
        $token = $this->sites->setShare($this->projectId, $this->siteId, true);
        $json = null;
        $response = $this->createMock(Response::class);
        $response->method('json')->willReturnCallback(function (array $data) use (&$json): void {
            $json = $data;
        });
        $this->container['response'] = $response;
        $this->pageRequest(['token' => $token], 'GET', [], false);
        (new FootfallShareController($this->container))->live();
        $this->assertSame(1, $json['active'] ?? $json['visitors'] ?? null);
    }

    /** @return array{string, array<string, string>} */
    private function show(array $query): array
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
        $this->pageRequest($query, 'GET', [], false);
        (new FootfallShareController($this->container))->show();
        return [$html, $headers];
    }
}
