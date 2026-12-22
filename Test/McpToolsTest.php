<?php

namespace Kanboard\Plugin\Footfall\Test;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Model\Geo\Sources;
use Kanboard\Plugin\Footfall\Plugin;
use Kanboard\Plugin\Footfall\Test\Support\FakeFetcher;
use Kanboard\Plugin\Footfall\Test\Support\MmdbBuilder;

require_once __DIR__.'/Support/FakeFetcher.php';
require_once __DIR__.'/Support/MmdbBuilder.php';

final class McpToolsTest extends FootfallTestCase
{
    private const DAY = 86400;
    private const TABLES = ['footfall_sites', 'footfall_events', 'footfall_daily', 'footfall_salts', 'footfall_drops', 'footfall_state'];
    private const SITE_KEYS = ['id', 'project_id', 'name', 'domain', 'enabled', 'public_id'];

    private array $handlers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handlers = (new Plugin($this->container))->getMcpHandlers();
        $this->assertTrue($this->container['configModel']->save(['application_url' => 'https://kb.example/']));
        $this->container['memoryCache']->flush();
    }

    // Catches: dropping the project check from any read, or using the manager rule for one.
    public function testProjectMembersOfEveryRoleCanReadAndOthersCannot(): void
    {
        [$project, $site] = $this->site();
        $this->pageView($site, time());
        $reads = [
            ['listSites', ['project_id' => $project]],
            ['siteSetup', ['site_id' => $site]],
            ['siteSummary', ['site_id' => $site]],
            ['siteTop', ['site_id' => $site]],
        ];
        $users = $this->users($project);
        foreach ($reads as [$handler, $args]) {
            foreach (['viewer', 'member', 'manager', 'group member', 'custom role', 'admin'] as $role) {
                $this->actAs($users[$role]);
                $this->assertIsArray($this->call($handler, $args), $role.' '.$handler);
            }
            $this->actAs($users['outsider']);
            $this->assertDenied($handler, $args);
            $this->actAs(null);
            $this->assertDenied($handler, $args);
        }

        // The application token has no user, even when a member's session is present.
        $this->actAs($users['manager']);
        $this->container['api'] = new Server('', ['PHP_AUTH_USER' => 'jsonrpc']);
        foreach ($reads as [$handler, $args]) {
            $this->assertDenied($handler, $args);
        }
    }

    // Catches: checking writes with projectFor alone, which would let a viewer or member change a site.
    public function testOnlyProjectManagersAndAdministratorsCanWrite(): void
    {
        [$project, $site] = $this->site();
        $users = $this->users($project);
        $before = $this->snapshot();
        $writes = [
            ['createSite', ['project_id' => $project, 'name' => 'New', 'domain' => 'new.example']],
            ['updateSite', ['site_id' => $site, 'name' => 'Changed']],
            ['pauseSite', ['site_id' => $site]],
            ['resumeSite', ['site_id' => $site]],
            ['removeSite', ['site_id' => $site]],
        ];
        foreach (['viewer', 'member', 'custom role', 'outsider', 'logged out'] as $role) {
            $this->actAs($users[$role] ?? null);
            foreach ($writes as [$handler, $args]) {
                $this->assertDenied($handler, $args, $role);
            }
        }
        $this->assertSame($before, $this->snapshot());

        foreach (['manager', 'admin'] as $role) {
            $this->actAs($users[$role]);
            $created = $this->call('createSite', ['project_id' => $project, 'name' => $role, 'domain' => 'new.example']);
            $id = (int) $created['site']['id'];
            $this->assertSame('Renamed', $this->call('updateSite', ['site_id' => $id, 'name' => 'Renamed'])['site']['name']);
            $this->assertSame('paused', $this->call('pauseSite', ['site_id' => $id])['state']);
            $this->assertSame('waiting', $this->call('resumeSite', ['site_id' => $id])['state']);
            $this->assertTrue($this->call('removeSite', ['site_id' => $id])['removed']);
        }
        $this->assertSame($before['footfall_sites'], $this->snapshot()['footfall_sites']);
    }

    // Catches: trusting a site id, a manager role held in another project, or hasProjectAccess for a missing project.
    public function testForeignMissingAndRemovedIdsAllGetTheSameDenial(): void
    {
        [$project, $site] = $this->site();
        [$foreignProject, $foreignSite] = $this->site('Foreign', 'foreign.example');
        $users = $this->users($project);
        $this->actAs($users['manager']);
        $removed = (int) $this->call('createSite', ['project_id' => $project, 'name' => 'Gone', 'domain' => 'gone.example'])['site']['id'];
        $this->assertTrue($this->call('removeSite', ['site_id' => $removed])['removed']);
        $before = $this->snapshot();

        $siteHandlers = ['siteSetup', 'siteSummary', 'siteTop', 'pauseSite', 'resumeSite', 'removeSite'];
        foreach ([$foreignSite, 999999, $removed, 0, -1, '1 OR 1', [$site]] as $id) {
            foreach ($siteHandlers as $handler) {
                $this->assertDenied($handler, ['site_id' => $id]);
            }
            $this->assertDenied('updateSite', ['site_id' => $id, 'name' => 'Changed']);
        }
        foreach ([$foreignProject, 999999, 0] as $id) {
            $this->assertDenied('listSites', ['project_id' => $id]);
            $this->assertDenied('createSite', ['project_id' => $id, 'name' => 'New', 'domain' => 'new.example']);
        }
        $this->actAs($users['admin']);
        $this->assertDenied('listSites', ['project_id' => 999999]);
        $this->assertDenied('createSite', ['project_id' => 999999, 'name' => 'New', 'domain' => 'new.example']);
        $this->assertDenied('siteSetup', ['site_id' => 999999]);
        $this->assertSame($before, $this->snapshot());
    }

    // Catches: returning raw rows (created_at) or an unwrapped list.
    public function testListReturnsOnlyPublicSiteFields(): void
    {
        [$project, $site] = $this->site();
        $this->asManager($project);
        $result = $this->call('listSites', ['project_id' => $project]);
        $this->assertSame(['sites'], array_keys($result));
        $this->assertCount(1, $result['sites']);
        $this->assertEqualsCanonicalizing(self::SITE_KEYS, array_keys($result['sites'][0]));
        $this->assertSame($site, (int) $result['sites'][0]['id']);
    }

    // Catches: skipping the model's trim and domain rules, or losing the tag from the result.
    public function testCreateNormalisesTheSiteAndReturnsItsTag(): void
    {
        $project = $this->project();
        $this->asManager($project);
        $result = $this->call('createSite', ['project_id' => $project, 'name' => '  Marketing ', 'domain' => 'https://WWW.Example.com/pricing']);
        $this->assertSame('Marketing', $result['site']['name']);
        $this->assertSame('example.com', $result['site']['domain']);
        $this->assertEqualsCanonicalizing(self::SITE_KEYS, array_keys($result['site']));
        $this->assertSame('waiting', $result['state']);
        $this->assertSame(['example.com', 'www.example.com'], $result['accepted_hosts']);
        $this->assertSame('', $result['tag_blocked']);
        $this->assertSame(
            '<script defer src="https://kb.example/plugins/Footfall/Assets/js/footfall.js" data-site="'.$result['site']['public_id'].'" referrerpolicy="strict-origin"></script>',
            $result['tag']
        );
        $this->assertSame(["footfall('signup')", 'data-footfall-event="signup"'], array_values($result['events']));
        $this->assertSame(['raw_days' => 30, 'drop_days' => 90, 'daily_totals' => 'until the site is removed'], $result['retention']);
    }

    // Catches: one shared error for the three causes, or a create past the cap.
    public function testARefusedCreateNamesItsCause(): void
    {
        $project = $this->project();
        $this->asManager($project);
        $this->assertRefused('/name/i', 'createSite', ['project_id' => $project, 'name' => '  ', 'domain' => 'example.com']);
        $this->assertRefused('/name/i', 'createSite', ['project_id' => $project, 'name' => str_repeat('é', 81), 'domain' => 'example.com']);
        $this->assertRefused('/domain/i', 'createSite', ['project_id' => $project, 'name' => 'Site', 'domain' => 'not a domain']);
        for ($i = 0; $i < 20; ++$i) {
            $this->call('createSite', ['project_id' => $project, 'name' => 'Site '.$i, 'domain' => 'example.com']);
        }
        $this->assertRefused('/20 sites/', 'createSite', ['project_id' => $project, 'name' => 'One more', 'domain' => 'example.com']);
        $this->assertCount(20, $this->sites->forProject($project));
    }

    // Catches: blanking the field that was not sent, and an update that changes nothing but reports success.
    public function testUpdateKeepsTheFieldThatWasNotSent(): void
    {
        [$project, $site] = $this->site();
        $this->asManager($project);
        $result = $this->call('updateSite', ['site_id' => $site, 'name' => 'Renamed']);
        $this->assertSame(['Renamed', 'example.com'], [$result['site']['name'], $result['site']['domain']]);
        $result = $this->call('updateSite', ['site_id' => $site, 'domain' => 'www.other.example']);
        $this->assertSame(['Renamed', 'other.example'], [$result['site']['name'], $result['site']['domain']]);
        $this->assertSame(['other.example', 'www.other.example'], $result['accepted_hosts']);
        $this->assertRefused('/name/i', 'updateSite', ['site_id' => $site]);
        $this->assertRefused('/domain/i', 'updateSite', ['site_id' => $site, 'name' => 'Third', 'domain' => 'bad']);
        $this->assertSame('Renamed', $this->sites->byId($site)['name']);
    }

    // Catches: a missing ownership-scoped remove, or leaving the data behind.
    public function testRemoveDeletesTheSiteAndItsDataOnly(): void
    {
        [$project, $site] = $this->site();
        $other = $this->sites->create($project, 'Other', 'other.example', time());
        $this->pageView($site, time());
        $this->pageView($other, time());
        $this->drop($site, 'bot', 2);
        $this->asManager($project);
        $result = $this->call('removeSite', ['site_id' => $site]);
        $this->assertTrue($result['removed']);
        $this->assertSame($site, (int) $result['site']['id']);
        $this->assertNull($this->sites->byId($site));
        $this->assertNotNull($this->sites->byId($other));
        $db = $this->container['db'];
        $this->assertSame([$other], array_map('intval', $db->table('footfall_events')->findAllByColumn('site_id')));
        $this->assertSame(0, $db->table('footfall_drops')->count());
    }

    // Catches: reporting "receiving" forever after the first hit, which the old badge did.
    public function testSetupReportsEachArrivalState(): void
    {
        [$project, $site] = $this->site();
        $this->asManager($project);
        $now = time();
        $this->assertArrival('waiting', null, 0, $site);

        $this->pageView($site, $now - 2 * self::DAY);
        $this->assertArrival('quiet', $now - 2 * self::DAY, 0, $site);

        $this->pageView($site, $now - 60);
        $this->assertArrival('receiving', $now - 60, 1, $site);

        $this->assertTrue($this->sites->setEnabled($project, $site, false));
        $this->assertArrival('paused', $now - 60, 1, $site);

        // Only daily totals are left after thirty days.
        $this->sites->setEnabled($project, $site, true);
        $this->container['db']->table('footfall_events')->remove();
        $this->container['db']->table('footfall_daily')->insert([
            'site_id' => $site, 'day' => (int) gmdate('Ymd', $now - 40 * self::DAY), 'dim' => 'total', 'label' => '',
            'views' => 1, 'visitors' => 1, 'bounces' => 1, 'seconds' => 0,
        ]);
        $this->assertArrival('quiet', null, 0, $site);
    }

    // Catches: returning the shared site_id 0 row, counting past the window, or adding up other sites.
    public function testSetupCountsThisSitesDropsForSevenDays(): void
    {
        [$project, $site] = $this->site();
        $other = $this->sites->create($project, 'Other', 'other.example', time());
        $this->drop($site, 'domain', 2);
        $this->drop($site, 'domain', 1, 6);
        $this->drop($site, 'bot', 4, 3);
        $this->drop($site, 'dnt', 9, 7);
        $this->drop(0, 'site', 50);
        $this->drop(0, 'body', 50);
        $this->drop($other, 'rate', 50);
        $this->asManager($project);
        $result = $this->call('siteSetup', ['site_id' => $site]);
        $this->assertEquals(['domain' => 3, 'bot' => 4], $result['dropped_7d']);
        $this->assertStringNotContainsString('50', json_encode($result['dropped_7d']));
    }

    // Catches: a hint that blames the wrong thing.
    public function testSetupSaysWhyNothingArrives(): void
    {
        [$project, $site] = $this->site();
        $this->asManager($project);
        $hint = fn (): string => $this->call('siteSetup', ['site_id' => $site])['hint'];
        $this->assertStringContainsString('script-src and connect-src', $hint());
        $this->assertStringContainsString('https://kb.example', $hint());
        $this->assertStringContainsString("this site's tag", $hint());
        // A CSP path without a trailing slash matches only itself, so the hint names the origin.
        $this->container['configModel']->save(['application_url' => 'https://kb.example:8443/kanboard/']);
        $this->container['memoryCache']->flush();
        $this->assertStringContainsString('must allow https://kb.example:8443 in script-src', $hint());
        $this->drop($site, 'bot', 1);
        $this->assertStringContainsString('bots', $hint());
        $this->drop($site, 'domain', 5);
        $this->assertStringContainsString('www.example.com', $hint());
        $this->sites->setEnabled($project, $site, false);
        $this->assertStringContainsString('paused', $hint());
        $this->sites->setEnabled($project, $site, true);
        $this->pageView($site, time());
        $this->assertSame('', $hint());

        $this->assertTrue($this->container['configModel']->save(['application_url' => '']));
        $this->container['memoryCache']->flush();
        $result = $this->call('siteSetup', ['site_id' => $site]);
        $this->assertSame(['', 'application_url'], [$result['tag'], $result['tag_blocked']]);
        $this->assertStringContainsString('Settings > Application settings', $result['hint']);
    }

    // Catches: ignoring range or dimension, or a default that differs from the page.
    public function testSummaryAndTopReturnThePageFigures(): void
    {
        [$project, $site] = $this->site();
        $now = time();
        $this->pageView($site, $now);
        $this->pageView($site, $now - 10 * self::DAY);
        $this->asManager($project);
        $week = $this->call('siteSummary', ['site_id' => $site]);
        $this->assertSame('7d', $week['range']);
        $this->assertSame(1, $week['totals']['views']);
        $this->assertCount(7, $week['series']);
        $this->assertSame(2, $this->call('siteSummary', ['site_id' => $site, 'range' => '30d'])['totals']['views']);
        $top = $this->call('siteTop', ['site_id' => $site]);
        $this->assertSame(['7d', 'path'], [$top['range'], $top['dimension']]);
        $this->assertSame([['label' => '/article', 'views' => 1, 'visitors' => 1]], $top['rows']);
        $top = $this->call('siteTop', ['site_id' => $site, 'range' => '30d', 'dimension' => 'browser']);
        $this->assertSame([['label' => 'Firefox', 'views' => 2, 'visitors' => 2]], $top['rows']);
    }

    public function testSummaryComparesAndBothNarrowByFilters(): void
    {
        [$project, $site] = $this->site();
        $now = time();
        $this->pageView($site, $now - 60);
        $this->pageView($site, $now - 8 * self::DAY);
        $this->assertTrue($this->container['db']->table('footfall_events')->insert([
            'site_id' => $site, 'ts' => $now - 30, 'day' => (int) gmdate('Ymd', $now - 30), 'visitor' => str_repeat('c', 32), 'visit' => str_repeat('c', 16),
            'kind' => 0, 'path' => '/pricing', 'name' => '', 'source' => '', 'device' => 'mobile', 'browser' => 'Safari', 'country' => '',
        ]));
        $this->asManager($project);

        $week = $this->call('siteSummary', ['site_id' => $site, 'compare' => 'prev']);
        $this->assertSame([2, 2], [$week['totals']['views'], $week['totals']['visitors']]);
        $this->assertSame(['mode' => 'prev', 'views' => 1, 'visitors' => 1], array_intersect_key($week['compare'], array_flip(['mode', 'views', 'visitors'])));
        $this->assertSame(100.0, $week['compare']['change']['views'], 'Two views against one is +100%.');
        $this->assertArrayHasKey('bounce_rate', $week['totals'], 'The visit-aware figures come along.');
        $this->assertCount(7, $week['series']);

        $safari = $this->call('siteSummary', ['site_id' => $site, 'filters' => ['browser' => 'Safari']]);
        $this->assertSame(1, $safari['totals']['views']);
        $this->assertSame(['browser' => 'Safari'], $safari['filters']);
        $top = $this->call('siteTop', ['site_id' => $site, 'dimension' => 'path', 'filters' => ['device' => 'desktop']]);
        $this->assertSame([['label' => '/article', 'views' => 1, 'visitors' => 1, 'visits' => 1]], $top['rows']);

        $manifest = json_decode((string) file_get_contents(__DIR__.'/../mcp-tools.json'), true);
        $this->assertSame(array_keys(\Kanboard\Plugin\Footfall\Model\Query::FILTERS), $manifest['tools'][0]['argumentSchemas']['filters']['propertyNames']['enum'], 'The manifest lists the filters the report knows.');

        foreach ([['filters' => ['nope' => 'x']], ['filters' => ['browser' => ['x']]], ['compare' => 'lastweek']] as $bad) {
            try {
                $this->call('siteSummary', ['site_id' => $site] + $bad);
                $this->fail('Expected a refusal for '.json_encode($bad));
            } catch (\InvalidArgumentException $error) {
                $this->assertNotSame('', $error->getMessage());
            }
        }
    }

    // Catches: losing the DB-IP credit its licence asks for, or crediting it for another source or table.
    public function testCountryRowsCarryTheDatabaseCredit(): void
    {
        [$project, $site] = $this->site();
        $this->asManager($project);
        $state = $this->container['footfallState'];
        $country = ['site_id' => $site, 'dimension' => 'country'];
        $this->assertArrayNotHasKey('attribution', $this->call('siteTop', $country));
        $state->set('geo_active', 'dbip');
        $this->assertSame(
            ['text' => 'IP Geolocation by DB-IP', 'url' => 'https://db-ip.com'],
            $this->call('siteTop', $country)['attribution']
        );
        $this->assertArrayNotHasKey('attribution', $this->call('siteTop', ['site_id' => $site]));
        $state->set('geo_active', 'sapics');
        $this->assertArrayNotHasKey('attribution', $this->call('siteTop', $country));
    }

    // Catches: claimPageRun, Maintenance::run or a created country folder in a handler read-only tokens reach.
    public function testReadsWriteNothing(): void
    {
        [$project, $site] = $this->site();
        $this->pageView($site, time());
        $this->drop($site, 'bot', 1);
        $admin = $this->users($project)['admin'];
        $this->actAs($admin);
        $geo = $this->container['footfallGeoPaths']->dir();
        $before = $this->snapshot();
        $this->call('listSites', ['project_id' => $project]);
        $this->call('siteSetup', ['site_id' => $site]);
        foreach (['24h', '7d', '30d', '90d'] as $range) {
            $this->call('siteSummary', ['site_id' => $site, 'range' => $range]);
            $this->call('siteTop', ['site_id' => $site, 'range' => $range, 'dimension' => 'country']);
        }
        $this->call('countryStatus');
        $this->assertSame($before, $this->snapshot());
        $this->assertFileDoesNotExist($geo);
    }

    // Catches: a manager, member or logged-out caller reaching the server-wide country database.
    public function testCountryToolsAreForAdministratorsOnly(): void
    {
        $project = $this->project();
        $users = $this->users($project);
        $fetcher = $this->container['footfallFetcher'] = new FakeFetcher();
        $before = $this->snapshot();
        $calls = [
            ['countryStatus', []], ['chooseCountrySource', ['source' => 'off']],
            ['retryCountryInstall', []], ['continueCountryInstall', []],
        ];
        foreach (['viewer', 'member', 'manager', 'outsider', 'logged out'] as $role) {
            $this->actAs($users[$role] ?? null);
            foreach ($calls as [$handler, $args]) {
                $this->assertDenied($handler, $args, $role);
            }
        }
        $this->actAs($users['admin']);
        $this->container['api'] = new Server('', ['PHP_AUTH_USER' => 'jsonrpc']);
        foreach ($calls as [$handler, $args]) {
            $this->assertDenied($handler, $args, 'application token');
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $fetcher->calls);
    }

    // Catches: choosing without starting, a continue that does no work, and private installer fields in a reply.
    public function testAdministratorInstallsACountryDatabaseStepByStep(): void
    {
        $fetcher = $this->container['footfallFetcher'] = new FakeFetcher();
        $this->login('admin2', Role::APP_ADMIN);
        $file = $this->geoFixtureDir().'/fixture.mmdb';
        MmdbBuilder::write($file, ['8.8.8.0/24' => 'US', '1.1.1.0/24' => 'AU'], buildEpoch: time() - self::DAY);
        $url = Sources::urls('dbip', time())[0];
        $fetcher->files[$url] = ['body' => gzencode(file_get_contents($file)), 'etag' => '"private"', 'modified' => ''];

        $this->assertSame('idle', $this->call('countryStatus')['status']);
        $this->assertRefused('/no failed install/i', 'retryCountryInstall');
        $state = $this->call('chooseCountrySource', ['source' => 'dbip']);
        $this->assertSame(['running', 'preflight', 'dbip', 'off'], [$state['status'], $state['step'], $state['selected'], $state['active']]);
        $this->assertSame([], $fetcher->calls);

        $fetcher->statuses['head'][$url] = 500;
        $this->assertSame('failed', $this->call('continueCountryInstall')['status']);
        unset($fetcher->statuses['head'][$url]);
        $this->assertSame('running', $this->call('retryCountryInstall')['status']);
        for ($i = 0; $i < 10 && $state['status'] !== 'installed'; ++$i) {
            $state = $this->call('continueCountryInstall');
            $this->assertDoesNotMatchRegularExpression('~"(url|etag|sha256|live_etag)"|db-ip\.com/free|private|/tmp~', json_encode($state, JSON_UNESCAPED_SLASHES));
        }
        $this->assertSame(['installed', 'dbip'], [$state['status'], $state['active']]);
        $this->assertSame($state, $this->call('countryStatus'));

        $state = $this->call('chooseCountrySource', ['source' => 'off']);
        $this->assertSame(['off', 'off'], [$state['selected'], $state['active']]);
    }

    // Catches: reporting success when another process holds the installer.
    public function testAHeldInstallerLockIsAClearError(): void
    {
        $this->container['footfallFetcher'] = new FakeFetcher();
        $this->login('admin2', Role::APP_ADMIN);
        $this->assertSame('running', $this->call('chooseCountrySource', ['source' => 'dbip'])['status']);
        $this->assertSame('failed', $this->call('continueCountryInstall')['status']);
        $lock = fopen($this->container['footfallGeoPaths']->lock(), 'c');
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->assertRefused('/another country database task/i', 'chooseCountrySource', ['source' => 'off']);
            $this->assertRefused('/another country database task/i', 'retryCountryInstall');
        } finally {
            fclose($lock);
        }
        $this->assertSame('dbip', $this->call('countryStatus')['selected']);
    }

    private function assertArrival(string $state, ?int $last, int $recent, int $site): void
    {
        $result = $this->call('siteSetup', ['site_id' => $site]);
        $this->assertSame([$state, $last, $recent], [$result['state'], $result['last_hit_at'], $result['hits_24h']]);
    }

    private function call(string $handler, array $args = []): mixed
    {
        return ($this->handlers[$handler])($args);
    }

    private function assertDenied(string $handler, array $args, string $who = ''): void
    {
        try {
            $this->call($handler, $args);
        } catch (AccessDeniedException $error) {
            $this->assertSame((new AccessDeniedException())->getMessage(), $error->getMessage());
            return;
        }
        $this->fail(trim("$handler was allowed for $who ".json_encode($args)));
    }

    private function assertRefused(string $pattern, string $handler, array $args = []): void
    {
        try {
            $this->call($handler, $args);
        } catch (InvalidArgumentException $error) {
            $this->assertMatchesRegularExpression($pattern, $error->getMessage());
            return;
        }
        $this->fail("$handler was not refused");
    }

    private function site(string $name = 'Website', string $domain = 'example.com'): array
    {
        $project = $this->project($name);
        return [$project, $this->sites->create($project, $name, $domain, time())];
    }

    private function drop(int $site, string $reason, int $hits, int $daysAgo = 0): void
    {
        $this->assertTrue($this->container['db']->table('footfall_drops')->insert([
            'site_id' => $site, 'day' => (int) gmdate('Ymd', time() - $daysAgo * self::DAY), 'reason' => $reason, 'hits' => $hits,
        ]));
    }

    private function asManager(int $project): void
    {
        $this->member($project, $this->login('project-manager'), Role::PROJECT_MANAGER);
        $this->container['memoryCache']->flush();
    }

    private function users(int $project): array
    {
        $users = [];
        foreach (['viewer' => Role::PROJECT_VIEWER, 'member' => Role::PROJECT_MEMBER, 'manager' => Role::PROJECT_MANAGER] as $name => $role) {
            $this->member($project, $users[$name] = $this->login($name), $role);
        }
        $this->assertNotFalse($this->container['projectRoleModel']->create($project, 'Editors'));
        $this->member($project, $users['custom role'] = $this->login('custom'), 'Editors');
        $group = $this->container['groupModel']->create('Web team');
        $this->container['groupMemberModel']->addUser($group, $users['group member'] = $this->login('grouped'));
        $this->container['projectGroupRoleModel']->addGroup($project, $group, Role::PROJECT_MEMBER);
        $users['outsider'] = $this->login('outsider');
        $users['admin'] = $this->login('admin2', Role::APP_ADMIN);
        return $users;
    }

    private function actAs(?int $user): void
    {
        // hasProjectAccess caches by project, not by user.
        $this->container['memoryCache']->flush();
        $_SESSION = [];
        if ($user !== null) {
            $this->container['userSession']->initialize($this->container['userModel']->getById($user));
        }
    }

    private function snapshot(): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = $this->container['db']->table($table)->findAll();
        }
        return $rows;
    }
}
