<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Model\Sites;
use Kanboard\Plugin\Footfall\Plugin;
use KanboardTests\units\Base;

abstract class FootfallTestCase extends Base
{
    protected Sites $sites;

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
