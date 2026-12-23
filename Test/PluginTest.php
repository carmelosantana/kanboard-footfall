<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Http\Router;
use Kanboard\Plugin\Footfall\Plugin;
use KanboardTests\units\Base;
use Symfony\Contracts\EventDispatcher\Event;

final class PluginTest extends Base
{
    public function testChartGridUsesLightBorderFallback(): void
    {
        $css = file_get_contents(__DIR__.'/../Assets/css/footfall.css');
        $this->assertSame(1, preg_match('/\[data-chart-grid\]\s*\{\s*stroke: var\(--border, #d4d4d8\)/', $css));
    }

    public function testVersionMatchesPluginJson(): void
    {
        $json = json_decode((string) file_get_contents(__DIR__.'/../plugin.json'), true);
        $this->assertSame($json['version'], (new Plugin($this->container))->getPluginVersion());
        $this->assertSame(['Foreman' => '1.0.0', 'McpServer' => '0.7.0'],
            array_column($json['recommends'], 'min_version', 'plugin'));
        $this->assertSame(['Harbor' => '2.10.0'], array_column($json['requires'], 'min_version', 'plugin'), 'The dash kit came with 2.10.0.');
    }

    public function testEveryPageThatShowsAnalyticsAsksForHarborsDashKit(): void
    {
        (new Plugin($this->container))->initialize();
        $modules = fn (string $controller, ?string $plugin = 'Footfall'): array => array_merge(...array_map(
            static fn (\Closure $listener): array => $listener($controller, $plugin), $this->container['hook']->getListeners('kit:modules')));
        foreach (['FootfallController', 'FootfallGlobalController', 'FootfallShareController', 'FootfallSiteController', 'FootfallReplayController'] as $controller) {
            $this->assertContains('dash', $modules($controller), $controller);
        }
        $this->assertSame(['settings'], $modules('FootfallGeoController'));
        $this->assertSame([], $modules('FootfallController', null));
    }

    /** Harbor's kit owns the shared look: Footfall may add to it, never restyle or miss it. */
    public function testFootfallKeepsOnlyItsOwnStyles(): void
    {
        $root = dirname(__DIR__);
        $css = (string) file_get_contents($root.'/Assets/css/footfall-dash.css');
        preg_match_all('~(?<=^|[},])\s*\.kd-[\w-]+\s*(?=[,{])~m', (string) preg_replace('~/\*.*?\*/~s', '', $css), $restyled);
        $this->assertSame([], $restyled[0]);
        $markup = '';
        foreach ([...glob($root.'/Template/*/*.php'), $root.'/Helper/DashHelper.php', $root.'/Assets/js/footfall-dash.js'] as $file) {
            $markup .= file_get_contents($file);
        }
        preg_match_all('~\bclass="([^"]*)~', $markup, $classes);
        preg_match_all('~(?<![\w-])ff-[a-z0-9]+(?:-[a-z0-9]+)*~', implode(' ', $classes[1]), $used);
        // These three only name a part of the page.
        foreach (array_diff(array_unique($used[0]), ['ff-view', 'ff-callout', 'ff-open']) as $class) {
            $this->assertMatchesRegularExpression('~\.'.$class.'(?![\w-])~', $css, $class.' has no style.');
        }
    }

    /** Plugins load in directory order, so without this the kit's stylesheet could land after ours and undo it. */
    public function testOurStylesheetComesAfterHarborsKit(): void
    {
        $router = $this->createMock(Router::class);
        $router->method('getPlugin')->willReturn('Footfall');
        $this->container['router'] = $router;
        (new Plugin($this->container))->initialize();
        $this->container['dispatcher']->addListener('app.bootstrap', fn () => $this->container['hook']->on('template:layout:css', ['template' => 'kit-dash.css']));
        $this->container['dispatcher']->dispatch(new Event(), 'app.bootstrap');
        $styles = array_column($this->container['hook']->getListeners('template:layout:css'), 'template');
        $this->assertSame('plugins/Footfall/Assets/css/footfall-dash.css', end($styles));
    }
}
