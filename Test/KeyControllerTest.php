<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Controller\FootfallKeyController;

final class KeyControllerTest extends FootfallTestCase
{
    public function testSignedInUsersManageOnlyTheirOwnKeys(): void
    {
        $this->assertSame(
            $this->container['applicationAccessMap']->getRoleHierarchy(Role::APP_USER),
            $this->container['applicationAccessMap']->getRoles('FootfallKeyController', 'save')
        );
        $owner = $this->login('owner');
        $controller = new FootfallKeyController($this->container);

        $this->pageRequest([], 'GET', ['name' => 'Grafana', 'csrf_token' => $this->container['token']->getCSRFToken()], false);
        $this->assertForbidden($controller->save(...));
        $this->pageRequest([], 'POST', ['name' => 'Grafana', 'csrf_token' => 'wrong'], false);
        $this->assertForbidden($controller->save(...));
        $this->assertSame([], $this->container['footfallKeys']->forUser($owner));

        $shown = '';
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('html')->willReturnCallback(function (string $html) use (&$shown): void {
            $this->assertSame(1, preg_match('~<code[^>]*id="footfall-new-key"[^>]*>(umami_[A-Za-z0-9]{40})</code>~', $html, $m));
            $shown = $m[1];
            $this->assertStringContainsString('footfall/api', $html, 'The page tells the user where the API lives.');
        });
        $this->container['response'] = $response;
        $this->pageRequest([], 'POST', ['name' => 'Grafana', 'csrf_token' => $this->container['token']->getCSRFToken()], false);
        $controller->save();
        $this->assertSame($owner, $this->container['footfallKeys']->userFor($shown, time()));
        $keyId = $this->container['footfallKeys']->forUser($owner)[0]['id'];

        $this->login('intruder');
        $this->container['response'] = $this->createMock(Response::class);
        $this->pageRequest(['key_id' => $keyId], 'POST', ['csrf_token' => $this->container['token']->getCSRFToken()], false);
        $this->assertForbidden($controller->remove(...));
        $this->assertCount(1, $this->container['footfallKeys']->forUser($owner));
    }

    public function testTheIndexListsKeysWithoutTheirTokens(): void
    {
        $owner = $this->login('owner');
        $token = $this->container['footfallKeys']->create($owner, 'Home <Assistant>', time());
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('html')->willReturnCallback(function (string $html) use ($token): void {
            $this->assertStringContainsString('Home &lt;Assistant&gt;', $html);
            $this->assertStringContainsString(substr($token, -4), $html);
            $this->assertStringNotContainsString($token, $html);
        });
        $this->container['response'] = $response;
        $this->pageRequest([], 'GET', [], false);
        (new FootfallKeyController($this->container))->index();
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
