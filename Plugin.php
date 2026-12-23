<?php

namespace Kanboard\Plugin\Footfall;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Api\Procedure;
use Kanboard\Plugin\Footfall\Console\MaintainCommand;
use Kanboard\Plugin\Footfall\Helper\DashHelper;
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
use Kanboard\Plugin\Footfall\Model\AppIngest;
use Kanboard\Plugin\Footfall\Model\Goals;
use Kanboard\Plugin\Footfall\Model\Heat;
use Kanboard\Plugin\Footfall\Model\Rate;
use Kanboard\Plugin\Footfall\Model\Replay;
use Kanboard\Plugin\Footfall\Model\Report;
use Kanboard\Plugin\Footfall\Model\Umami;
use Kanboard\Plugin\Footfall\Model\Dashboard;
use Kanboard\Plugin\Footfall\Model\Keys;
use Kanboard\Plugin\Footfall\Model\UmamiApi;
use Kanboard\Plugin\Footfall\Model\Weekly;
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
        $this->container['footfallReport'] = static fn (Container $container): Report => new Report($container);
        $this->container['footfallGoals'] = static fn (Container $container): Goals => new Goals($container);
        $this->container['footfallRate'] = static fn (Container $container): Rate => new Rate($container);
        $this->container['footfallHeat'] = static fn (Container $container): Heat => new Heat($container);
        $this->container['footfallApp'] = static fn (Container $container): AppIngest => new AppIngest($container);
        $this->container['footfallReplay'] = static fn (Container $container): Replay => new Replay($container);
        $this->container['footfallUmami'] = static fn (Container $container): Umami => new Umami($container);
        $this->container['footfallUmamiApi'] = static fn (Container $container): UmamiApi => new UmamiApi($container);
        $this->container['footfallKeys'] = static fn (Container $container): Keys => new Keys($container);
        $this->container['footfallDashboard'] = static fn (Container $container): Dashboard => new Dashboard($container);

        $this->container['footfallAccess'] = static fn (Container $container): Access => new Access($container);
        $this->container['footfallWeekly'] = static fn (Container $container): Weekly => new Weekly($container);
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
        $this->applicationAccessMap->add('FootfallUmamiController', 'api', Role::APP_PUBLIC);
        $this->applicationAccessMap->add('FootfallShareController', ['show', 'live'], Role::APP_PUBLIC);
        $this->applicationAccessMap->add('FootfallKeyController', '*', Role::APP_USER);
        $this->applicationAccessMap->add('FootfallGlobalController', '*', Role::APP_USER);
        $this->routeUmami();
        $this->applicationAccessMap->add('FootfallGeoController', '*', Role::APP_ADMIN);
        $this->projectAccessMap->add('FootfallController', '*', Role::PROJECT_VIEWER);
        $this->projectAccessMap->add('FootfallSiteController', '*', Role::PROJECT_MANAGER);
        $this->projectAccessMap->add('FootfallReplayController', '*', Role::PROJECT_MANAGER);
        $this->helper->register('footfall', FootfallHelper::class);
        $this->helper->register('footfallDash', DashHelper::class);
        $this->hook->on('template:config:sidebar', ['template' => 'Footfall:geo/sidebar']);
        $this->hook->on('template:project:dropdown', ['template' => 'Footfall:project/dropdown']);
        $this->hook->on('template:user:sidebar:actions', ['template' => 'Footfall:keys/sidebar']);
        $this->hook->on('template:dashboard:page-header:menu', ['template' => 'Footfall:dash/menu']);
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            match ([$controller, $plugin]) {
                ['FootfallController', 'Footfall'], ['FootfallGlobalController', 'Footfall'], ['FootfallShareController', 'Footfall'],
                ['FootfallSiteController', 'Footfall'], ['FootfallReplayController', 'Footfall'] => ['dash'],
                ['FootfallGeoController', 'Footfall'] => ['settings'],
                default => [],
            });
        // After Harbor's own listener (0), so its kit's stylesheet comes first whatever order the plugins load in.
        $this->dispatcher->addListener('app.bootstrap', $this->loadAssets(...), -10);
    }

    /**
     * Umami clients append /api/send (and the read API its own paths) to a base URL. Kanboard's route table needs
     * ENABLE_URL_REWRITE, so Footfall maps /footfall/api/… itself, also as /index.php/footfall/api/… for servers
     * that pass PATH_INFO but do not rewrite.
     */
    private function routeUmami(): void
    {
        // Raw globals: reading the request service here would freeze it before Kanboard has finished setting up.
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if (!is_string($uri) || $uri === '' || isset($_GET['controller'])) {
            return;
        }
        $script = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
        $path = self::umamiPath($uri, str_replace('\\', '/', dirname(is_string($script) ? $script : '/index.php')).'/');
        if ($path !== null) {
            $this->request->setParams(['controller' => 'FootfallUmamiController', 'action' => 'api', 'plugin' => 'Footfall', 'p' => $path]);
        }
    }

    public static function umamiPath(string $uri, string $dir): ?string
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $dir = rtrim($dir, '/');
        if ($dir !== '' && str_starts_with($path, $dir.'/')) {
            $path = substr($path, strlen($dir));
        }
        if (str_starts_with($path, '/index.php/')) {
            $path = substr($path, strlen('/index.php'));
        }
        return preg_match('~\A/footfall(/api(?:/[A-Za-z0-9_.-]+)+)\z~', $path, $match) === 1 && !str_contains($match[1], '..')
            ? $match[1]
            : null;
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

    private function loadAssets(): void
    {
        if (strcasecmp((string) $this->router->getPlugin(), 'Footfall') === 0) {
            $this->hook->on('template:layout:css', ['template' => 'plugins/Footfall/Assets/css/footfall.css']);
            $this->hook->on('template:layout:css', ['template' => 'plugins/Footfall/Assets/css/footfall-dash.css']);
            $this->hook->on('template:layout:js', ['template' => 'plugins/Footfall/Assets/js/footfall-admin.js']);
            $this->hook->on('template:layout:js', ['template' => 'plugins/Footfall/Assets/js/footfall-dash.js']);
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
