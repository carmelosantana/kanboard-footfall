<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Geo\Lookup;
use Kanboard\Plugin\Footfall\Test\Support\MmdbBuilder;

require_once __DIR__.'/Support/MmdbBuilder.php';

final class LookupTest extends FootfallTestCase
{
    public function testActiveSourceAndReaderCache(): void
    {
        $this->container['footfallGeoDir'] = $this->geoFixtureDir().'/geo';
        $paths = $this->container['footfallGeoPaths'];
        $this->assertTrue($paths->ensure());
        MmdbBuilder::write($paths->live(), ['8.8.8.0/24' => 'US']);
        $state = $this->container['footfallState'];
        $lookup = $this->container['footfallLookup'];

        $state->set('geo_source', 'dbip');
        $this->assertSame('', $lookup->country('8.8.8.8'));
        $state->set('geo_active', 'off');
        $this->assertSame('', $lookup->country('8.8.8.8'));
        $state->set('geo_active', 'dbip');
        $this->assertSame('US', $lookup->country('8.8.8.8'));
        rename($paths->live(), $paths->prev());
        file_put_contents($paths->live(), 'corrupt');
        $this->assertSame('US', $lookup->country('8.8.8.8'));
        $this->assertSame('', (new Lookup($this->container))->country('8.8.8.8'));
        $state->set('geo_active', 'off');
        $this->assertSame('', $lookup->country('8.8.8.8'));
    }

    public function testHardLinkedCountryDatabaseIsRejectedByLookupAndInstaller(): void
    {
        $base = $this->geoFixtureDir();
        $this->container['footfallGeoDir'] = $base.'/geo';
        $paths = $this->container['footfallGeoPaths'];
        $this->assertTrue($paths->ensure());
        $target = $base.'/target.mmdb';
        MmdbBuilder::write($target, ['8.8.8.0/24' => 'US']);
        $this->container['footfallState']->set('geo_active', 'dbip');
        $lookup = $this->container['footfallLookup'];
        $this->hardLink($target, $paths->live());

        $this->assertSame('', $lookup->country('8.8.8.8'));
        $this->assertFalse($paths->ensure());
        $this->assertSame(2, lstat($paths->live())['nlink']);
        unlink($paths->live());
        rename($target, $paths->live());
        $this->assertSame('US', $lookup->country('8.8.8.8'));
    }

    public function testTorCountryHeaderIsIgnoredForBothProviders(): void
    {
        $this->container['footfallState']->set('geo_active', 'header');
        $lookup = $this->container['footfallLookup'];
        foreach (['HTTP_CF_IPCOUNTRY', 'HTTP_CLOUDFRONT_VIEWER_COUNTRY'] as $header) {
            $this->assertSame('', $lookup->country('8.8.8.8', [$header => 'T1']));
        }
    }

    public function testPathsCreateAProtectedFolderAndHandleSymlinks(): void
    {
        $base = $this->geoFixtureDir();
        $this->container['footfallGeoDir'] = $base.'/geo';
        $paths = $this->container['footfallGeoPaths'];
        $this->assertSame($base.'/geo', $paths->dir());
        $this->assertTrue(symlink($base, $paths->dir()));
        $this->container['footfallGeoDir'] = $base.'/geo/';
        $this->assertFalse($paths->ensure());
        unlink($paths->dir());

        $this->assertTrue($paths->ensure());
        $this->assertSame(0700, fileperms($paths->dir()) & 0777);
        $this->assertSame("Require all denied\n", file_get_contents($paths->dir().'/.htaccess'));
        $this->assertSame('', file_get_contents($paths->dir().'/index.html'));

        foreach ([$paths->live(), $paths->prev()] as $path) {
            $this->assertTrue(symlink($base.'/missing', $path));
            $this->assertFalse($paths->ensure(), basename($path));
            $this->assertTrue(unlink($path));
        }
        foreach ([$paths->part(), $paths->candidate(), $paths->lock(), $paths->maintenanceLock(), $paths->dir().'/.htaccess', $paths->dir().'/index.html'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
            $this->assertTrue(symlink($base.'/missing', $path));
            $this->assertTrue($paths->ensure(), basename($path));
            $this->assertFalse(is_link($path));
        }
    }
}
