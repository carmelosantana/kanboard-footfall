<?php

namespace Kanboard\Plugin\Footfall\Test;

final class PathsTest extends FootfallTestCase
{
    public function testHardLinkedProtectionFileIsReplaced(): void
    {
        $paths = $this->container['footfallGeoPaths'];
        $path = $paths->dir().'/.htaccess';
        $this->assertTrue(mkdir(dirname($path), 0700));
        $target = dirname($path, 2).'/target';
        file_put_contents($target, 'preserve');
        $this->hardLink($target, $path);

        $this->assertTrue($paths->ensure());
        $this->assertSame("Require all denied\n", file_get_contents($path));
        $this->assertSame(1, lstat($path)['nlink']);
        $this->assertSame('preserve', file_get_contents($target));
    }

    public function testDefaultPathsRefuseSymlinkUnderDataDirectory(): void
    {
        $target = $this->geoFixtureDir();
        unset($this->container['footfallGeoDir']);
        $paths = $this->container['footfallGeoPaths'];
        $parent = DATA_DIR.'/footfall';
        $this->assertSame($parent.'/geo', $paths->dir());
        if (!is_writable(DATA_DIR) || file_exists($parent) || is_link($parent)) {
            $this->markTestSkipped('The data directory is read-only or already holds a footfall folder.');
        }
        $this->assertTrue(symlink($target, $parent));
        try {
            $this->assertFalse($paths->ensure());
            $this->assertFileDoesNotExist($target.'/geo');
        } finally {
            unlink($parent);
        }
    }
}
