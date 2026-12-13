<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Controller\FootfallGeoController;
use Kanboard\Plugin\Footfall\Model\Geo\Sources;
use Kanboard\Plugin\Footfall\Test\Support\FakeFetcher;
use Kanboard\Plugin\Footfall\Test\Support\MmdbBuilder;
use RuntimeException;

require_once __DIR__.'/Support/FakeFetcher.php';
require_once __DIR__.'/Support/MmdbBuilder.php';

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

    public function testChooseFlashesFailureWhenTheSourceCannotBeSaved(): void
    {
        $this->login('geo-admin', Role::APP_ADMIN);
        $this->assertNotFalse(file_put_contents($this->container['footfallGeoDir'], 'not a directory'));
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('redirect')->with($this->stringContains('action=index'));
        $this->container['response'] = $response;
        session_set('flash', []);
        $this->pageRequest([], 'POST', ['source' => 'header', 'csrf_token' => $this->container['token']->getCSRFToken()]);
        $this->controller->choose();
        $this->assertSame([
            'failure' => 'The country source could not be saved. Check that Kanboard&#039;s data folder is writable.',
        ], session_get('flash'));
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

    public function testCountryDatabaseActionsFlashTheirOutcome(): void
    {
        $this->login('geo-admin', Role::APP_ADMIN);
        $response = $this->createMock(Response::class);
        $response->expects($this->exactly(9))->method('redirect')->with($this->stringContains('action=index'));
        $this->container['response'] = $response;
        $paths = $this->container['footfallGeoPaths'];
        $this->assertTrue($paths->ensure());
        MmdbBuilder::write($paths->live(), ['8.8.8.0/24' => 'US']);
        $store = $this->container['footfallState'];
        $store->set('geo_active', 'dbip');
        $store->set('geo_state', json_encode(['status' => 'installed', 'live_source' => 'dbip', 'live_etag' => '"current"']));
        $url = Sources::urls('dbip', time())[0];
        $this->fetcher->files[$url] = ['body' => '', 'etag' => '"current"', 'modified' => ''];
        $this->assertActionFlash('check', 'success', 'Country database is up to date.');
        $this->fetcher->statuses['head'][$url] = 500;
        $this->assertActionFlash('check', 'failure', 'Could not check for a country database update. Try again later.');
        unset($this->fetcher->statuses['head'][$url]);
        $this->assertActionFlash('check', 'success', 'Country database is up to date.');

        $this->fetcher->files[$url]['etag'] = '"next"';
        $this->assertActionFlash('check', 'success', 'A newer database is being installed.');
        $this->assertActionFlash('rollback', 'failure', 'Roll back is not available.');
        MmdbBuilder::write($paths->prev(), ['8.8.8.0/24' => 'CA']);
        $this->assertActionFlash('rollback', 'success', 'Rolled back to the previous database.');

        $lock = fopen($paths->lock(), 'c');
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $busy = 'Another country database task is running. Try again in a moment.';
            $this->assertActionFlash('check', 'failure', $busy);
            $this->assertActionFlash('remove', 'failure', $busy);
            $this->assertFileExists($paths->live());
        } finally {
            fclose($lock);
        }
        $this->assertActionFlash('remove', 'success', 'Country database removed.');
        $this->assertFileDoesNotExist($paths->live());
    }

    public function testRemoveFailureRedirectsWithoutExposingTheException(): void
    {
        $this->login('geo-admin', Role::APP_ADMIN);
        $this->container['footfallInstaller'] = new class {
            public function remove(): void
            {
                throw new RuntimeException('private detail');
            }
        };
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('redirect')->with($this->stringContains('action=index'));
        $this->container['response'] = $response;
        $this->assertActionFlash('remove', 'failure', 'Could not remove the country database.');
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
        $this->assertStringContainsString('class="footfall-geo-warning" data-slot="callout" data-tone="warning"', $html);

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

    private function assertActionFlash(string $action, string $key, string $message): void
    {
        session_set('flash', []);
        $this->pageRequest([], 'POST', ['csrf_token' => $this->container['token']->getCSRFToken()]);
        $this->controller->$action();
        $this->assertSame([$key => $message], session_get('flash'));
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
