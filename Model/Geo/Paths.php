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
        $dir = $this->container['footfallGeoDir'] ?? DATA_DIR.'/footfall/geo';
        return rtrim($dir, '/') ?: '/';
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
        return $this->secureDirectory() && $this->prepareDisposable($lock ?? $this->lock());
    }

    /** @return resource|false */
    public function openLock(string $path)
    {
        if (!$this->prepareLock($path)) {
            return false;
        }

        // Another caller may have created the lock after preparation.
        return self::createPrivateFile($path) ?: self::openTrustedFile($path, 'r+b');
    }

    /** @param resource $stream */
    public function lockStillCurrent($stream, string $path): bool
    {
        return self::fileStillCurrent($stream, $path);
    }

    public static function trustedFile(string $path, ?array $stat = null): bool
    {
        if ($stat === null) {
            clearstatcache(true, $path);
            $stat = @lstat($path);
        }
        return $stat !== false
            && ($stat['mode'] & 0170000) === 0100000
            && $stat['nlink'] === 1
            && (!extension_loaded('posix') || $stat['uid'] === posix_geteuid());
    }

    /** @param resource $stream */
    public static function fileStillCurrent($stream, string $path): bool
    {
        clearstatcache(true, $path);
        $pathStat = @lstat($path);
        $opened = fstat($stream);
        return $pathStat !== false && $opened !== false
            && self::trustedFile($path, $pathStat) && self::trustedFile($path, $opened)
            && $opened['dev'] === $pathStat['dev'] && $opened['ino'] === $pathStat['ino'];
    }

    /** @return resource|false */
    public static function openTrustedFile(string $path, string $mode = 'rb')
    {
        if (!self::trustedFile($path) || ($stream = @fopen($path, $mode)) === false) {
            return false;
        }
        if (!self::fileStillCurrent($stream, $path)) {
            fclose($stream);
            return false;
        }
        return $stream;
    }

    /** @return resource|false */
    public static function openNewFile(string $path)
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat !== false && (!self::trustedFile($path, $stat) || !@unlink($path))) {
            return false;
        }
        return self::createPrivateFile($path);
    }

    /** @return resource|false */
    private static function createPrivateFile(string $path)
    {
        $stream = @fopen($path, 'xb');
        if ($stream === false) {
            return false;
        }
        if (!self::fileStillCurrent($stream, $path) || !@chmod($path, 0600)) {
            fclose($stream);
            return false;
        }
        return $stream;
    }

    /** @return resource|false */
    public static function openPartForResume(string $path, int $offset)
    {
        $stream = self::openTrustedFile($path, 'r+b');
        if ($stream === false) {
            return false;
        }
        if ((fstat($stream)['size'] ?? -1) !== $offset || @fseek($stream, $offset) !== 0) {
            fclose($stream);
            return false;
        }
        return $stream;
    }

    private function secureDirectory(): bool
    {
        $dir = $this->dir();
        // For the default directory these are both components below DATA_DIR.
        $parent = dirname($dir);
        clearstatcache(true);
        if (is_link($parent) || is_link($dir)
            || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
            return false;
        }
        clearstatcache(true);
        if (is_link($parent) || is_link($dir) || !is_dir($dir)
            || (extension_loaded('posix') && @fileowner($dir) !== posix_geteuid())
            || !@chmod($dir, 0700)) {
            return false;
        }

        clearstatcache(true);
        $mode = @fileperms($dir);
        return !is_link($parent) && !is_link($dir) && is_dir($dir) && is_writable($dir)
            && (!extension_loaded('posix') || @fileowner($dir) === posix_geteuid())
            && $mode !== false && ($mode & 0777) === 0700;
    }

    private function prepareDisposable(string $path): bool
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            return true;
        }
        return self::trustedFile($path, $stat) ? @chmod($path, 0600) : @unlink($path);
    }

    public function ensure(): bool
    {
        if (!$this->secureDirectory()) {
            return false;
        }

        foreach ([$this->live(), $this->prev()] as $file) {
            $stat = @lstat($file);
            if ($stat !== false && !self::trustedFile($file, $stat)) {
                return false;
            }
        }
        foreach ([$this->lock(), $this->maintenanceLock(), $this->part(), $this->candidate(), $this->previousCopy(), $this->rollbackTemp()] as $file) {
            if (!$this->prepareDisposable($file)) {
                return false;
            }
        }
        foreach (self::PROTECTION as $name => $contents) {
            $path = $this->dir().'/'.$name;
            if (!$this->prepareDisposable($path)) {
                return false;
            }
            $stream = self::createPrivateFile($path);
            if ($stream !== false) {
                $written = @fwrite($stream, $contents);
                fclose($stream);
                if ($written !== strlen($contents)) {
                    return false;
                }
            }
            $stream = self::openTrustedFile($path);
            if ($stream === false) {
                return false;
            }
            $actual = @stream_get_contents($stream, strlen($contents) + 1);
            fclose($stream);
            if ($actual !== $contents) {
                return false;
            }
        }

        return true;
    }
}
