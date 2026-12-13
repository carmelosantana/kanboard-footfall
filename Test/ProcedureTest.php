<?php

namespace Kanboard\Plugin\Footfall\Test;

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Response\ResponseBuilder;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Api\Procedure;
use ReflectionClass;

final class ProcedureTest extends FootfallTestCase
{
    private const SITE_KEYS = ['id', 'project_id', 'name', 'domain', 'enabled', 'public_id'];

    protected function initializePlugin(): void
    {
        $this->container['api'] = new Server('', []);
        parent::initializePlugin();
    }

    public function testMemberGetsOnlyDocumentedDataThroughRegisteredProcedures(): void
    {
        $project = $this->project();
        $now = time();
        $site = $this->sites->create($project, 'Website', 'example.com', $now);
        $this->member($project, $this->login('member'));
        $this->pageView($site, $now);

        $handler = $this->container['api']->getProcedureHandler();
        $sites = $handler->executeProcedure('getFootfallSites', ['project_id' => '0'.$project]);
        $stats = $handler->executeProcedure('getFootfallStats', ['site_id' => (string) $site]);
        $top = $handler->executeProcedure('getFootfallTop', ['site_id' => $site]);

        $this->assertCount(1, $sites);
        $this->assertEqualsCanonicalizing(self::SITE_KEYS, array_keys($sites[0]));
        $this->assertSame($site, (int) $sites[0]['id']);
        $this->assertSame($project, (int) $sites[0]['project_id']);
        $this->assertEqualsCanonicalizing(['site', 'range', 'totals', 'series'], array_keys($stats));
        $this->assertEqualsCanonicalizing(['site', 'range', 'dimension', 'rows'], array_keys($top));
        $this->assertSame($sites[0], $stats['site']);
        $this->assertSame($sites[0], $top['site']);
        $this->assertSame('7d', $stats['range']);
        $this->assertSame('7d', $top['range']);
        $this->assertSame('path', $top['dimension']);
        $this->assertSame(1, $stats['totals']['views']);
        $this->assertSame(1, array_sum(array_column($stats['series'], 'views')));
        $this->assertSame([['label' => '/article', 'views' => 1, 'visitors' => 1]], $top['rows']);
        $browser = $handler->executeProcedure('getFootfallTop', ['site_id' => $site, 'dimension' => 'browser']);
        $this->assertSame('browser', $browser['dimension']);
        $this->assertSame([['label' => 'Firefox', 'views' => 1, 'visitors' => 1]], $browser['rows']);
        $this->assertPrivateKeysAbsent([$sites, $stats, $top, $browser]);
    }

    public function testServerDispatchesOnlyRegisteredProcedureNames(): void
    {
        $project = $this->project();
        $site = $this->sites->create($project, 'Website', 'example.com', time());
        $this->member($project, $this->login('rpc-member'));
        $this->pageView($site, time());

        $calls = [
            ['getFootfallSites', ['project_id' => $project]],
            ['getFootfallSites', [$project]],
            ['getFootfallStats', ['site_id' => $site]],
            ['getFootfallStats', [$site]],
            ['getFootfallTop', ['site_id' => $site, 'dimension' => 'browser']],
            ['getFootfallTop', [$site, '7d', 'browser']],
            ['__construct', [[]]],
            ['noSuchProcedure', []],
        ];
        $handler = $this->container['api']->getProcedureHandler();
        $responseBuilder = new class extends ResponseBuilder {
            public function sendHeaders(): void
            {
            }
        };
        $responses = [];
        foreach ($calls as $index => [$method, $params]) {
            $request = json_encode(['jsonrpc' => '2.0', 'id' => $index + 1, 'method' => $method, 'params' => $params]);
            $server = new Server($request, [], $responseBuilder, procedureHandler: $handler);
            $responses[] = json_decode($server->execute(), true, flags: JSON_THROW_ON_ERROR);
        }

        $this->assertSame($project, (int) $responses[0]['result'][0]['project_id']);
        $this->assertSame($responses[0]['result'], $responses[1]['result']);
        $this->assertSame(1, $responses[2]['result']['totals']['views']);
        $this->assertSame($responses[2]['result'], $responses[3]['result']);
        $this->assertSame('Firefox', $responses[4]['result']['rows'][0]['label']);
        $this->assertSame($responses[4]['result'], $responses[5]['result']);
        $this->assertSame(-32601, $responses[6]['error']['code']);
        $this->assertSame(-32601, $responses[7]['error']['code']);
    }

    public function testGroupMemberAndAdministratorHaveCoreProjectAccess(): void
    {
        $project = $this->project();
        $site = $this->sites->create($project, 'Website', 'example.com', time());
        $group = $this->container['groupModel']->create('Web team');
        $user = $this->login('group-member');
        $this->assertTrue($this->container['groupMemberModel']->addUser($group, $user));
        $this->assertTrue($this->container['projectGroupRoleModel']->addGroup($project, $group, Role::PROJECT_MEMBER));

        $procedure = new Procedure($this->container);
        $this->assertSame($site, (int) $procedure->getFootfallSites($project)[0]['id']);
        $this->login('administrator', Role::APP_ADMIN);
        $this->assertSame($site, (int) $procedure->getFootfallStats($site)['site']['id']);
        $this->assertDenied(fn () => $procedure->getFootfallSites(999999));
    }

    public function testDeniedCallsUseTheSameException(): void
    {
        $project = $this->project();
        $foreign = $this->project('Private site');
        $site = $this->sites->create($project, 'Website', 'example.com', time());
        $foreignSite = $this->sites->create($foreign, 'Private site', 'private.example.com', time());
        $this->member($project, $this->login('member'));

        $procedure = new Procedure($this->container);
        foreach ([0, -1, 999999, 'abc', '1 OR 1', [1], 1.5, null, true, str_repeat('9', 30)] as $id) {
            $this->assertDenied(fn () => $procedure->getFootfallSites($id));
            $this->assertDenied(fn () => $procedure->getFootfallStats($id));
            $this->assertDenied(fn () => $procedure->getFootfallTop($id));
        }
        $this->assertDenied(fn () => $procedure->getFootfallSites($foreign));
        $this->assertDenied(fn () => $procedure->getFootfallStats($foreignSite));
        $this->assertDenied(fn () => $procedure->getFootfallTop($foreignSite));
        foreach (['unknown', ['7d'], null] as $range) {
            $this->assertDenied(fn () => $procedure->getFootfallStats($site, $range));
            $this->assertDenied(fn () => $procedure->getFootfallTop($site, $range));
        }
        foreach (['unknown', ['path'], null] as $dimension) {
            $this->assertDenied(fn () => $procedure->getFootfallTop($site, '7d', $dimension));
        }

        // An application token is refused even if a member's session is already present.
        $this->container['api'] = new Server('', ['PHP_AUTH_USER' => 'jsonrpc']);
        $this->assertDenied(fn () => $procedure->getFootfallSites($project));
        $this->assertDenied(fn () => $procedure->getFootfallStats($site));
        $this->assertDenied(fn () => $procedure->getFootfallTop($site));

        $this->container['api'] = new Server('', []);
        $_SESSION = [];
        $this->assertDenied(fn () => $procedure->getFootfallSites($project));
        $this->assertDenied(fn () => $procedure->getFootfallStats($site));
        $this->assertDenied(fn () => $procedure->getFootfallTop($site));
    }

    public function testOnlyExpectedMethodsAreDeclared(): void
    {
        $methods = (new ReflectionClass(Procedure::class))->getMethods();
        $this->assertEqualsCanonicalizing(
            ['__construct', 'getFootfallSites', 'getFootfallStats', 'getFootfallTop'],
            array_map(static fn ($method) => $method->getName(), $methods)
        );
        foreach ($methods as $method) {
            $this->assertTrue($method->isPublic());
            if (!$method->isConstructor()) {
                foreach ($method->getParameters() as $parameter) {
                    $this->assertFalse($parameter->hasType());
                }
            }
        }
    }

    private function assertDenied(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected AccessDeniedException');
        } catch (AccessDeniedException $exception) {
            $this->assertSame((new AccessDeniedException())->getMessage(), $exception->getMessage());
        }
    }

    private function assertPrivateKeysAbsent(array $result): void
    {
        foreach (['visitor', 'salt', 'geo_state', 'url', 'etag'] as $key) {
            $this->assertArrayNotHasKey($key, $result);
        }
        foreach ($result as $value) {
            if (is_array($value)) {
                $this->assertPrivateKeysAbsent($value);
            }
        }
    }
}
