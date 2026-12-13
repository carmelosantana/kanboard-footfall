<?php

namespace Kanboard\Plugin\Footfall\Api;

use JsonRPC\Exception\AccessDeniedException;
use Pimple\Container;

final class Procedure
{
    private readonly Container $container;

    public function __construct($container)
    {
        // withObject also sees the constructor, so reject wire values before assigning it.
        if (!$container instanceof Container || isset($this->container)) {
            throw new AccessDeniedException();
        }
        $this->container = $container;
    }

    public function getFootfallSites($project_id): array
    {
        return $this->container['footfallAccess']->sites($project_id);
    }

    public function getFootfallStats($site_id, $range = '7d'): array
    {
        return $this->container['footfallAccess']->stats($site_id, $range, time());
    }

    public function getFootfallTop($site_id, $range = '7d', $dimension = 'path'): array
    {
        return $this->container['footfallAccess']->top($site_id, $range, $dimension, time());
    }
}
