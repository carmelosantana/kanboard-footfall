<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Controller\FootfallGeoController;
use Kanboard\Plugin\Footfall\Test\Support\FakeFetcher;

require_once __DIR__.'/Support/FakeFetcher.php';

final class GeoControllerTest extends FootfallTestCase
{
    private FootfallGeoController $controller;
    private FakeFetcher $fetcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['footfallGeoDir'] = $this->geoFixtureDir().'/geo';
        $this->container['footfallFetcher'] = $this->fetcher = new FakeFetcher();
        $this->controller = new FootfallGeoController($this->container);
    }

    public function testOnlyAdminsCanAccessCountrySettings(): void
    {
        $map = $this->container['applicationAccessMap'];
        foreach (['index', 'status', 'choose', 'start', 'step', 'tick', 'check', 'rollback', 'remove'] as $action) {
            $this->assertSame([Role::APP_ADMIN], $map->getRoles('FootfallGeoController', $action));
        }
    }

    public function testTickRequiresAReusableCsrfHeaderBeforeFetching(): void
    {
        $this->login('geo-admin', Role::APP_ADMIN);
        $installer = $this->container['footfallInstaller'];
        $initial = $installer->start();

        foreach ([null, 'invalid', $this->container['token']->getCSRFToken()] as $token) {
            $headers = $token === null ? [] : ['HTTP_X_CSRF_TOKEN' => $token];
            $this->pageRequest([], 'POST', server: $headers);
            $this->assertForbidden($this->controller->tick(...));
        }
        $this->assertSame([], $this->fetcher->calls);
        $this->assertSame($initial, $installer->state());

        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('json')->with($this->callback(
            static fn (array $state): bool => $state['status'] === 'failed' && $state['steps']['preflight'] === 'fail'
        ));
        $this->container['response'] = $response;
        $this->pageRequest([], 'POST', server: [
            'HTTP_X_CSRF_TOKEN' => $this->container['token']->getReusableCSRFToken(),
        ]);
        $this->controller->tick();
        $this->assertNotEmpty($this->fetcher->calls);
    }

    public function testMutationActionsRejectGetAndFormActionsRequireCsrf(): void
    {
        $this->login('geo-admin', Role::APP_ADMIN);
        $installer = $this->container['footfallInstaller'];
        $initial = $installer->start();

        $this->pageRequest([], 'GET', ['source' => 'off', 'csrf_token' => $this->container['token']->getCSRFToken()],
            server: ['HTTP_X_CSRF_TOKEN' => $this->container['token']->getReusableCSRFToken()]);
        foreach (['start', 'choose', 'remove', 'rollback', 'check', 'step', 'tick'] as $action) {
            $this->assertForbidden($this->controller->$action(...));
        }

        $this->pageRequest([], 'POST', ['source' => 'off']);
        foreach (['start', 'choose', 'remove', 'rollback', 'check', 'step'] as $action) {
            $this->assertForbidden($this->controller->$action(...));
        }
        $this->assertSame($initial, $installer->state());
        $this->assertSame([], $this->fetcher->calls);
    }

    public function testChooseIgnoresInvalidSourcesAndStartsDownloadsForDatabaseSources(): void
    {
        $this->login('geo-admin', Role::APP_ADMIN);
        $store = $this->container['footfallState'];
        $installer = $this->container['footfallInstaller'];
        $this->assertTrue($installer->choose('header'));
        $response = $this->createMock(Response::class);
        $response->expects($this->exactly(3))->method('redirect')->with($this->stringContains('action=index'));
        $this->container['response'] = $response;
        foreach (['evil', ['dbip']] as $source) {
            $this->pageRequest([], 'POST', ['source' => $source, 'csrf_token' => $this->container['token']->getCSRFToken()]);
            $this->controller->choose();
            $this->assertSame('header', $store->get('geo_source'));
        }

        $this->pageRequest([], 'POST', ['source' => 'sapics', 'csrf_token' => $this->container['token']->getCSRFToken()]);
        $this->controller->choose();
        $this->assertSame('sapics', $store->get('geo_source'));
        $this->assertSame('running', $installer->state()['status']);
        $this->assertSame('header', $installer->state()['active']);
        $this->assertSame([], $this->fetcher->calls);
    }

    public function testStatusExposesPublicFieldsAndMarksAllFiveSteps(): void
    {
        $state = $this->container['footfallInstaller']->start();
        $helper = $this->container['helper']->footfall;
        $private = ['url' => 'private', 'etag' => 'private', 'sha256' => 'private', 'live_source' => 'private'];
        $status = $helper->geoStatus($state + $private);
        $this->assertSame('running', $status['status']);
        $this->assertSame([
            'preflight' => 'now', 'download' => 'todo', 'decompress' => 'todo',
            'verify' => 'todo', 'activate' => 'todo',
        ], $status['steps']);
        $this->assertSame([], array_intersect_key($status, $private));

        $failed = $helper->geoStatus(array_replace($state, ['status' => 'failed', 'step' => 'download']));
        $this->assertSame([
            'preflight' => 'done', 'download' => 'fail', 'decompress' => 'todo',
            'verify' => 'todo', 'activate' => 'todo',
        ], $failed['steps']);

        $this->pageRequest([]);
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('json')->with($status);
        $this->container['response'] = $response;
        $this->controller->status();
    }

    public function testSettingsRenderEscapedFailureAndInstalledDatabaseActions(): void
    {
        $this->login('geo-admin', Role::APP_ADMIN);
        $this->pageRequest(['controller' => 'FootfallGeoController', 'action' => 'index', 'plugin' => 'Footfall'], ajax: false);
        $store = $this->container['footfallState'];
        $html = '';
        $response = $this->createMock(Response::class);
        $response->expects($this->exactly(3))->method('html')->willReturnCallback(static function (string $body) use (&$html): void {
            $html = $body;
        });
        $this->container['response'] = $response;
        $store->set('geo_state', json_encode(['status' => 'failed', 'step' => 'download', 'message' => '<b>x</b>']));
        $this->controller->index();
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringContainsString('Retry (resume)', $html);
        $this->assertMatchesRegularExpression('~<progress(?![^>]*\bvalue=)[^>]*>~', $html);

        $paths = $this->container['footfallGeoPaths'];
        $this->assertTrue($paths->ensure());
        file_put_contents($paths->live(), 'live');
        $store->set('geo_active', 'dbip');
        $store->set('geo_state', json_encode(['status' => 'installed', 'build_epoch' => gmmktime(0, 0, 0, 12, 1, 2026)]));
        $this->controller->index();
        $this->assertStringContainsString('2026-12-01', $html);
        $this->assertStringContainsString('IP Geolocation by DB-IP', $html);
        $this->assertStringNotContainsString('Roll back', $html);
        file_put_contents($paths->prev(), 'previous');
        $this->controller->index();
        $this->assertStringContainsString('Roll back', $html);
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
