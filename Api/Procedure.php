<?php

namespace Kanboard\Plugin\Footfall\Api;

use Pimple\Container;

final class Procedure
{
    public function __construct(private readonly Container $container)
    {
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
