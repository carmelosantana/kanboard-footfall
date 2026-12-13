<?php

namespace Kanboard\Plugin\Footfall\Model\Geo;

use Kanboard\Core\Base;
use Throwable;

final class Lookup extends Base
{
    private ?MmdbReader $reader = null;

    public function clearReader(): void
    {
        $this->reader?->close();
        $this->reader = null;
    }

    public function country(string $ip, array $server = []): string
    {
        try {
            $source = $this->footfallState->get('geo_active', 'off');
            if ($source === 'dbip' || $source === 'sapics') {
                if ($this->reader === null) {
                    $paths = $this->footfallGeoPaths;
                    $file = $paths->live();
                    if (is_link($paths->dir()) || is_link($file) || !is_file($file)) {
                        return '';
                    }
                    $this->reader = new MmdbReader($file);
                }
                return $this->reader->country($ip);
            }
            if ($source !== 'header') {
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
