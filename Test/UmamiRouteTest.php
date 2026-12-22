<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Controller\FootfallUmamiController;
use Kanboard\Plugin\Footfall\Plugin;
use PHPUnit\Framework\TestCase;

final class UmamiRouteTest extends TestCase
{
    public function testPrettyAndPathInfoRoutesMapToTheUmamiPath(): void
    {
        foreach ([
            ['/footfall/api/send', '/', '/api/send'],
            ['/kanboard/footfall/api/batch', '/kanboard/', '/api/batch'],
            ['/index.php/footfall/api/websites/6f1c2b8e-3a5d-4e7f-9b1a-2c3d4e5f6a7b/stats?startAt=1', '/', '/api/websites/6f1c2b8e-3a5d-4e7f-9b1a-2c3d4e5f6a7b/stats'],
            ['/footfall/api', '/', null],
            ['/other/api/send', '/', null],
            ['/footfall/api/../../etc', '/', null],
            ['', '/', null],
        ] as [$uri, $dir, $expected]) {
            $this->assertSame($expected, Plugin::umamiPath($uri, $dir), $uri);
        }
    }

    public function testQueryFallbackSplitsAnAppendedQuery(): void
    {
        // data-host-url="…/?controller=FootfallUmamiController&action=api&plugin=Footfall&p=" makes Umami post to …&p=/api/send.
        $this->assertSame(['/api/send', []], FootfallUmamiController::splitPath('/api/send'));
        $this->assertSame(
            ['/api/websites/x/stats', ['startAt' => '1', 'endAt' => '2']],
            FootfallUmamiController::splitPath('/api/websites/x/stats?startAt=1', ['endAt' => '2'])
        );
        $this->assertSame(['', []], FootfallUmamiController::splitPath('nope'));
    }
}
