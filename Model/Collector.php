<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use Throwable;

final class Collector extends Base
{
    public function handle(string $method, string $body, array $server, string $ip, int $now): array
    {
        $headers = ['Cache-Control' => 'no-store'];
        if ($method !== 'POST') {
            return ['status' => 405, 'headers' => $headers];
        }

        try {
            $this->footfallIngest->record($body, $server, $ip, $now);
        } catch (Throwable) {
            // The public response must stay the same even if recording fails.
        }

        return ['status' => 204, 'headers' => $headers];
    }
}
