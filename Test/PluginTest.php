<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Plugin;
use KanboardTests\units\Base;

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
        $this->assertSame(['Harbor' => '2.6.0', 'Foreman' => '1.0.0', 'McpServer' => '0.7.0'],
            array_column($json['recommends'], 'min_version', 'plugin'));
    }
}
