<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\UserAgent;

final class UserAgentTest extends FootfallTestCase
{
    public function testBots(): void
    {
        foreach ([
            '', 'Googlebot', 'CRAWLER', 'Spider', 'Slurp', 'HeadlessChrome', 'Lighthouse',
            'Pingdom', 'Uptime', 'Monitor', 'curl/8.0', 'Wget', 'python-requests', 'HttpClient',
            'Scrapy', 'facebookexternalhit', 'Preview',
        ] as $ua) {
            $this->assertTrue(UserAgent::isBot($ua), $ua);
        }
        $this->assertFalse(UserAgent::isBot('Mozilla/5.0 Gecko/20100101 Firefox/120.0'));
    }

    public function testDevicesAndBrowsers(): void
    {
        foreach ([
            ['Windows NT 10.0; Chrome/120 Safari/537 Edg/120', 'desktop', 'Edge'],
            ['Android 10; Chrome/120 Mobile Safari/537 EdgA/120', 'phone', 'Edge'],
            ['iPhone; Mobile Safari/605 EdgiOS/120', 'phone', 'Edge'],
            ['Windows NT 10.0; Chrome/120 Safari/537 OPR/105', 'desktop', 'Opera'],
            ['Android 12; Mobile Chrome/120 Safari/537', 'phone', 'Chrome'],
            ['iPhone; CriOS/120 Mobile Safari/605', 'phone', 'Chrome'],
            ['Android 12; Chrome/120 Safari/537', 'tablet', 'Chrome'],
            ['iPad; Mobile Safari/605', 'tablet', 'Safari'],
            ['Macintosh; Version/17 Safari/605', 'desktop', 'Safari'],
            ['Windows NT 10.0; Firefox/120', 'desktop', 'Firefox'],
            ['iPhone; FxiOS/120 Mobile Safari/605', 'phone', 'Firefox'],
            ['Unknown Browser', 'desktop', 'Other'],
        ] as [$ua, $device, $browser]) {
            $this->assertSame($device, UserAgent::device($ua), $ua);
            $this->assertSame($browser, UserAgent::browser($ua), $ua);
        }
    }
}
