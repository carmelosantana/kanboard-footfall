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

    public function lock(): string
    {
        return $this->dir().'/.lock';
    }

    public function maintenanceLock(): string
    {
        return $this->dir().'/.maintain.lock';
    }

    public function previousCopy(): string
    {
        return $this->dir().'/previous.tmp';
    }

    public function rollbackTemp(): string
    {
        return $this->dir().'/rollback.tmp';
    }

    public function prepareLock(?string $lock = null): bool
    {
        $lock ??= $this->lock();
        $dir = $this->dir();
        clearstatcache(true);
        return !is_link(dirname($dir))
            && !is_link($dir)
            && (is_dir($dir) || @mkdir($dir, 0700, true) || is_dir($dir))
            && !is_link($lock)
            && (!file_exists($lock) || is_file($lock));
    }

    /** @return resource|false */
    public static function openNewFile(string $path)
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat !== false && (!self::isRegularFile($path, $stat) || !@unlink($path))) {
            return false;
        }
        return @fopen($path, 'xb');
    }

    /** @return resource|false */
    public static function openPartForResume(string $path, int $offset)
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || !self::isRegularFile($path, $stat)) {
            return false;
        }
        $stream = @fopen($path, 'r+b');
        if ($stream === false) {
            return false;
        }
        $opened = @fstat($stream);
        if ($opened === false || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']
            || $opened['size'] !== $offset || @fseek($stream, $offset) !== 0) {
            fclose($stream);
            return false;
        }
        return $stream;
    }

    private static function isRegularFile(string $path, array $stat): bool
    {
        return !is_link($path) && ($stat['mode'] & 0170000) === 0100000;
    }

    public function ensure(): bool
    {
        $dir = $this->dir();
        if (!$this->prepareLock() || !@chmod($dir, 0700)) {
            return false;
        }
        clearstatcache(true);
        $mode = @fileperms($dir);
        if (!is_dir($dir) || is_link($dir) || is_link(dirname($dir)) || !is_writable($dir)
            || (extension_loaded('posix') && @fileowner($dir) !== posix_geteuid())
            || $mode === false || ($mode & 0077) !== 0) {
            return false;
        }

        foreach ([$this->live(), $this->prev(), $this->part(), $this->candidate(), $this->previousCopy(), $this->rollbackTemp()] as $file) {
            if (is_link($file) || (file_exists($file) && !is_file($file))) {
                return false;
            }
        }
        foreach (self::PROTECTION as $name => $contents) {
            $path = $dir.'/'.$name;
            if (is_link($path) || (file_exists($path) && !is_file($path))) {
                return false;
            }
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
