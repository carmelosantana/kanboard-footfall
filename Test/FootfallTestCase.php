<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Http\Request;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Model\Sites;
use Kanboard\Plugin\Footfall\Plugin;
use KanboardTests\units\Base;

abstract class FootfallTestCase extends Base
{
    protected Sites $sites;
    private ?string $geoFixture = null;

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('Footfall');
        $this->sites = $this->container['footfallSites'];
    }

    protected function project(string $name = 'Site'): int
    {
        return $this->container['projectModel']->create(['name' => $name]);
    }

    protected function pageRequest(array $query, string $method = 'GET', array $post = [], bool $ajax = true, array $server = []): void
    {
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => $method,
            'PHP_SELF' => '/index.php',
        ] + $server + ($ajax ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []), $query, $post);
    }

    protected function geoFixtureDir(): string
    {
        $this->geoFixture = sys_get_temp_dir().'/footfall-'.bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($this->geoFixture, 0700));
        return $this->geoFixture;
    }

    protected function tearDown(): void
    {
        if ($this->geoFixture !== null) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->geoFixture, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                if (!$file->isLink() && $file->isDir()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($this->geoFixture);
        }
        parent::tearDown();
    }

    protected function login(string $name, string $role = Role::APP_USER): int
    {
        $users = $this->container['userModel'];
        $id = $users->create(['username' => $name, 'role' => $role]);
        $this->container['userSession']->initialize($users->getById($id));
        return $id;
    }

    protected function member(int $projectId, int $userId, string $role = Role::PROJECT_MEMBER): void
    {
        $this->assertTrue($this->container['projectUserRoleModel']->addUser($projectId, $userId, $role));
    }
}
