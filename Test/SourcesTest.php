<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Geo\Sources;

final class SourcesTest extends FootfallTestCase
{
    public function testUrlAndRedirectAllowlist(): void
    {
        $dbip = 'https://download.db-ip.com/free/dbip-country-lite-2026-12.mmdb.gz';
        $sapics = 'https://github.com/sapics/ip-location-db/releases/download/latest/user-country.mmdb';
        $asset = 'https://release-assets.githubusercontent.com/x?sig=1';
        foreach ([
            $dbip => true,
            $sapics => true,
            $asset => true,
            str_replace('https:', 'http:', $dbip) => false,
            str_replace('.com/', '.com.evil.test/', $dbip) => false,
            'https://download.db-ip.com/free/../etc/passwd' => false,
            str_replace('github.com', 'user@github.com', $sapics) => false,
            str_replace('github.com', 'github.com:8443', $sapics) => false,
            str_replace('github.com', 'github.com:443', $sapics) => true,
            $sapics.'?' => false,
            $sapics."\n" => false,
            'https://release-assets.githubusercontent.com\\@evil.test/x' => false,
        ] as $url => $expected) {
            $this->assertSame($expected, Sources::allowed($url), $url);
        }
        $this->assertTrue(Sources::redirectAllowed($sapics, $asset));
        $this->assertFalse(Sources::redirectAllowed($sapics, 'https://evil.test/x'));
        $this->assertFalse(Sources::redirectAllowed($dbip, $asset));
        $this->assertFalse(Sources::redirectAllowed($asset, $asset));
        $this->assertSame(
            ['https://download.db-ip.com/free/dbip-country-lite-2027-01.mmdb.gz', $dbip],
            Sources::urls('dbip', strtotime('2027-01-01 00:00:00 UTC'))
        );
        $this->assertSame([$sapics], Sources::urls('sapics', 0));
        $this->assertTrue(Sources::allowed(Sources::checksumUrl('sapics')));
        $this->assertSame(['text' => 'IP Geolocation by DB-IP', 'url' => 'https://db-ip.com'], Sources::attribution('dbip'));
    }
}
