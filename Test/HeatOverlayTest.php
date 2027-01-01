<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Http\Response;
use Kanboard\Plugin\Footfall\Controller\FootfallController;
use Kanboard\Plugin\Footfall\Model\Heat;

final class HeatOverlayTest extends FootfallTestCase
{
    private const NOW = 1797116400;
    private const DAY = 20261212;

    private int $projectId;
    private int $siteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectId = $this->project();
        $this->siteId = $this->sites->create($this->projectId, 'Site', 'example.com', self::NOW);
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['heatmaps' => true]));
        $heat = $this->container['footfallHeat'];
        for ($i = 0; $i < 6; $i++) {
            $clicks = [['button#buy', 'Buy now', 3, 10, $i === 5 ? 1 : 0]];
            if ($i === 0) {
                $clicks[] = ['a.rare', 'Rare', 1, 1, 0];
            }
            $heat->add($this->siteId, self::DAY, '/pricing', 'desktop', $clicks, 8, 'v'.$i);
        }
        for ($i = 0; $i < 3; $i++) {
            $heat->add($this->siteId, self::DAY, '/pricing', 'desktop', [], 2, 'w'.$i);
        }
    }

    public function testATokenNamesOneSitePageAndRangeAndExpires(): void
    {
        $heat = $this->container['footfallHeat'];
        $token = $heat->overlayToken($this->siteId, '/pricing', self::DAY - 6, self::DAY, self::NOW);
        $this->assertMatchesRegularExpression('~\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}\z~', $token);
        $this->assertSame(['site' => $this->siteId, 'path' => '/pricing', 'first' => self::DAY - 6, 'last' => self::DAY], $heat->overlayClaims($token, self::NOW + 60));
        $this->assertNull($heat->overlayClaims($token, self::NOW + Heat::OVERLAY_SECONDS + 1), 'Expired.');
        [$body, $mac] = explode('.', $token);
        $forged = rtrim(strtr(base64_encode((string) json_encode(['s' => $this->siteId + 1, 'p' => '/pricing', 'f' => self::DAY - 6, 'l' => self::DAY, 'e' => self::NOW + 600])), '+/', '-_'), '=');
        foreach ([$forged.'.'.$mac, $body.'.'.str_repeat('A', 43), $body, '', 'a.b.c'] as $bad) {
            $this->assertNull($heat->overlayClaims($bad, self::NOW), $bad);
        }
    }

    public function testTheApiAnswersATokenWithCountersAboveTheThresholdOnly(): void
    {
        $token = $this->container['footfallHeat']->overlayToken($this->siteId, '/pricing', self::DAY - 6, self::DAY, self::NOW);
        $reply = $this->container['footfallUmami']->handle('GET', '/api/heat', ['token' => $token], '', [], '198.51.100.1', self::NOW + 5);
        $this->assertSame(200, $reply['status']);
        $data = json_decode($reply['body'], true);
        $this->assertSame('/pricing', $data['path']);
        $this->assertSame([['selector' => 'button#buy', 'label' => 'Buy now', 'clicks' => 6, 'rage' => 1]], $data['elements'], 'a.rare has one click, under the threshold.');
        $this->assertCount(11, $data['reach']);
        $this->assertSame(100, $data['reach'][0]);
        $this->assertSame('no-store', $reply['headers']['Cache-Control']);

        foreach (['', 'junk', $token.'x'] as $bad) {
            $this->assertSame(403, $this->container['footfallUmami']->handle('GET', '/api/heat', ['token' => $bad], '', [], '198.51.100.1', self::NOW)['status']);
        }
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['heatmaps' => false]));
        $this->assertSame(403, $this->container['footfallUmami']->handle('GET', '/api/heat', ['token' => $token], '', [], '198.51.100.1', self::NOW)['status'], 'Turning heatmaps off closes open overlays.');
    }

    public function testTheHeatCardOffersOpenOnPageExceptOnAShareLink(): void
    {
        $now = time();
        $this->pageView($this->siteId, $now - 60);
        $heat = $this->container['footfallHeat'];
        for ($i = 0; $i < 5; $i++) {
            $heat->add($this->siteId, (int) gmdate('Ymd', $now), '/today', 'desktop', [['button#go', 'Go', 2, 2, 0]], 5, 'v'.$i);
        }
        $html = '';
        $response = $this->createMock(Response::class);
        $response->method('withHeader')->willReturnSelf();
        $response->method('html')->willReturnCallback(function (string $out) use (&$html): void {
            $html = $out;
        });
        $this->container['response'] = $response;
        $this->login('boss', \Kanboard\Core\Security\Role::APP_ADMIN);
        $this->pageRequest(['project_id' => $this->projectId, 'site_id' => $this->siteId, 'view' => 'experience', 'range' => '7d'], 'GET', [], false);
        (new FootfallController($this->container))->show();
        $this->assertMatchesRegularExpression('~<a[^>]+href="[^"]*action=heatOverlay[^"]*heat=%2Ftoday[^"]*range=7d[^"]*"[^>]*target="_blank" rel="noopener"[^>]*>Open on page~', $html);

        $token = $this->sites->setShare($this->projectId, $this->siteId, true);
        $this->pageRequest(['token' => $token, 'view' => 'experience', 'range' => '7d'], 'GET', [], false);
        (new \Kanboard\Plugin\Footfall\Controller\FootfallShareController($this->container))->show();
        $this->assertStringContainsString('ff-heat', $html);
        $this->assertStringNotContainsString('heatOverlay', $html);
    }

    /**
     * A page that goes on by itself, no redirect: someone who had to log in first comes from the login page's form, and since
     * Kanboard 1.2.61 a browser stops a form that leads to another address, redirects included.
     */
    public function testOpenOnPageSendsTheViewerToTheSiteWithATokenInTheFragment(): void
    {
        $location = $this->openOnPage('/pricing');
        $this->assertMatchesRegularExpression('~\Ahttps://example\.com/pricing#footfall-heat=[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}\z~', $location);
        $claims = $this->container['footfallHeat']->overlayClaims(substr($location, strpos($location, '=') + 1), time());
        $this->assertSame([$this->siteId, '/pricing'], [$claims['site'], $claims['path']]);
    }

    public function testOpenOnPageKeepsAnOddPathInsideItsAddress(): void
    {
        foreach (['/a"><script>x</script>' => '/a"><script>x</script>', "/b?q=1&r=\'é c#d" => "/b?q=1&r=\'é c%23d", '/100%25' => '/100%25'] as $path => $expected) {
            $this->assertStringStartsWith('https://example.com'.$expected.'#footfall-heat=', $this->openOnPage($path));
        }
    }

    /** @return string where the page goes on to */
    private function openOnPage(string $path): string
    {
        $html = '';
        $headers = [];
        $response = $this->createMock(Response::class);
        $response->expects($this->never())->method('redirect');
        $response->method('withHeader')->willReturnCallback(function (string $name, string $value) use (&$headers, $response): Response {
            $headers[$name] = $value;
            return $response;
        });
        $response->method('html')->willReturnCallback(function (string $out) use (&$html): void {
            $html = $out;
        });
        $this->container['response'] = $response;
        $this->pageRequest(['project_id' => $this->projectId, 'site_id' => $this->siteId, 'heat' => $path, 'range' => '7d'], 'GET', [], false);
        (new FootfallController($this->container))->heatOverlay();
        $this->assertSame('no-store', $headers['Cache-Control'] ?? null, 'The address carries a token.');
        $this->assertStringNotContainsString('<script', $html);
        $this->assertSame(1, preg_match('~<meta http-equiv="refresh" content="0;url=([^"]*)">~', $html, $refresh));
        $this->assertSame(1, preg_match('~<a href="([^"]*)">~', $html, $link));
        $this->assertSame($refresh[1], $link[1]);
        return html_entity_decode($link[1], ENT_QUOTES);
    }
}
