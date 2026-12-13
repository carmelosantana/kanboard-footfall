<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Controller\FootfallCollectController;
use ReflectionClass;
use ReflectionMethod;

final class AccessMapTest extends FootfallTestCase
{
    public function testOnlyCollectHasPublicAccess(): void
    {
        $map = $this->container['applicationAccessMap'];
        $this->assertContains(Role::APP_PUBLIC, $map->getRoles('FootfallCollectController', 'collect'));
        $this->assertNotContains(Role::APP_PUBLIC, $map->getRoles('FootfallCollectController', 'script'));
        foreach (['FootfallController', 'FootfallSiteController', 'FootfallGeoController'] as $controller) {
            $this->assertNotContains(Role::APP_PUBLIC, $map->getRoles($controller, 'collect'));
        }
    }

    public function testCollectIsTheOnlyPublicMethodDeclaredByTheController(): void
    {
        $controller = new ReflectionClass(FootfallCollectController::class);
        $actions = [];
        foreach ($controller->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() === $controller->getName()) {
                $actions[] = $method->getName();
            }
        }
        $this->assertSame(['collect'], $actions);
    }

    public function testCollectClosesTheSessionWithoutChangingIt(): void
    {
        $controller = new ReflectionClass(FootfallCollectController::class);
        $source = file_get_contents($controller->getFileName());
        $this->assertStringContainsString('session_abort(', $source);
        $this->assertStringNotContainsString('session_destroy(', $source);
        $this->assertStringNotContainsString('session_regenerate_id(', $source);
    }

    public function testCollectReadsServerVariablesThroughTheRequest(): void
    {
        $controller = new ReflectionClass(FootfallCollectController::class);
        $source = file_get_contents($controller->getFileName());
        $this->assertStringContainsString('->getServerVariable(', $source);
        $this->assertStringNotContainsString('filter_has_var(', $source);
    }
}
