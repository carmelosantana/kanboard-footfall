<?php

namespace Kanboard\Plugin\Footfall;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Model\Collector;
use Kanboard\Plugin\Footfall\Model\Geo\CurlFetcher;
use Kanboard\Plugin\Footfall\Model\Geo\Installer;
use Kanboard\Plugin\Footfall\Model\Geo\Lookup;
use Kanboard\Plugin\Footfall\Model\Geo\Paths;
use Kanboard\Plugin\Footfall\Model\Ingest;
use Kanboard\Plugin\Footfall\Model\Sites;
use Kanboard\Plugin\Footfall\Model\Stats;
use Kanboard\Plugin\Footfall\Model\State;
use Pimple\Container;

final class Plugin extends Base
{
    public function initialize()
    {
        $this->container['footfallState'] = static fn (Container $container): State => new State($container);
        $this->container['footfallSites'] = static fn (Container $container): Sites => new Sites($container);
        $this->container['footfallStats'] = static fn (Container $container): Stats => new Stats($container);
        $this->container['footfallGeoPaths'] = static fn (Container $container): Paths => new Paths($container);
        $this->container['footfallFetcher'] = static fn (): CurlFetcher => new CurlFetcher();
        $this->container['footfallInstaller'] = static fn (Container $container): Installer => new Installer($container);
        $this->container['footfallLookup'] = static fn (Container $container): Lookup => new Lookup($container);
        $this->container['footfallIngest'] = static fn (Container $container): Ingest => new Ingest($container);
        $this->container['footfallCollector'] = static fn (Container $container): Collector => new Collector($container);

        $this->applicationAccessMap->add('FootfallCollectController', 'collect', Role::APP_PUBLIC);
    }

    public function getPluginName() { return 'Footfall'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode((string) file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Cookieless website analytics for each project: one script tag, visitors and page views on a project page.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-footfall'; }
    public function getPluginLicense() { return 'MIT'; }
}
