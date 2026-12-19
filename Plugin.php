<?php

namespace Kanboard\Plugin\Footfall;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Api\Procedure;
use Kanboard\Plugin\Footfall\Console\MaintainCommand;
use Kanboard\Plugin\Footfall\Helper\FootfallHelper;
use Kanboard\Plugin\Footfall\Model\Access;
use Kanboard\Plugin\Footfall\Model\Collector;
use Kanboard\Plugin\Footfall\Model\Geo\CurlFetcher;
use Kanboard\Plugin\Footfall\Model\Geo\Installer;
use Kanboard\Plugin\Footfall\Model\Geo\Lookup;
use Kanboard\Plugin\Footfall\Model\Geo\Paths;
use Kanboard\Plugin\Footfall\Model\Ingest;
use Kanboard\Plugin\Footfall\Model\Maintenance;
use Kanboard\Plugin\Footfall\Model\McpFootfall;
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

        $this->container['footfallAccess'] = static fn (Container $container): Access => new Access($container);
        $this->container['footfallMaintenance'] = static fn (Container $container): Maintenance => new Maintenance($container);

        if (isset($this->container['api'])) {
            $procedure = new Procedure($this->container);
            $handler = $this->api->getProcedureHandler();
            $handler->withCallback('getFootfallSites', static fn ($project_id = null) => $procedure->getFootfallSites($project_id));
            $handler->withCallback('getFootfallStats', static fn ($site_id = null, $range = '7d') => $procedure->getFootfallStats($site_id, $range));
            $handler->withCallback('getFootfallTop', static fn ($site_id = null, $range = '7d', $dimension = 'path') => $procedure->getFootfallTop($site_id, $range, $dimension));
        }
        if (isset($this->container['cli'])) {
            $this->container['cli']->add(new MaintainCommand($this->container));
        }

        $this->hook->on('foreman:jobs', fn (): array => [[
            'id' => 'footfall.maintain',
            'plugin' => 'Footfall',
            'title' => t('Roll up analytics and check the country database'),
            'interval' => 3600,
            'budget' => 10,
            'run' => fn (int $deadline, string $trigger): array => $this->footfallMaintenance->run($deadline),
        ]]);

        $this->applicationAccessMap->add('FootfallCollectController', 'collect', Role::APP_PUBLIC);
        $this->applicationAccessMap->add('FootfallGeoController', '*', Role::APP_ADMIN);
        $this->projectAccessMap->add('FootfallController', '*', Role::PROJECT_VIEWER);
        $this->projectAccessMap->add('FootfallSiteController', '*', Role::PROJECT_MANAGER);
        $this->helper->register('footfall', FootfallHelper::class);
        $this->hook->on('template:config:sidebar', ['template' => 'Footfall:geo/sidebar']);
        $this->hook->on('template:project:dropdown', ['template' => 'Footfall:project/dropdown']);
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            match ([$controller, $plugin]) {
                ['FootfallController', 'Footfall'] => ['charts', 'ops'],
                ['FootfallGeoController', 'Footfall'] => ['settings'],
                default => [],
            });
    }

    /** Local handlers named by mcp-tools.json. McpServer asks for them; nothing else does. */
    public function getMcpHandlers(): array
    {
        $tools = new McpFootfall($this->container);
        return [
            'listSites' => $tools->listSites(...),
            'siteSetup' => $tools->siteSetup(...),
            'siteSummary' => $tools->siteSummary(...),
            'siteTop' => $tools->siteTop(...),
            'createSite' => $tools->createSite(...),
            'updateSite' => $tools->updateSite(...),
            'pauseSite' => $tools->pauseSite(...),
            'resumeSite' => $tools->resumeSite(...),
            'removeSite' => $tools->removeSite(...),
            'countryStatus' => $tools->countryStatus(...),
            'chooseCountrySource' => $tools->chooseCountrySource(...),
            'retryCountryInstall' => $tools->retryCountryInstall(...),
            'continueCountryInstall' => $tools->continueCountryInstall(...),
        ];
    }

    public function onStartup()
    {
        if (strcasecmp((string) $this->router->getPlugin(), 'Footfall') === 0) {
            $this->hook->on('template:layout:css', ['template' => 'plugins/Footfall/Assets/css/footfall.css']);
            $this->hook->on('template:layout:js', ['template' => 'plugins/Footfall/Assets/js/footfall-admin.js']);
        }
    }

    public function getPluginName() { return 'Footfall'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode((string) file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Cookieless website analytics for each project: one script tag, visitors and page views on a project page.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-footfall'; }
    public function getPluginLicense() { return 'MIT'; }
}
