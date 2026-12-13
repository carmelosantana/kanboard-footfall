<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Plugin;
use KanboardTests\units\Base;

final class PluginTest extends Base
{
    public function testVersionMatchesPluginJson(): void
    {
        $json = json_decode((string) file_get_contents(__DIR__.'/../plugin.json'), true);
        $this->assertSame($json['version'], (new Plugin($this->container))->getPluginVersion());
        $this->assertSame(['Harbor', 'Foreman'], array_column($json['recommends'], 'plugin'));
    }
}
