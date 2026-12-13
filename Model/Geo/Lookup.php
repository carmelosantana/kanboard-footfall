<?php

namespace Kanboard\Plugin\Footfall\Model\Geo;

use Kanboard\Core\Base;
use Throwable;

final class Lookup extends Base
{
    public function country(string $ip, array $server): string
    {
        try {
            if ($this->footfallState->get('geo_source', 'off') !== 'header') {
                return '';
            }

            $header = $server['HTTP_CF_IPCOUNTRY'] ?? $server['HTTP_CLOUDFRONT_VIEWER_COUNTRY'] ?? '';
            if (!is_string($header) || !preg_match('/\A[A-Za-z]{2}\z/', $header)) {
                return '';
            }

            $code = strtoupper($header);
            return $code === 'XX' ? '' : $code;
        } catch (Throwable) {
            return '';
        }
    }
}
