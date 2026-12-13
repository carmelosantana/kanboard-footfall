<?php

namespace Kanboard\Plugin\Footfall\Model\Geo;

use Kanboard\Core\Base;

final class Paths extends Base
{
    private const LIVE = 'country.mmdb';
    private const PREV = 'country.prev.mmdb';
    private const PART = 'download.part';
    private const CANDIDATE = 'candidate.mmdb';
    private const PROTECTION = ['.htaccess' => "Require all denied\n", 'index.html' => ''];

    public function dir(): string
    {
        return $this->container['footfallGeoDir'] ?? DATA_DIR.'/footfall/geo';
    }

    public function live(): string
    {
        return $this->dir().'/'.self::LIVE;
    }

    public function prev(): string
    {
        return $this->dir().'/'.self::PREV;
    }

    public function part(): string
    {
        return $this->dir().'/'.self::PART;
    }

    public function candidate(): string
    {
        return $this->dir().'/'.self::CANDIDATE;
    }

    public function ensure(): bool
    {
        $dir = $this->dir();
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
            return false;
        }
        if (is_link($dir) || !is_writable($dir)) {
            return false;
        }

        foreach ([self::LIVE, self::PREV, self::PART, self::CANDIDATE, '.lock', ...array_keys(self::PROTECTION)] as $name) {
            if (is_link($dir.'/'.$name)) {
                return false;
            }
        }
        foreach (self::PROTECTION as $name => $contents) {
            $path = $dir.'/'.$name;
            $stream = @fopen($path, 'xb');
            if ($stream !== false) {
                $written = @fwrite($stream, $contents);
                fclose($stream);
                if ($written !== strlen($contents)) {
                    return false;
                }
            }
            if (is_link($path) || !is_file($path) || @file_get_contents($path, false, null, 0, strlen($contents) + 1) !== $contents) {
                return false;
            }
        }

        return true;
    }
}
