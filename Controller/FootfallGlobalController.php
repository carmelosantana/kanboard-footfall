<?php

namespace Kanboard\Plugin\Footfall\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;

/** Analytics across projects: every site the user can read, together or one at a time. */
final class FootfallGlobalController extends BaseController
{
    use DashPage;

    public function index(): void
    {
        $user = $this->getUser();
        $sites = $this->sites();
        $site = $this->pick($sites);
        $route = ['plugin' => 'Footfall'];
        $params = ['user' => $user, 'title' => t('Analytics'), 'sites' => $sites, 'site' => $site];

        if ($site === null) {
            $state = [];
            foreach (['range', 'from', 'to', 'compare', 'metric'] as $key) {
                $value = $this->request->getStringParam($key, null);
                if (is_string($value)) {
                    $state[$key] = $value;
                }
            }
            $overview = $sites === [] ? null : $this->footfallDashboard->overview($sites, $state, time());
            $clean = $overview === null ? [] : $overview['q']->params() + array_intersect_key($state, ['metric' => true]);
            $this->helper->footfallDash->context('FootfallGlobalController', 'index', $route + ['site' => 'all'], $clean);
            $this->response->html($this->helper->layout->dashboard('Footfall:dash/global', $params + [
                'overview' => $overview, 'siteHref' => fn (int $id): string => $this->helper->url->href('FootfallGlobalController', 'index', $route + ['site' => $id] + $clean),
            ]));
            return;
        }

        $siteRoute = $route + ['site' => (int) $site['id']];
        $projectRoute = ['plugin' => 'Footfall', 'project_id' => (int) $site['project_id']];
        $links = [];
        foreach ($sites as $item) {
            $links[(int) $item['id']] = $this->helper->url->href('FootfallGlobalController', 'index', $route + ['site' => (int) $item['id']]);
        }
        $page = $this->dashParams($site, array_slice($sites, 0, 12), 'FootfallGlobalController', 'index', $siteRoute, $links,
            $this->helper->url->href('FootfallGlobalController', 'live', $siteRoute),
            ['controller' => 'FootfallGlobalController', 'action' => 'index', 'plugin' => 'Footfall', 'site' => (int) $site['id']]);
        $this->response->html($this->helper->layout->dashboard('Footfall:dash/global', $params + $page + [
            'canManage' => $this->helper->user->hasProjectAccess('FootfallSiteController', 'create', (int) $site['project_id']),
            'siteRoute' => $projectRoute + ['site_id' => (int) $site['id']], 'projectRoute' => $projectRoute,
        ]));
    }

    /** One site's series or one dimension as CSV. "All sites" has no single series to download. */
    public function export(): void
    {
        $this->dashExport($this->pick($this->sites()) ?? throw new AccessForbiddenException());
    }

    public function live(): void
    {
        $site = $this->pick($this->sites()) ?? throw new AccessForbiddenException();
        $this->response->json($this->footfallReport->realtime((int) $site['id'], time()));
    }

    private function sites(): array
    {
        return $this->footfallDashboard->visibleSites((int) $this->userSession->getId(), $this->userSession->isAdmin());
    }

    /** The requested site, null for "all", or forbidden when it is not one of the user's. */
    private function pick(array $sites): ?array
    {
        $requested = $this->request->getStringParam('site', 'all');
        if ($requested === 'all') {
            return null;
        }
        if (!is_string($requested) || !ctype_digit($requested)) {
            throw new AccessForbiddenException();
        }
        foreach ($sites as $site) {
            if ((int) $site['id'] === (int) $requested) {
                return $site;
            }
        }
        throw new AccessForbiddenException();
    }
}
