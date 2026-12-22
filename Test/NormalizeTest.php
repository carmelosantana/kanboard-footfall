<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Normalize;
use Kanboard\Plugin\Footfall\Model\UserAgent;
use PHPUnit\Framework\TestCase;

final class NormalizeTest extends TestCase
{
    public function testChannelGroupsSourcesAndCampaigns(): void
    {
        foreach ([
            [['', '', '', false], 'Direct'],
            [['google.com', '', '', false], 'Organic search'],
            [['www.google.co.uk', '', '', false], 'Organic search'],
            [['duckduckgo.com', '', '', false], 'Organic search'],
            [['chatgpt.com', '', '', false], 'AI assistants'],
            [['perplexity.ai', '', '', false], 'AI assistants'],
            [['news.ycombinator.com', '', '', false], 'Social'],
            [['l.instagram.com', '', '', false], 'Social'],
            [['blog.example.org', '', '', false], 'Referral'],
            [['', 'newsletter', 'email', false], 'Email'],
            [['', 'newsletter', '', false], 'Campaign'],
            [['google.com', 'google', 'cpc', false], 'Paid search'],
            [['google.com', '', '', true], 'Paid search'],
            [['facebook.com', '', '', true], 'Paid social'],
            [['', '', '', true], 'Paid other'],
            [['', 'instagram', 'social', false], 'Social'],
        ] as [$args, $expected]) {
            $this->assertSame($expected, Normalize::channel(...$args), implode(',', array_map('strval', $args)));
        }
    }

    public function testUrlKeepsPathAndCampaignOnly(): void
    {
        $url = Normalize::url('https://shop.test/checkin/abc?utm_source=News%20Letter&utm_medium=email&utm_campaign=w26&utm_content=hero&utm_term=x&gclid=SECRET&token=t#frag');
        $this->assertSame('/checkin/abc', $url['path']);
        $this->assertSame(['source' => 'News Letter', 'medium' => 'email', 'campaign' => 'w26', 'content' => 'hero', 'term' => 'x'], $url['utm']);
        $this->assertTrue($url['paid']);
        $this->assertStringNotContainsString('SECRET', json_encode($url));

        $relative = Normalize::url('/a/b?x=1');
        $this->assertSame('/a/b', $relative['path']);
        $this->assertFalse($relative['paid']);
        $this->assertSame('', $relative['utm']['source']);

        $this->assertSame('', Normalize::url('javascript:alert(1)')['path']);
        $this->assertSame(255, strlen(Normalize::url('/'.str_repeat('é', 300))['path']) <= 255 ? 255 : 0);
    }

    public function testReferrerHostDropsSelfAndPaths(): void
    {
        $this->assertSame('google.com', Normalize::referrerHost('https://www.google.com/search?q=x', 'shop.test'));
        $this->assertSame('', Normalize::referrerHost('https://shop.test/page', 'shop.test'));
        $this->assertSame('', Normalize::referrerHost('https://www.shop.test/page', 'shop.test'));
        $this->assertSame('', Normalize::referrerHost('/same-site-path', 'shop.test'));
        $this->assertSame('', Normalize::referrerHost('not a url', 'shop.test'));
        $this->assertSame('news.ycombinator.com', Normalize::referrerHost('news.ycombinator.com', 'shop.test'));
    }

    public function testScreenLanguageTagAndTitle(): void
    {
        $this->assertSame('<768', Normalize::screenBand(390));
        $this->assertSame('768-1023', Normalize::screenBand(768));
        $this->assertSame('1024-1439', Normalize::screenBand(1280));
        $this->assertSame('1440+', Normalize::screenBand(2560));
        $this->assertSame('', Normalize::screenBand(0));
        $this->assertSame('1024-1439', Normalize::screenBand(Normalize::screenWidth('1280x800')));
        $this->assertSame(0, Normalize::screenWidth('huge'));

        $this->assertSame('en', Normalize::language('en-US'));
        $this->assertSame('pt', Normalize::language('PT_br'));
        $this->assertSame('', Normalize::language('<script>'));

        $this->assertSame('variant-a', Normalize::tag(' variant-a '));
        $this->assertSame(50, mb_strlen(Normalize::tag(str_repeat('x', 80))));
        $this->assertSame('Pricing', Normalize::title("Pri\x07cing"));
    }

    public function testEventNamesAreCleanedNotRejected(): void
    {
        $this->assertSame('signup', Normalize::eventName('signup'));
        $this->assertSame('menu:open', Normalize::eventName(' menu:open '));
        $this->assertSame('ai-request', Normalize::eventName('-ai-request '));
        $this->assertSame('Add to cart', Normalize::eventName("Add\tto  cart!"));
        $this->assertSame(64, strlen(Normalize::eventName(str_repeat('a', 100))));
        $this->assertSame('', Normalize::eventName('!!!'));
        $this->assertSame('', Normalize::eventName(''));
    }

    public function testPropertiesFollowUmamiTypesAndCaps(): void
    {
        $props = Normalize::props([
            'plan' => 'pro',
            'price' => 12.345678,
            'trial' => true,
            'when' => '2026-12-21T10:00:00Z',
            'tags' => ['a', 'b'],
            'nested' => ['inner' => ['deep' => 'x']],
            'long' => str_repeat('y', 600),
            'bad key!' => 'v',
            'nul' => null,
        ]);
        $byKey = array_column($props, null, 0);
        $this->assertSame(['plan', Normalize::PROP_STRING, 'pro', null], $byKey['plan']);
        $this->assertSame(['price', Normalize::PROP_NUMBER, '12.3457', 12.3457], $byKey['price']);
        $this->assertSame(['trial', Normalize::PROP_BOOLEAN, 'true', null], $byKey['trial']);
        $this->assertSame(Normalize::PROP_DATE, $byKey['when'][1]);
        $this->assertSame(['tags', Normalize::PROP_ARRAY, '["a","b"]', null], $byKey['tags']);
        $this->assertSame('x', $byKey['nested.inner.deep'][2]);
        $this->assertSame(500, mb_strlen($byKey['long'][2]));
        $this->assertArrayHasKey('bad_key', $byKey);
        $this->assertArrayNotHasKey('nul', $byKey);

        $many = Normalize::props(array_fill_keys(array_map(static fn (int $i): string => 'k'.$i, range(1, 40)), 1));
        $this->assertCount(30, $many);
        $this->assertSame([], Normalize::props('not an object'));
    }

    public function testExclusionPatterns(): void
    {
        $rules = Normalize::excludeRules("/checkin/*\n/admin\n  \n/m/*");
        $this->assertTrue(Normalize::excluded('/checkin/abc', $rules));
        $this->assertTrue(Normalize::excluded('/admin', $rules));
        $this->assertTrue(Normalize::excluded('/admin/users', $rules));
        $this->assertFalse(Normalize::excluded('/administer', $rules));
        $this->assertFalse(Normalize::excluded('/', $rules));
        $this->assertFalse(Normalize::excluded('/m', $rules));
        $this->assertFalse(Normalize::excluded('/x', []));
        $this->assertSame(['/a', 'DE', 'GB'], Normalize::excludeRules("/a\nde\n GB \nUK1\nEU-\nde"));
        $this->assertFalse(Normalize::excluded('/de', ['DE']), 'A country code is not a path rule.');
        $this->assertTrue(Normalize::excludedCountry('DE', ['/a', 'DE']));
        $this->assertFalse(Normalize::excludedCountry('', ['DE']));
    }

    public function testHeatSelectorsAndLabelsStayGeneric(): void
    {
        $this->assertSame('a.btn.btn-primary:nth-of-type(1)', Normalize::selector('a.btn.btn-primary:nth-of-type(1)'));
        $this->assertSame('', Normalize::selector('<img src=x onerror=alert(1)>'));
        $this->assertSame('div#user-#', Normalize::selector('div#user-1234567'));
        $this->assertSame('Start free', Normalize::label('  Start   free '));
        $this->assertSame('Order #', Normalize::label('Order 123456'));
        $this->assertSame('Mail', Normalize::label('Mail jane@example.com'));
        $this->assertSame(40, mb_strlen(Normalize::label(str_repeat('w', 90))));
    }

    public function testOperatingSystems(): void
    {
        foreach ([
            ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 Version/18.2 Mobile/15E148 Safari/604.1', 'iOS'],
            ['Mozilla/5.0 (iPad; CPU OS 18_2 like Mac OS X) AppleWebKit/605.1.15 Safari/604.1', 'iPadOS'],
            ['Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36', 'Android'],
            ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36', 'Windows'],
            ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.2 Safari/605.1.15', 'macOS'],
            ['Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 Chrome/131.0 Safari/537.36', 'ChromeOS'],
            ['Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', 'Linux'],
            ['Something/1.0', 'Other'],
        ] as [$ua, $os]) {
            $this->assertSame($os, UserAgent::os($ua), $ua);
        }
    }
}
