<?php

namespace Kanboard\Plugin\Footfall;

use Kanboard\Core\Plugin\Base;

final class Plugin extends Base
{
    public function initialize()
    {
    }

    public function getPluginName() { return 'Footfall'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode((string) file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Cookieless website analytics for each project: one script tag, visitors and page views on a project page.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-footfall'; }
    public function getPluginLicense() { return 'MIT'; }
}
