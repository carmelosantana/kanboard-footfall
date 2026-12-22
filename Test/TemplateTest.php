<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Controller\FootfallController;
use Kanboard\Plugin\Footfall\Controller\FootfallSiteController;
use Kanboard\Plugin\Footfall\Test\Support\DashStub;

final class TemplateTest extends FootfallTestCase
{
    public function testStoredLabelsAndSiteNameAreEscapedInEveryView(): void
    {
        $now = time();
        $project = $this->project();
        $name = '<b>bold</b>';
        $site = $this->sites->create($project, $name, 'example.com', $now);
        $publicId = $this->sites->find($project, $site)['public_id'];
        $this->member($project, $this->login('manager'), Role::PROJECT_MANAGER);
        $this->assertTrue($this->container['configModel']->save(['application_url' => 'https://kb.example/board&team/']));
        $this->container['memoryCache']->flush();
        $this->pageRequest(['project_id' => $project, 'site_id' => $site, 'range' => 'bogus']);

        $path = '/<img src=x onerror=alert(1)>';
        $source = '"><script>alert(1)</script>';
        $event = '<svg onload=alert(1)>';
        $tracker = $this->container['footfallIngest'];
        $payload = ['s' => $publicId, 'h' => 'example.com', 'p' => $path];
        $server = ['HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/120.0'];
        foreach ([[], ['n' => 'x:y']] as $fields) {
            $this->assertSame('stored', $tracker->record(json_encode($payload + $fields), $server, '198.51.100.42', $now));
        }

        $db = $this->container['db'];
        $day = (int) gmdate('Ymd', $now);
        $this->assertTrue($db->table('footfall_events')->insert([
            'site_id' => $site, 'day' => $day, 'ts' => $now, 'visitor' => str_repeat('a', 32), 'visit' => str_repeat('a', 16),
            'kind' => 0, 'path' => '/', 'source' => $source, 'device' => 'desktop',
            'browser' => 'Firefox', 'country' => 'US', 'name' => '',
        ]));
        foreach (['total' => '', 'event' => $event, 'path' => '/a&lt;b'] as $dim => $label) {
            $this->assertTrue($db->table('footfall_daily')->insert([
                'site_id' => $site, 'day' => (int) gmdate('Ymd', $now - 86400), 'dim' => $dim, 'label' => $label,
                'views' => 1, 'visitors' => 1, 'bounces' => 1, 'seconds' => 0,
            ]));
        }

        $response = $this->createMock(Response::class);
        $this->container['response'] = $response;
        $html = '';
        $response->method('html')->willReturnCallback(static function (string $data) use (&$html): void {
            $html = $data;
        });
        $page = new FootfallController($this->container);
        $manager = new FootfallSiteController($this->container);
        $state = $this->container['footfallState'];

        $state->set('geo_source', 'dbip');
        $page->show();
        $this->assertStringNotContainsString('IP Geolocation by DB-IP', $html);
        $state->set('geo_active', 'dbip');
        $page->show();
        $this->assertStringContainsString('href="https://db-ip.com">IP Geolocation by DB-IP</a>', $html);
        $e = $this->container['helper']->text->e(...);
        $this->assertTrue($this->sites->updateOptions($project, $site, ['heatmaps' => 1]));
        for ($i = 0; $i < 5; $i++) {
            $this->container['footfallHeat']->add($site, $day, $path, 'desktop', [[$source, $event, 1, 1, 0], ['a.x', $event, 1, 1, 0]], 5, 'v'.$i);
        }
        $all = '';
        foreach (['brief', 'acquisition', 'content', 'audience', 'outcomes', 'experience'] as $view) {
            $this->pageRequest(['project_id' => $project, 'site_id' => $site, 'range' => 'bogus', 'view' => $view]);
            $page->show();
            $all .= $html;
            $withoutCharts = preg_replace('~<svg (?:class="(?:kd-spark|ff-sil)" )?viewBox="[^"]*"[^>]*>.*?</svg>~s', '', $html);
            $this->assertDoesNotMatchRegularExpression('~<(?:script|img|svg|b>bold)\b~', $withoutCharts, $view);
        }
        $this->assertStringContainsString('75th percentile, real visitors', $html);
        $today = time();
        $this->container['db']->table('footfall_vitals')->insert(['site_id' => $site, 'ts' => $today, 'day' => (int) gmdate('Ymd', $today), 'path' => '/', 'metric' => 'lcp', 'value' => 1000]);
        foreach (['experience' => 'all visitors: filters do not apply', 'brief' => 'web vitals pass for all visitors.'] as $view => $label) {
            $this->pageRequest(['project_id' => $project, 'site_id' => $site, 'view' => $view]);
            $page->show();
            $this->assertStringNotContainsString($label, $html, $view);
            $this->pageRequest(['project_id' => $project, 'site_id' => $site, 'view' => $view, 'f' => ['device' => 'desktop']]);
            $page->show();
            $this->assertStringContainsString($label, $html, $view);
        }
        foreach ([$name, $path, $source, $event] as $hostile) {
            $this->assertStringNotContainsString($hostile, $all);
            $this->assertStringContainsString($e($hostile), $all);
        }
        $this->pageRequest(['project_id' => $project, 'site_id' => $site, 'range' => 'bogus']);
        $page->show();
        $this->assertSame(1, substr_count($html, '<figure class="kd-chart">'));
        $this->assertArrayNotHasKey('compare', end(DashStub::$charts), 'No comparison was asked for.');
        $this->assertArrayHasKey('partial', end(DashStub::$charts), 'Today is still filling.');
        $this->assertStringContainsString('<span class="kd-lab">Desktop</span>', $all);
        $this->assertMatchesRegularExpression('~tab%5Btech%5D=browser">Browsers</a>~', $all, 'Browsers is a tab because Firefox rows exist.');
        $this->assertMatchesRegularExpression('~<h[12][^>]*>[^<]*&lt;b&gt;bold&lt;/b&gt;~', $html);
        $this->assertStringContainsString('x:y', $all);
        $this->assertStringContainsString('/a&amp;lt;b', $all);
        $this->assertMatchesRegularExpression('~aria-current="true"[^>]*>7d</a>~', $html);
        $this->assertSame(1, preg_match('~<pre[^>]*><code[^>]*>(.*?)</code></pre>~s', $html, $match));
        $helper = $this->container['helper']->footfall;
        $this->assertSame($helper->tag(['public_id' => $publicId, 'heatmaps' => 1]), html_entity_decode($match[1], ENT_QUOTES));

        $manager->edit();
        $this->assertStringContainsString('value="'.$e($name).'"', $html);
        $this->assertStringNotContainsString($name, $html);
        foreach (['name', 'domain'] as $field) {
            $this->assertSame(1, preg_match('~<input(?=[^>]*\bname="'.$field.'")[^>]*\bid="([^"]+)"~', $html, $match));
            $this->assertStringContainsString('<label for="'.$match[1].'"', $html);
        }
    }

    public function testSetupInstructionsRenderMarkupAroundEscapedText(): void
    {
        $this->assertTrue($this->container['configModel']->save(['application_url' => 'https://kb.example/']));
        $this->container['memoryCache']->flush();
        $html = $this->container['template']->render('Footfall:analytics/setup', [
            'site' => ['domain' => 'example.com/<team>&lt;', 'public_id' => 'a123456789012345'],
        ]);

        $this->assertStringContainsString('<code>&lt;/head&gt;</code>', $html);
        $this->assertStringContainsString('<strong>example.com/&lt;team&gt;&amp;lt;</strong>', $html);
        $this->assertStringContainsString("<code>footfall('signup', { plan: 'pro' })</code>", $html);
        $this->assertStringContainsString('<code>data-footfall-event="signup"</code>', $html);
        $this->assertStringNotContainsString('&lt;strong&gt;', $html);
        $this->assertStringNotContainsString('&lt;code&gt;', $html);
    }

    public function testAppSetupShowsTheEndpointKeyAndAnSdkSnippet(): void
    {
        $this->assertTrue($this->container['configModel']->save(['application_url' => 'https://kb.example/']));
        $this->container['memoryCache']->flush();
        $project = $this->project();
        $id = $this->sites->create($project, 'Phone <app>', '', time(), 'app');
        $site = $this->sites->find($project, $id);
        $html = $this->container['template']->render('Footfall:analytics/setup', ['site' => $site]);
        $this->assertStringContainsString('https://kb.example/footfall/api/app', $html);
        $this->assertStringContainsString($site['app_key'], $html);
        $this->assertStringContainsString('Footfall.start', $html);
        $this->assertStringNotContainsString('<script defer', $html, 'An app gets no web tag.');
    }

    public function testRemoveConfirmationEmphasizesTheEscapedSiteName(): void
    {
        $project = $this->project();
        $site = $this->sites->create($project, '<b>bold</b> &lt;', 'example.com', time());
        $this->member($project, $this->login('manager'), Role::PROJECT_MANAGER);
        $this->pageRequest(['project_id' => $project, 'site_id' => $site]);

        $response = $this->createMock(Response::class);
        $this->container['response'] = $response;
        $response->expects($this->once())->method('html')->willReturnCallback(function (string $html): void {
            $this->assertStringContainsString('<strong>&lt;b&gt;bold&lt;/b&gt; &amp;lt;</strong>', $html);
            $this->assertStringNotContainsString('<b>bold</b>', $html);
            $this->assertStringNotContainsString('&lt;strong&gt;', $html);
            $this->assertStringNotContainsString('&lt;code&gt;', $html);
        });
        (new FootfallSiteController($this->container))->confirm();
    }

    public function testVisitDurationChangesUnitsAtOneHour(): void
    {
        $helper = $this->container['helper']->footfall;
        foreach ([59 => '0m 59s', 102 => '1m 42s', 3600 => '1h 0m', 15343 => '4h 15m'] as $seconds => $expected) {
            $this->assertSame($expected, $helper->duration($seconds));
        }
    }

    public function testHelpersHandleEmptyAndHostileValues(): void
    {
        $helper = $this->container['helper']->footfall;
        $site = ['public_id' => 'a123456789012345'];
        $this->assertSame('', $helper->tag($site));
        $this->assertTrue($this->container['configModel']->save(['application_url' => 'https://kb.example/"a&b///']));
        $this->container['memoryCache']->flush();
        $this->assertSame(
            '<script defer src="https://kb.example/&quot;a&amp;b/plugins/Footfall/Assets/js/footfall.js" data-site="a123456789012345" referrerpolicy="strict-origin"></script>',
            $helper->tag($site)
        );
        $this->assertStringContainsString('data-site="a123456789012345" data-heatmaps referrerpolicy', $helper->tag($site + ['heatmaps' => 1]));
        $this->assertSame(100, $helper->pct(150, 100));
        $this->assertSame(0, $helper->pct(100, 0));
        $this->assertSame(0, $helper->pct(-10, 100));
        foreach ([[], [['views' => 0, 'visitors' => 0]], array_fill(0, 2, ['views' => 0, 'visitors' => 0])] as $series) {
            $chart = $helper->chart($series);
            $this->assertSame(2, substr_count($chart, '<path '));
            $this->assertStringContainsString('role="img"', $chart);
            $this->assertStringContainsString('aria-label=', $chart);
            $this->assertStringNotContainsString('NaN', $chart);
            $this->assertStringNotContainsString('INF', $chart);
        }
    }

    /** The chart itself is Harbor's; Footfall names the series, says what is still filling and places the notes. */
    public function testTheTrendIsHandedToHarborsChart(): void
    {
        $dash = $this->container['helper']->footfallDash;
        $today = 86400 * 20000;
        $series = [
            ['ts' => $today - 86400, 'label' => 'y', 'views' => 40, 'visitors' => 3000],
            ['ts' => $today, 'label' => 't', 'views' => 2, 'visitors' => 1],
        ];
        $notes = [['day' => (int) gmdate('Ymd', $today - 86400), 'text' => 'Launch <b>'], ['day' => 20200101, 'text' => 'Long ago']];
        $html = $dash->chart($series, null, 'visitors', "Visitors & 'friends'", 'day', $notes, 'Before', $today + 600);
        $this->assertStringContainsString('Visitors &amp; &#039;friends&#039;', $html, 'Escaped once, by the kit.');
        $chart = DashStub::$charts[0];
        $this->assertSame([3000, 1], $chart['values']);
        $this->assertSame([gmdate('M j', $today - 86400), gmdate('M j', $today)], $chart['labels']);
        $this->assertSame('Today, still filling', $chart['partial']);
        $this->assertSame([['at' => 0, 'text' => 'Launch <b>']], $chart['marks']);
        $this->assertSame(['Per day, UTC', 'Day'], [$chart['caption'], $chart['labelHeading']]);
        $this->assertSame(['3,000', '3k'], [$chart['format'](3000), $chart['axis'](3000)]);

        $dash->chart($series, [['visitors' => 5], ['visitors' => 30], ['visitors' => 9]], 'visitors', 'Visitors', 'day', [], 'Before', $today + 86400);
        $this->assertSame(['name' => 'Before', 'values' => [5, 30]], DashStub::$charts[1]['compare']);
        $this->assertArrayNotHasKey('partial', DashStub::$charts[1], 'The day is over.');

        $dash->chart($series, null, 'views', 'Page views', 'hour', $notes, 'Before', $today + 600);
        $chart = DashStub::$charts[2];
        $this->assertSame([['y', 't'], [40, 2], [], 'Current hour, still filling', 'Per hour, UTC', 'Hour'],
            [$chart['labels'], $chart['values'], $chart['marks'], $chart['partial'], $chart['caption'], $chart['labelHeading']]);
    }

    public function testChartNamesInTheCompareOptionAreNotEscapedTwice(): void
    {
        $project = $this->project();
        $site = $this->sites->create($project, 'Shop', 'shop.example', time());
        $this->pageView($site, time());
        $html = '';
        $this->container['response'] = $this->getMockBuilder(Response::class)->setConstructorArgs([$this->container])->onlyMethods(['html'])->getMock();
        $this->container['response']->method('html')->willReturnCallback(static function (string $body) use (&$html): void { $html = $body; });
        $_SESSION['user'] = ['id' => 1, 'username' => 'admin', 'role' => Role::APP_ADMIN];
        $this->pageRequest(['project_id' => $project, 'site_id' => $site, 'range' => '7d', 'compare' => 'yoy']);
        (new FootfallController($this->container))->show();
        $this->assertSame('Year ago', end(DashStub::$charts)['compare']['name']);
        $this->assertStringNotContainsString('&amp;amp;', $html);
    }
}
