<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;

final class UmamiApi extends Base
{
    /** @return array{int, array} */
    public function get(string $path, array $query, array $server, int $now): array
    {
        return [404, ['message' => 'Not found.']];
    }
}
